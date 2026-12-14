<?php

declare(strict_types=1);

namespace EnrolmentSync\Core\Index;

use EnrolmentSync\Core\Model\ValidatedRecord;
use Generator;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

/**
 * A private, disk-backed workspace. The caller owns its lifetime with try/finally.
 * @phpstan-type ImportRow array{line: int, action: string, reason: string, detail: string,
 *     values_json: string, raw_json: string, headers_json: string, changes_json: string}
 */
final class TempImportStore
{
    private ?PDO $pdo = null;
    private ?PDOStatement $insertStatement = null;
    private string $directory;
    private int $batchCount = 0;
    private bool $retained = false;

    public function __construct(?string $parentDirectory = null, ?string $existingDirectory = null)
    {
        $this->directory = $existingDirectory
            ?? ($parentDirectory ?? sys_get_temp_dir()) . '/enrolment-' . bin2hex(random_bytes(16));
        if ($existingDirectory === null && !mkdir($this->directory, 0700)) {
            throw new RuntimeException('Unable to create import workspace.');
        }
        if ($existingDirectory !== null && !is_file($this->directory . '/import.sqlite')) {
            throw new RuntimeException('Import workspace is unavailable.');
        }
        try {
            $this->pdo = new PDO('sqlite:' . $this->directory . '/import.sqlite', null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $this->pdo->exec('PRAGMA journal_mode = DELETE');
            $this->pdo->exec('PRAGMA synchronous = OFF');
            $this->pdo->exec('PRAGMA cache_size = -2048');
            $this->pdo->exec('PRAGMA temp_store = FILE');
            if ($existingDirectory !== null) {
                $this->retained = true;
                return;
            }
            $this->pdo->exec(<<<'SQL'
                CREATE TABLE rows (
                    line INTEGER PRIMARY KEY, email TEXT NOT NULL, course_code TEXT NOT NULL,
                    role TEXT NOT NULL, source_updated_at TEXT NOT NULL, valid INTEGER NOT NULL,
                    action TEXT NOT NULL, reason TEXT NOT NULL, detail TEXT NOT NULL,
                    values_json TEXT NOT NULL, raw_json TEXT NOT NULL, headers_json TEXT NOT NULL,
                    changes_json TEXT NOT NULL DEFAULT '{}'
                );
                CREATE TABLE metadata (key TEXT PRIMARY KEY, value TEXT NOT NULL);
                CREATE INDEX rows_identity ON rows(email, course_code, line) WHERE valid = 1;
                CREATE INDEX rows_action ON rows(action, line);
                CREATE INDEX rows_reason ON rows(reason, line);
                SQL);
        } catch (Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    public function directory(): string
    {
        return $this->directory;
    }

    public function database(): PDO
    {
        return $this->pdo ?? throw new RuntimeException('Import workspace is closed.');
    }

    public function add(ValidatedRecord $record): void
    {
        $pdo = $this->database();
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
        }
        $statement = $this->insertStatement ??= $pdo->prepare(<<<'SQL'
            INSERT INTO rows (
                line, email, course_code, role, source_updated_at, valid, action, reason,
                detail, values_json, raw_json, headers_json
            ) VALUES (
                :line, :email, :course, :role, :updated, :valid,
                :action, :reason, :detail, :values_json, :raw_json, :headers_json
            )
            SQL);
        $statement->execute([
            'line' => $record->source->line,
            'email' => $record->values['email'],
            'course' => $record->values['course_code'],
            'role' => $record->values['role'],
            'updated' => $record->values['source_updated_at'],
            'valid' => (int) $record->isValid(),
            'action' => $record->isValid() ? 'create' : 'skip',
            'reason' => $record->reason->value,
            'detail' => implode(' ', $record->details),
            'values_json' => json_encode($record->values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'raw_json' => json_encode($record->source->raw, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'headers_json' => json_encode($record->source->headers, JSON_THROW_ON_ERROR),
        ]);
        if (++$this->batchCount === 1000) {
            $pdo->commit();
            $this->batchCount = 0;
        }
    }

    public function finishWriting(): void
    {
        if ($this->database()->inTransaction()) {
            $this->database()->commit();
        }
        $this->batchCount = 0;
    }

    public function retain(): void
    {
        $this->retained = true;
    }

    public function discard(): void
    {
        $this->retained = false;
        $this->close();
    }

    public function setMetadata(string $key, string $value): void
    {
        $this->database()->prepare('INSERT OR REPLACE INTO metadata VALUES (?, ?)')->execute([$key, $value]);
    }

    public function metadata(string $key): string
    {
        $statement = $this->database()->prepare('SELECT value FROM metadata WHERE key = ?');
        $statement->execute([$key]);
        $value = $statement->fetchColumn();
        if (!is_string($value)) {
            throw new RuntimeException('Import metadata is unavailable.');
        }
        return $value;
    }

    /** @return Generator<int, ImportRow> */
    public function rows(): Generator
    {
        $statement = $this->database()->query(
            'SELECT line, action, reason, detail, values_json, raw_json, headers_json, changes_json '
            . 'FROM rows ORDER BY line',
        );
        if ($statement === false) {
            throw new RuntimeException('Unable to read import results.');
        }
        while (($row = $statement->fetch()) !== false) {
            /** @var ImportRow $row */
            yield $row;
        }
    }

    /** @return array<string, int> */
    public function summary(): array
    {
        $summary = ['total' => 0, 'create' => 0, 'update' => 0, 'unchanged' => 0, 'skip' => 0, 'conflict' => 0];
        $statement = $this->database()->query('SELECT action, COUNT(*) AS count FROM rows GROUP BY action');
        if ($statement === false) {
            throw new RuntimeException('Unable to summarise import results.');
        }
        while (($row = $statement->fetch()) !== false) {
            /** @var array{action: string, count: int|string} $row */
            $count = (int) $row['count'];
            $summary[$row['action']] = $count;
            $summary['total'] += $count;
        }
        return $summary;
    }

    public function close(): void
    {
        if ($this->pdo !== null && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->insertStatement = null;
        $this->pdo = null;
        if ($this->retained) {
            return;
        }
        $files = [
            'source.csv', '.lock', 'import.sqlite', 'import.sqlite-journal', 'import.sqlite-wal', 'import.sqlite-shm',
        ];
        foreach ($files as $name) {
            $path = $this->directory . '/' . $name;
            if (is_file($path) && !unlink($path)) {
                throw new RuntimeException('Unable to remove temporary import file.');
            }
        }
        if (is_dir($this->directory) && !rmdir($this->directory)) {
            throw new RuntimeException('Unable to remove import workspace.');
        }
    }

    public function __destruct()
    {
        try {
            $this->close();
        } catch (RuntimeException) {
            error_log('Temporary import workspace cleanup failed.');
        }
    }
}
