<?php

declare(strict_types=1);

namespace EnrolmentSync\Core\Diff;

use EnrolmentSync\Core\Index\TempImportStore;
use PDO;

final class DatabaseDiffClassifier
{
    public const array FIELDS = [
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at',
    ];

    public function compare(TempImportStore $store, PDO $postgres): void
    {
        $last = 0;
        $sqlite = $store->database();
        $select = $sqlite->prepare(
            "SELECT line, values_json FROM rows WHERE action = 'create' AND line > ? ORDER BY line LIMIT 500",
        );
        $update = $sqlite->prepare('UPDATE rows SET action=?, reason=?, detail=?, changes_json=? WHERE line=?');
        while (true) {
            $select->execute([$last]);
            /** @var list<array{line: int, values_json: string}> $batch */
            $batch = $select->fetchAll();
            $select->closeCursor();
            if ($batch === []) {
                break;
            }
            $pairs = [];
            $params = [];
            $incoming = [];
            foreach ($batch as $row) {
                /** @var array<string, string> $values */
                $values = json_decode($row['values_json'], true, 512, JSON_THROW_ON_ERROR);
                $incoming[$row['line']] = $values;
                $pairs[] = '(?, ?)';
                array_push($params, $values['email'], $values['course_code']);
            }
            $columns = 'email, first_name, last_name, course_code, role, status';
            foreach (['starts_at', 'ends_at', 'source_updated_at'] as $field) {
                $columns .= ", to_char($field AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS $field";
            }
            $query = $postgres->prepare(
                "SELECT $columns FROM enrolments WHERE (email, course_code) IN (" . implode(',', $pairs) . ')',
            );
            $query->execute($params);
            $existing = [];
            while (($dbRow = $query->fetch()) !== false) {
                /** @var array<string, string> $dbRow */
                $existing[$this->identity($dbRow)] = $dbRow;
            }
            $sqlite->beginTransaction();
            foreach ($incoming as $line => $values) {
                $before = $existing[$this->identity($values)] ?? null;
                $changes = [];
                foreach (self::FIELDS as $field) {
                    if (($before[$field] ?? null) !== $values[$field]) {
                        $changes[$field] = ['before' => $before[$field] ?? null, 'after' => $values[$field]];
                    }
                }
                [$action, $reason, $detail] = match (true) {
                    $before === null => ['create', 'ok', 'New enrolment.'],
                    $values['source_updated_at'] < $before['source_updated_at'] => [
                        'skip', 'stale_source', 'The database has a newer source version.',
                    ],
                    $changes === [] => ['unchanged', 'ok', 'Already up to date.'],
                    $values['source_updated_at'] === $before['source_updated_at'] => [
                        'skip', 'stale_source', 'An equal source timestamp cannot replace different stored values.',
                    ],
                    default => ['update', 'ok', 'Newer source version; review the field changes.'],
                };
                $update->execute([$action, $reason, $detail, json_encode($changes, JSON_THROW_ON_ERROR), $line]);
                $last = $line;
            }
            $sqlite->commit();
        }
    }

    /** @param array<string, string> $values */
    private function identity(array $values): string
    {
        return json_encode([$values['email'], $values['course_code']], JSON_THROW_ON_ERROR);
    }
}
