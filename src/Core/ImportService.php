<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

use EnrolmentSync\Core\Apply\StalePreviewException;
use EnrolmentSync\Core\Classification\IntraFileClassifier;
use EnrolmentSync\Core\Diff\DatabaseDiffClassifier;
use EnrolmentSync\Core\Index\TempImportStore;
use PDO;
use RuntimeException;
use Throwable;

final readonly class ImportService
{
    public function __construct(private PDO $pdo, private int $lockTimeoutMilliseconds = 10000)
    {
    }

    public function preview(string $path, ?string $parent = null): TempImportStore
    {
        $store = (new IntraFileClassifier())->classify($path, $parent);
        try {
            $this->pdo->beginTransaction();
            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $this->describe($store);
            $this->pdo->commit();
            return $store;
        } catch (Throwable $error) {
            $this->rollback();
            $store->close();
            throw $error;
        }
    }

    public function import(string $path): TempImportStore
    {
        $store = (new IntraFileClassifier())->classify($path);
        try {
            $this->lock();
            $this->describe($store);
            $this->write($store);
            $this->pdo->commit();
            return $store;
        } catch (Throwable $error) {
            $this->rollback();
            $store->close();
            throw $error;
        }
    }

    /** @return array{summary: array<string, int>, already_applied: bool, db_revision: int} */
    public function apply(TempImportStore $store, string $previewId): array
    {
        try {
            $this->lock();
            if (!hash_equals($store->metadata('file_sha256'), $this->hash($store))) {
                throw new StalePreviewException('The uploaded file changed. Preview it again.');
            }
            $history = $this->applied($previewId);
            if ($history !== null) {
                $revision = $this->revision();
                $this->pdo->commit();
                return ['summary' => $history, 'already_applied' => true, 'db_revision' => $revision];
            }
            if ($this->revision() !== (int) $store->metadata('db_revision')) {
                throw new StalePreviewException('Database state changed. Preview the file again before applying.');
            }
            $this->write($store);
            $summary = $store->summary();
            $this->pdo->prepare(<<<'SQL'
                INSERT INTO import_runs (preview_id, file_sha256, status, summary_json)
                VALUES (?, ?, 'applied', ?::jsonb)
                SQL)->execute([$previewId, $this->hash($store), json_encode($summary, JSON_THROW_ON_ERROR)]);
            $revision = $this->revision();
            $this->pdo->commit();
            return ['summary' => $summary, 'already_applied' => false, 'db_revision' => $revision];
        } catch (Throwable $error) {
            $this->rollback();
            throw $error;
        }
    }

    /** @return array<string, int>|null */
    public function applied(string $previewId): ?array
    {
        $query = $this->pdo->prepare("SELECT summary_json FROM import_runs WHERE preview_id=? AND status='applied'");
        $query->execute([$previewId]);
        $json = $query->fetchColumn();
        if (!is_string($json)) {
            return null;
        }
        /** @var array<string, int> $summary */
        $summary = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        return $summary;
    }

    private function describe(TempImportStore $store): void
    {
        $store->setMetadata('db_revision', (string) $this->revision());
        $store->setMetadata('file_sha256', $this->hash($store));
        (new DatabaseDiffClassifier())->compare($store, $this->pdo);
    }

    public function revision(): int
    {
        $query = $this->pdo->query('SELECT revision FROM sync_state WHERE id=1');
        if ($query === false || ($revision = $query->fetchColumn()) === false) {
            throw new RuntimeException('Schema is not initialised. Run create-schema first.');
        }
        return (int) $revision;
    }

    private function lock(): void
    {
        $this->pdo->beginTransaction();
        $timeout = max(1, min(60000, $this->lockTimeoutMilliseconds));
        $this->pdo->exec("SET LOCAL lock_timeout = '$timeout" . "ms'");
        $this->pdo->exec("SELECT pg_advisory_xact_lock(hashtext('enrolment_sync_apply'))");
    }

    private function hash(TempImportStore $store): string
    {
        $hash = hash_file('sha256', $store->directory() . '/source.csv');
        return $hash === false ? throw new RuntimeException('Import file is unavailable.') : $hash;
    }

    private function write(TempImportStore $store): void
    {
        $summary = $store->summary();
        $expected = $summary['create'] + $summary['update'];
        if ($expected === 0) {
            return;
        }
        $this->pdo->exec(<<<'SQL'
            CREATE TEMP TABLE import_staging (
                email TEXT, first_name TEXT, last_name TEXT, course_code TEXT, role TEXT,
                starts_at TIMESTAMPTZ, ends_at TIMESTAMPTZ, status TEXT, source_updated_at TIMESTAMPTZ
            ) ON COMMIT DROP
            SQL);
        $last = 0;
        $query = $store->database()->prepare(
            "SELECT line, values_json FROM rows WHERE action IN ('create','update') AND line>? ORDER BY line LIMIT 500",
        );
        while (true) {
            $query->execute([$last]);
            /** @var list<array{line: int, values_json: string}> $batch */
            $batch = $query->fetchAll();
            if ($batch === []) {
                break;
            }
            $params = [];
            foreach ($batch as $row) {
                /** @var array<string, string> $values */
                $values = json_decode($row['values_json'], true, 512, JSON_THROW_ON_ERROR);
                foreach (DatabaseDiffClassifier::FIELDS as $field) {
                    $params[] = $values[$field];
                }
                $last = $row['line'];
            }
            $placeholders = implode(',', array_fill(0, count($batch), '(?,?,?,?,?,?,?,?,?)'));
            $this->pdo->prepare('INSERT INTO import_staging VALUES ' . $placeholders)->execute($params);
        }
        $columns = implode(',', DatabaseDiffClassifier::FIELDS);
        $updates = [];
        foreach (array_diff(DatabaseDiffClassifier::FIELDS, ['email', 'course_code']) as $field) {
            $updates[] = "$field=EXCLUDED.$field";
        }
        $changed = $this->pdo->exec(
            "INSERT INTO enrolments ($columns) SELECT $columns FROM import_staging WHERE true "
            . 'ON CONFLICT (email,course_code) DO UPDATE SET ' . implode(',', $updates) . ',updated_at=NOW() '
            . 'WHERE EXCLUDED.source_updated_at > enrolments.source_updated_at',
        );
        if ($changed !== $expected) {
            throw new StalePreviewException('Database state changed during application. Preview again.');
        }
        $this->pdo->exec('UPDATE sync_state SET revision=revision+1, updated_at=NOW() WHERE id=1');
    }

    private function rollback(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }
}
