<?php

declare(strict_types=1);

namespace EnrolmentSync\Core\Classification;

use EnrolmentSync\Core\Csv\CsvStreamReader;
use EnrolmentSync\Core\Csv\CsvException;
use EnrolmentSync\Core\Index\TempImportStore;
use EnrolmentSync\Core\Validation\RecordValidator;
use Throwable;

final readonly class IntraFileClassifier
{
    public function __construct(
        private CsvStreamReader $reader = new CsvStreamReader(),
        private RecordValidator $validator = new RecordValidator(),
    ) {
    }

    /** File-only classification: create candidates still require database comparison (T07). */
    public function classify(string $path, ?string $workspaceParent = null): TempImportStore
    {
        $store = new TempImportStore($workspaceParent);
        try {
            $snapshot = $store->directory() . '/source.csv';
            if (!is_file($path) || !is_readable($path) || !copy($path, $snapshot)) {
                throw new CsvException('CSV file is missing or unreadable.');
            }
            chmod($snapshot, 0600);
            foreach ($this->reader->read($snapshot) as $row) {
                $store->add($this->validator->validate($row));
            }
            $store->finishWriting();
            $store->database()->exec(<<<'SQL'
                CREATE TABLE identity_groups AS
                SELECT email, course_code, COUNT(DISTINCT role) AS roles, MIN(line) AS first_line
                FROM rows WHERE valid = 1 GROUP BY email, course_code;
                CREATE UNIQUE INDEX groups_identity ON identity_groups(email, course_code);

                UPDATE rows AS r SET
                    action = CASE WHEN g.roles > 1 THEN 'conflict' ELSE 'skip' END,
                    reason = CASE
                        WHEN g.roles > 1 THEN 'role_conflict_in_file'
                        WHEN r.source_updated_at < first.source_updated_at THEN 'stale_source'
                        ELSE 'duplicate_in_file' END,
                    detail = CASE
                        WHEN g.roles > 1 THEN 'Different roles occur for this email and course in the file.'
                        WHEN r.source_updated_at < first.source_updated_at THEN 'Older than the first valid occurrence.'
                        ELSE 'The first valid occurrence wins.' END
                FROM identity_groups AS g JOIN rows AS first ON first.line = g.first_line
                WHERE r.valid = 1 AND r.email = g.email AND r.course_code = g.course_code
                    AND (g.roles > 1 OR r.line > g.first_line);
                DROP TABLE identity_groups;
                SQL);
            return $store;
        } catch (Throwable $error) {
            $store->close();
            throw $error;
        }
    }
}
