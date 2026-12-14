<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Core\ImportService;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\SchemaManager;
use EnrolmentSync\Tests\Support\CsvFixture;
use EnrolmentSync\Tests\Support\TestDatabase;
use PDO;
use PHPUnit\Framework\TestCase;

final class ImportApiTest extends TestCase
{
    private PDO $pdo;
    private TestDatabase $database;
    private string $root;
    private string $base;
    /** @var resource */
    private $server;

    protected function setUp(): void
    {
        $this->database = TestDatabase::fromEnvironment();
        $this->database->resetPublicSchema();
        $this->pdo = ConnectionFactory::connect($this->database->testConfig);
        (new SchemaManager($this->pdo))->createSchema();
        $this->root = sys_get_temp_dir() . '/sync-api-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $address = stream_socket_get_name($socket, false);
        self::assertNotFalse($address);
        fclose($socket);
        $this->base = 'http://' . $address;
        $env = array_replace(getenv(), [
            'DATABASE_URL' => '', 'DB_NAME' => $this->database->testConfig->database,
            'PREVIEW_STORAGE' => $this->root . '/previews',
        ]);
        unset($env['PHP_CLI_SERVER_WORKERS']);
        $process = proc_open(
            [PHP_BINARY, '-S', $address, '-t', 'public', 'public/index.php'],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $this->root . '/server.log', 'a'],
                2 => ['file', $this->root . '/server.log', 'a'],
            ],
            $pipes,
            dirname(__DIR__, 2),
            $env
        );
        self::assertIsResource($process);
        $this->server = $process;
        $deadline = microtime(true) + 5;
        do {
            $request = curl_init($this->base . '/api/health');
            curl_setopt_array($request, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT_MS => 100]);
            $response = curl_exec($request);
            curl_close($request);
            if (is_string($response) && str_contains($response, 'connected')) {
                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        self::fail('Isolated API server did not become ready.');
    }

    protected function tearDown(): void
    {
        proc_terminate($this->server);
        proc_close($this->server);
        $this->removeTree($this->root);
        $this->database->resetPublicSchema();
    }

    private function removeTree(string $path): void
    {
        foreach (scandir($path) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $file = $path . '/' . $name;
            if (is_dir($file) && !is_link($file)) {
                $this->removeTree($file);
            } else {
                unlink($file);
            }
        }
        rmdir($path);
    }

    /** @param array<string, mixed>|null $body
     * @return array{int, string}
     */
    private function request(string $path, ?array $body = null, bool $multipart = false): array
    {
        $request = curl_init($this->base . $path);
        curl_setopt_array($request, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
        if ($body !== null) {
            curl_setopt($request, CURLOPT_POST, true);
            curl_setopt($request, CURLOPT_POSTFIELDS, $multipart ? $body : json_encode($body, JSON_THROW_ON_ERROR));
            if (!$multipart) {
                curl_setopt($request, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            }
        }
        $response = curl_exec($request);
        self::assertIsString($response, curl_error($request));
        $status = (int) curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        curl_close($request);
        return [$status, $response];
    }

    /** @return array<string, mixed> */
    private function preview(?string $path = null): array
    {
        [$status, $response] = $this->request('/api/imports/preview', [
            'file' => new \CURLFile($path ?? dirname(__DIR__, 2) . '/sample/enrolments_sample.csv', 'text/csv'),
        ], true);
        self::assertSame(201, $status, $response);
        /** @var array<string, mixed> $data */
        $data = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
        return $data;
    }

    public function testRealUploadFilterPaginationRejectsApplyAndRetry(): void
    {
        $preview = $this->preview();
        self::assertSame(36, $preview['summary']['total']);
        self::assertSame(32, $preview['summary']['create']);
        self::assertSame(25, count($preview['rows']));
        $count = $this->pdo->query('SELECT COUNT(*) FROM enrolments');
        self::assertNotFalse($count);
        self::assertSame(0, (int) $count->fetchColumn());
        $id = $preview['preview_id'];
        [$status, $json] = $this->request("/api/imports/$id/rows?action=conflict&per_page=1&page=2");
        self::assertSame(200, $status, $json);
        $filtered = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $filtered['pagination']['total_items']);
        self::assertSame(16, $filtered['rows'][0]['line']);
        [$status, $json] = $this->request("/api/imports/$id/rows?q=O%27Brien");
        self::assertSame(200, $status, $json);
        self::assertSame(1, json_decode($json, true, 512, JSON_THROW_ON_ERROR)['pagination']['total_items']);
        [$status, $rejects] = $this->request("/api/imports/$id/rejects.csv");
        self::assertSame(200, $status);
        $lines = array_values(array_filter(explode("\r\n", $rejects)));
        self::assertCount(5, $lines);
        self::assertSame(403, $this->request("/api/imports/$id/apply", [])[0]);
        self::assertSame(403, $this->request("/api/imports/$id/apply", ['preview_token' => 'wrong'])[0]);
        $token = ['preview_token' => $preview['preview_token']];
        [$status, $json] = $this->request("/api/imports/$id/apply", $token);
        self::assertSame(200, $status, $json);
        self::assertFalse(json_decode($json, true, 512, JSON_THROW_ON_ERROR)['already_applied']);
        [$status, $json] = $this->request("/api/imports/$id/apply", $token);
        self::assertSame(200, $status, $json);
        self::assertTrue(json_decode($json, true, 512, JSON_THROW_ON_ERROR)['already_applied']);
        $count = $this->pdo->query('SELECT COUNT(*) FROM enrolments');
        self::assertNotFalse($count);
        self::assertSame(32, (int) $count->fetchColumn());
    }

    public function testStalePreviewDifferentFileTokenAndExpiredPreview(): void
    {
        $first = $this->preview();
        $second = $this->preview();
        $id = $first['preview_id'];
        $otherToken = ['preview_token' => $second['preview_token']];
        self::assertSame(403, $this->request("/api/imports/$id/apply", $otherToken)[0]);
        $path = CsvFixture::write([CsvFixture::valid(['email' => 'different@example.com'])]);
        try {
            (new ImportService($this->pdo))->import($path)->close();
        } finally {
            unlink($path);
        }
        $firstToken = ['preview_token' => $first['preview_token']];
        self::assertSame(409, $this->request("/api/imports/$id/apply", $firstToken)[0]);
        $databaseFile = $this->root . '/previews/enrolment-' . str_replace('-', '', (string) $id) . '/import.sqlite';
        (new PDO('sqlite:' . $databaseFile))->exec("UPDATE metadata SET value='1' WHERE key='expires_at'");
        self::assertSame(404, $this->request("/api/imports/$id/rows")[0]);
    }

    public function testCliAndApiClassificationsMatchForEverySampleRecord(): void
    {
        $edge = CsvFixture::write([
            CsvFixture::valid(),
            CsvFixture::valid(['source_updated_at' => '2026-02-10T08:00:00']),
            CsvFixture::valid(['source_updated_at' => '2026-02-12T08:00:00']),
            CsvFixture::valid(['email' => 'invalid']),
            CsvFixture::valid(['email' => 'conflict@example.com']),
            CsvFixture::valid(['starts_at' => 'invalid']),
            CsvFixture::valid(['ends_at' => '2026-01-01T00:00:00']),
            CsvFixture::valid(['role' => 'teacher', 'last_name' => '']),
            CsvFixture::valid(['email' => 'conflict@example.com', 'role' => 'teacher']),
        ]);
        try {
            foreach ([dirname(__DIR__, 2) . '/sample/enrolments_sample.csv', $edge] as $path) {
                foreach (['initial', 'reimport'] as $pass) {
                    if ($pass === 'reimport') {
                        (new ImportService($this->pdo))->import($path)->close();
                    }
                    $preview = $this->preview($path);
                    $id = (string) $preview['preview_id'];
                    [$status, $response] = $this->request("/api/imports/$id/rows?per_page=200");
                    self::assertSame(200, $status);
                    $api = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
                    $process = proc_open(
                        [PHP_BINARY, 'bin/sync', 'import', '--file', $path, '--dry-run', '--format=json'],
                        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                        $pipes,
                        dirname(__DIR__, 2),
                        array_replace(getenv(), [
                            'DATABASE_URL' => '', 'DB_NAME' => $this->database->testConfig->database,
                        ]),
                    );
                    self::assertIsResource($process);
                    $stdout = stream_get_contents($pipes[1]);
                    $stderr = stream_get_contents($pipes[2]);
                    fclose($pipes[1]);
                    fclose($pipes[2]);
                    self::assertSame(0, proc_close($process), (string) $stderr);
                    $cli = json_decode((string) $stdout, true, 512, JSON_THROW_ON_ERROR);
                    $tuples = array_map(static fn(array $row): array => [
                    'line' => $row['line'], 'action' => $row['action'], 'reason' => $row['reason'],
                ], $api['rows']);
                    self::assertSame($cli['rows'], $tuples);
                }
            }
        } finally {
            unlink($edge);
        }
    }

    public function testMalformedCsvAndInvalidParametersFailCleanly(): void
    {
        self::assertSame(400, $this->request('/api/imports/preview', [])[0]);
        $file = tempnam($this->root, 'bad-');
        self::assertNotFalse($file);
        file_put_contents($file, "email,role\nx,student\n");
        self::assertSame(422, $this->request('/api/imports/preview', ['file' => new \CURLFile($file)], true)[0]);
        $data = $this->preview();
        $id = $data['preview_id'];
        self::assertSame(400, $this->request("/api/imports/$id/rows?per_page=999")[0]);
        self::assertSame(400, $this->request("/api/imports/$id/rows?action[]=create")[0]);
        foreach (['per_page=0', 'page=-1', 'action=delete', 'reason=unknown', 'reason[]=ok'] as $invalid) {
            self::assertSame(400, $this->request("/api/imports/$id/rows?$invalid")[0]);
        }
        self::assertSame(400, $this->request("/api/imports/$id/rows?q=" . str_repeat('a', 201))[0]);
        self::assertSame(405, $this->request("/api/imports/$id/apply")[0]);
        self::assertSame(405, $this->request("/api/imports/$id/rows", [])[0]);
        [$status, $json] = $this->request("/api/imports/$id/rows?q=%25");
        self::assertSame(200, $status);
        self::assertSame(0, json_decode($json, true, 512, JSON_THROW_ON_ERROR)['pagination']['total_items']);
        [$status, $json] = $this->request("/api/imports/$id/rows?page=999");
        self::assertSame(200, $status);
        self::assertSame(2, json_decode($json, true, 512, JSON_THROW_ON_ERROR)['pagination']['page']);
        $count = $this->pdo->query('SELECT COUNT(*) FROM enrolments');
        self::assertNotFalse($count);
        self::assertSame(0, (int) $count->fetchColumn());
        self::assertSame(404, $this->request('/api/imports/00000000-0000-0000-0000-000000000000/rows')[0]);
    }
}
