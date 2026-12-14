<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use EnrolmentSync\Core\Csv\CsvStreamReader;
use RuntimeException;

final class CsvFixture
{
    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    public static function valid(array $overrides = []): array
    {
        return array_replace([
            'email' => 'student@example.com', 'first_name' => 'Tāne', 'last_name' => "O'Brien",
            'course_code' => 'CS101', 'role' => 'student', 'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-11-11T17:00:00', 'status' => 'active',
            'source_updated_at' => '2026-02-11T08:00:00',
        ], $overrides);
    }

    /** @param iterable<array<string, string>> $rows */
    public static function write(iterable $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sync-csv-');
        if ($path === false) {
            throw new RuntimeException('Unable to create fixture.');
        }
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Unable to open fixture.');
        }
        try {
            fputcsv($handle, CsvStreamReader::REQUIRED_COLUMNS, ',', '"', '');
            foreach ($rows as $row) {
                fputcsv($handle, array_values($row), ',', '"', '');
            }
        } finally {
            fclose($handle);
        }
        return $path;
    }
}
