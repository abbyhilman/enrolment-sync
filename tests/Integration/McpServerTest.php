<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\SchemaManager;
use EnrolmentSync\Tests\Support\CsvFixture;
use EnrolmentSync\Tests\Support\TestDatabase;
use PDO;
use PHPUnit\Framework\TestCase;

final class McpServerTest extends TestCase
{
    private TestDatabase $database;
    private PDO $pdo;
    private string $root;
    private string $file;
    /** @var resource|null */
    private $process = null;
    /** @var array<int, resource> */
    private array $pipes = [];
    private int $sequence = 0;

    protected function setUp(): void
    {
        $this->database = TestDatabase::fromEnvironment();
        $this->database->resetPublicSchema();
        $this->pdo = ConnectionFactory::connect($this->database->testConfig);
        (new SchemaManager($this->pdo))->createSchema();
        $this->root = sys_get_temp_dir() . '/sync-mcp-test-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        $this->file = CsvFixture::write([CsvFixture::valid()]);
        $this->start();
    }

    protected function tearDown(): void
    {
        $this->stop();
        unlink($this->file);
        $this->removeTree($this->root);
    }

    private function start(): void
    {
        $env = array_replace(getenv(), [
            'DATABASE_URL' => '', 'DB_NAME' => $this->database->testConfig->database,
            'MCP_PREVIEW_STORAGE' => $this->root . '/previews',
        ]);
        $process = proc_open(
            [PHP_BINARY, 'bin/mcp-server'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $this->root . '/stderr.log', 'a']],
            $pipes,
            dirname(__DIR__, 2),
            $env,
        );
        self::assertIsResource($process);
        $this->process = $process;
        $this->pipes = $pipes;
    }

    private function stop(): void
    {
        if (!is_resource($this->process)) {
            return;
        }
        fclose($this->pipes[0]);
        fclose($this->pipes[1]);
        self::assertSame(0, proc_close($this->process));
        $this->process = null;
        self::assertSame('', file_get_contents($this->root . '/stderr.log'));
    }

    private function initialize(): void
    {
        $reply = $this->request('initialize', [
            'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'test-client', 'version' => '1.0'],
        ]);
        self::assertSame('2025-06-18', $reply['result']['protocolVersion']);
        fwrite($this->pipes[0], "{\"jsonrpc\":\"2.0\",\"method\":\"notifications/initialized\"}\n");
    }

    /** @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function request(string $method, array $params = []): array
    {
        $id = ++$this->sequence;
        $reply = $this->raw(json_encode([
            'jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object) $params,
        ], JSON_THROW_ON_ERROR));
        self::assertSame($id, $reply['id']);
        return $reply;
    }

    /** @return array<string, mixed> */
    private function raw(string $message): array
    {
        fwrite($this->pipes[0], $message . "\n");
        fflush($this->pipes[0]);
        $read = [$this->pipes[1]];
        $write = [];
        $except = [];
        self::assertSame(1, stream_select($read, $write, $except, 10), 'MCP response timed out.');
        $line = fgets($this->pipes[1]);
        self::assertIsString($line);
        /** @var array<string, mixed> $reply */
        $reply = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('2.0', $reply['jsonrpc']);
        return $reply;
    }

    /** @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function tool(string $name, array $arguments): array
    {
        return $this->request('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
    }

    /** @return array<string, mixed> */
    private function preview(): array
    {
        $reply = $this->tool('preview_import', ['file_path' => $this->file]);
        self::assertFalse($reply['result']['isError']);
        return $reply['result']['structuredContent'];
    }

    public function testPreviewIsReadonlyAndTokenSurvivesRestartWithIdempotentApply(): void
    {
        $this->initialize();
        $preview = $this->preview();
        self::assertSame(1, $preview['summary']['create']);
        self::assertSame('create', $preview['rows'][0]['action']);
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM enrolments'));
        self::assertSame(0, $this->scalar('SELECT revision FROM sync_state'));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM import_runs'));
        $this->stop();
        $this->start();
        $this->initialize();
        $args = ['file_path' => $this->file, 'preview_token' => $preview['preview_token']];
        $apply = $this->tool('apply_import', $args);
        self::assertFalse($apply['result']['isError']);
        self::assertFalse($apply['result']['structuredContent']['already_applied']);
        $retry = $this->tool('apply_import', $args);
        self::assertTrue($retry['result']['structuredContent']['already_applied']);
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM enrolments'));
        self::assertSame(1, $this->scalar('SELECT revision FROM sync_state'));
    }

    public function testMissingBogusTamperedAndOtherFileTokensCannotWrite(): void
    {
        $this->initialize();
        $preview = $this->preview();
        $missing = $this->tool('apply_import', ['file_path' => $this->file]);
        self::assertSame(-32602, $missing['error']['code']);
        $bad = $this->tool('apply_import', ['file_path' => $this->file, 'preview_token' => 'bogus']);
        self::assertTrue($bad['result']['isError']);
        $token = $preview['preview_token'];
        $tampered = substr($token, 0, -1) . (str_ends_with($token, '0') ? '1' : '0');
        $bad = $this->tool('apply_import', ['file_path' => $this->file, 'preview_token' => $tampered]);
        self::assertSame('INVALID_PREVIEW_TOKEN', $bad['result']['structuredContent']['error']['code']);
        $other = CsvFixture::write([CsvFixture::valid()]);
        try {
            $bad = $this->tool('apply_import', ['file_path' => $other, 'preview_token' => $token]);
            self::assertSame('FILE_CHANGED', $bad['result']['structuredContent']['error']['code']);
        } finally {
            unlink($other);
        }
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM enrolments'));
    }

    public function testChangedOriginalFileAndChangedSnapshotCannotWrite(): void
    {
        $this->initialize();
        $preview = $this->preview();
        $original = file_get_contents($this->file);
        file_put_contents($this->file, "\n", FILE_APPEND);
        $args = ['file_path' => $this->file, 'preview_token' => $preview['preview_token']];
        $bad = $this->tool('apply_import', $args);
        self::assertSame('FILE_CHANGED', $bad['result']['structuredContent']['error']['code']);
        file_put_contents($this->file, $original);
        file_put_contents($this->directory($preview) . '/source.csv', "\n", FILE_APPEND);
        $bad = $this->tool('apply_import', $args);
        self::assertSame('STALE_PREVIEW', $bad['result']['structuredContent']['error']['code']);
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM enrolments'));
    }

    public function testExpiredPreviewAndDatabaseDriftCannotWrite(): void
    {
        $this->initialize();
        $expired = $this->preview();
        (new PDO('sqlite:' . $this->directory($expired) . '/import.sqlite'))
            ->exec("UPDATE metadata SET value='1' WHERE key='expires_at'");
        $bad = $this->tool('apply_import', ['file_path' => $this->file, 'preview_token' => $expired['preview_token']]);
        self::assertSame('PREVIEW_EXPIRED', $bad['result']['structuredContent']['error']['code']);
        $first = $this->preview();
        $second = $this->preview();
        $ok = $this->tool('apply_import', ['file_path' => $this->file, 'preview_token' => $second['preview_token']]);
        self::assertFalse($ok['result']['isError']);
        $bad = $this->tool('apply_import', ['file_path' => $this->file, 'preview_token' => $first['preview_token']]);
        self::assertSame('STALE_PREVIEW', $bad['result']['structuredContent']['error']['code']);
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM enrolments'));
    }

    public function testProtocolValidationRecoveryAndToolSchemas(): void
    {
        self::assertSame(-32700, $this->raw('{')['error']['code']);
        self::assertSame(-32600, $this->raw('[]')['error']['code']);
        self::assertSame(-32600, $this->raw(str_repeat('x', 70000))['error']['code']);
        self::assertSame(-32002, $this->request('tools/list')['error']['code']);
        $this->initialize();
        $list = $this->request('tools/list');
        self::assertSame(['preview_import', 'apply_import'], array_column($list['result']['tools'], 'name'));
        self::assertSame(['file_path', 'preview_token'], $list['result']['tools'][1]['inputSchema']['required']);
        self::assertSame([], $this->request('ping')['result']);
        self::assertSame(-32601, $this->request('unknown')['error']['code']);
        $invalid = $this->tool('preview_import', ['file_path' => ['unexpected']]);
        self::assertSame(-32602, $invalid['error']['code']);
        $invalid = $this->tool('preview_import', ['file_path' => $this->file, 'extra' => 'unexpected']);
        self::assertSame(-32602, $invalid['error']['code']);
        $this->preview();
    }

    public function testMissingAndMalformedFilesAreToolErrorsWithoutProtocolCorruption(): void
    {
        $this->initialize();
        $bad = $this->tool('preview_import', ['file_path' => $this->root . '/missing.csv']);
        self::assertSame('FILE_UNAVAILABLE', $bad['result']['structuredContent']['error']['code']);
        file_put_contents($this->file, "email,first_name\nbroken,row\n");
        $bad = $this->tool('preview_import', ['file_path' => $this->file]);
        self::assertSame('INVALID_CSV', $bad['result']['structuredContent']['error']['code']);
        self::assertSame([], $this->request('ping')['result']);
        self::assertSame([], glob($this->root . '/previews/enrolment-*'));
    }

    /** @param array<string, mixed> $preview */
    private function directory(array $preview): string
    {
        return $this->root . '/previews/enrolment-' . str_replace('-', '', $preview['preview_id']);
    }

    private function scalar(string $sql): int
    {
        $statement = $this->pdo->query($sql);
        self::assertNotFalse($statement);
        return (int) $statement->fetchColumn();
    }

    public function testBusyPreviewRefusesApplyAndRecoversAfterLockRelease(): void
    {
        $this->initialize();
        $preview = $this->preview();
        $lock = fopen($this->directory($preview) . '/.lock', 'c');
        self::assertNotFalse($lock);
        try {
            self::assertTrue(flock($lock, LOCK_EX));
            $args = ['file_path' => $this->file, 'preview_token' => $preview['preview_token']];
            $bad = $this->tool('apply_import', $args);
            self::assertSame('PREVIEW_BUSY', $bad['result']['structuredContent']['error']['code']);
            self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM enrolments'));
            flock($lock, LOCK_UN);
            self::assertFalse($this->tool('apply_import', $args)['result']['isError']);
        } finally {
            fclose($lock);
        }
    }

    public function testSamplePreviewMatchesCliTuplePrefixWithoutWritingDatabase(): void
    {
        $this->initialize();
        $sample = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';
        $reply = $this->tool('preview_import', ['file_path' => $sample]);
        $preview = $reply['result']['structuredContent'];
        self::assertSame(['total' => 36, 'create' => 32, 'update' => 0, 'unchanged' => 0,
            'skip' => 2, 'conflict' => 2], $preview['summary']);
        $process = proc_open(
            [PHP_BINARY, 'bin/sync', 'import', '--file', $sample, '--dry-run', '--format=json'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            array_replace(getenv(), ['DATABASE_URL' => '', 'DB_NAME' => $this->database->testConfig->database]),
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        self::assertSame('', stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process));
        $cli = json_decode((string) $stdout, true, 512, JSON_THROW_ON_ERROR);
        foreach ($preview['rows'] as $index => $row) {
            self::assertSame($cli['rows'][$index], array_intersect_key($row, array_flip(['line', 'action', 'reason'])));
        }
        self::assertCount(25, $preview['rows']);
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM enrolments'));
    }

    private function removeTree(string $path): void
    {
        foreach (scandir($path) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $child = $path . '/' . $name;
            if (is_dir($child) && !is_link($child)) {
                $this->removeTree($child);
            } else {
                unlink($child);
            }
        }
        rmdir($path);
    }
}
