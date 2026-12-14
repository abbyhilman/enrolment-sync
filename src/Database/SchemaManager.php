<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use PDO;
use RuntimeException;
use Throwable;

final readonly class SchemaManager
{
    public function __construct(private PDO $pdo)
    {
    }

    public function createSchema(): void
    {
        $sql = file_get_contents(dirname(__DIR__, 2) . '/sql/schema.sql');
        if ($sql === false) {
            throw new RuntimeException('Schema definition is unavailable.');
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec("SELECT pg_advisory_xact_lock(hashtext('enrolment_sync_schema'))");
            $this->pdo->exec($sql);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }
}
