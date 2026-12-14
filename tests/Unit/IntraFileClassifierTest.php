<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Core\Classification\IntraFileClassifier;
use EnrolmentSync\Core\Csv\CsvException;
use EnrolmentSync\Tests\Support\CsvFixture;
use PHPUnit\Framework\TestCase;

final class IntraFileClassifierTest extends TestCase
{
    public function testSampleHasExpectedFileOnlyCounts(): void
    {
        $store = (new IntraFileClassifier())->classify(dirname(__DIR__, 2) . '/sample/enrolments_sample.csv');
        $directory = $store->directory();
        try {
            self::assertSame(
                ['total' => 36, 'create' => 32, 'update' => 0, 'unchanged' => 0, 'skip' => 2, 'conflict' => 2],
                $store->summary(),
            );
            $rows = iterator_to_array($store->rows());
            self::assertSame('invalid_email', $rows[4]['reason']);
            self::assertSame('missing_field', $rows[9]['reason']);
            self::assertSame('role_conflict_in_file', $rows[14]['reason']);
            self::assertSame('role_conflict_in_file', $rows[15]['reason']);
            self::assertStringContainsString("O'Brien", $rows[12]['values_json']);
        } finally {
            $store->close();
        }
        self::assertDirectoryDoesNotExist($directory);
    }

    public function testFirstValidOccurrenceWinsAndInvalidOpposingRoleIsExcluded(): void
    {
        $path = CsvFixture::write([
            CsvFixture::valid(),
            CsvFixture::valid(['source_updated_at' => '2026-02-10T08:00:00']),
            CsvFixture::valid(['source_updated_at' => '2026-02-12T08:00:00']),
            CsvFixture::valid(['source_updated_at' => '2026-02-11T08:00:00']),
            CsvFixture::valid(['role' => 'teacher', 'last_name' => '']),
        ]);
        try {
            $store = (new IntraFileClassifier())->classify($path);
            try {
                $rows = iterator_to_array($store->rows());
                self::assertSame(
                    ['ok', 'stale_source', 'duplicate_in_file', 'duplicate_in_file', 'missing_field'],
                    array_column($rows, 'reason'),
                );
            } finally {
                $store->close();
            }
        } finally {
            unlink($path);
        }
    }

    public function testRoleConflictOverridesDuplicateAndStaleForEveryValidMember(): void
    {
        $path = CsvFixture::write([
            CsvFixture::valid(), CsvFixture::valid(),
            CsvFixture::valid(['source_updated_at' => '2026-01-01T00:00:00']),
            CsvFixture::valid(['email' => ' STUDENT@EXAMPLE.COM ', 'role' => 'teacher']),
        ]);
        try {
            $store = (new IntraFileClassifier())->classify($path);
            try {
                self::assertSame(4, $store->summary()['conflict']);
                self::assertSame(
                    ['conflict', 'conflict', 'conflict', 'conflict'],
                    array_column(iterator_to_array($store->rows()), 'action'),
                );
            } finally {
                $store->close();
            }
        } finally {
            unlink($path);
        }
    }

    public function testMalformedCsvCleansWorkspaceAfterCommittedBatch(): void
    {
        $parent = sys_get_temp_dir() . '/sync-cleanup-' . bin2hex(random_bytes(8));
        mkdir($parent, 0700);
        $path = CsvFixture::write((static function () {
            for ($i = 0; $i < 1001; $i++) {
                yield CsvFixture::valid(['email' => 'user' . $i . '@example.com']);
            }
        })());
        file_put_contents($path, '"unclosed', FILE_APPEND);
        try {
            try {
                (new IntraFileClassifier())->classify($path, $parent);
                self::fail('Expected malformed CSV rejection.');
            } catch (CsvException) {
                self::assertSame([], glob($parent . '/*'));
            }
        } finally {
            unlink($path);
            rmdir($parent);
        }
    }
}
