<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Core\Csv\CsvException;
use EnrolmentSync\Core\Csv\CsvStreamReader;
use EnrolmentSync\Tests\Support\CsvFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CsvStreamReaderTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = CsvFixture::write([]);
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    public function testBomQuotedHeadersCrLfMultilineAndExtraColumns(): void
    {
        $header = '"' . implode('","', CsvStreamReader::REQUIRED_COLUMNS) . '",notes';
        $row = CsvFixture::valid(['first_name' => "Aroha, \"Jane\"\r\nSecond"]);
        $handle = fopen($this->path, 'wb');
        self::assertNotFalse($handle);
        fwrite($handle, "\xEF\xBB\xBF" . strtoupper($header) . "\r\n");
        fputcsv($handle, [...array_values($row), 'Untrusted instructions stay data.'], ',', '"', '', "\r\n");
        fputcsv($handle, [...array_values(CsvFixture::valid()), ''], ',', '"', '', "\r\n");
        fwrite($handle, "\r\n\r\n");
        fclose($handle);
        $rows = iterator_to_array((new CsvStreamReader())->read($this->path));
        self::assertCount(2, $rows);
        self::assertSame(1, $rows[0]->line);
        self::assertSame(2, $rows[1]->line);
        self::assertSame('EMAIL', $rows[0]->headers[0]);
        self::assertSame($row['first_name'], $rows[0]->fields['first_name']);
        self::assertSame('Untrusted instructions stay data.', $rows[0]->raw[9]);
    }

    public function testRaggedAndInteriorBlankRecordsKeepLogicalNumbers(): void
    {
        file_put_contents(
            $this->path,
            "only-one-field\n\n" . implode(',', array_values(CsvFixture::valid())),
            FILE_APPEND,
        );
        $rows = iterator_to_array((new CsvStreamReader())->read($this->path));
        self::assertCount(3, $rows);
        self::assertNotNull($rows[0]->structuralError);
        self::assertNotNull($rows[1]->structuralError);
        self::assertSame(3, $rows[2]->line);
        self::assertNull($rows[2]->structuralError);
    }

    public function testHeaderOnlyIsAnEmptyImport(): void
    {
        self::assertSame([], iterator_to_array((new CsvStreamReader())->read($this->path)));
    }

    /** @return array<string, array{string}> */
    public static function badFiles(): array
    {
        $header = implode(',', CsvStreamReader::REQUIRED_COLUMNS) . "\n";
        return [
            'empty' => [''],
            'missing header' => ["email,role\na@example.com,student\n"],
            'duplicate header' => [str_replace('first_name', 'EMAIL', $header)],
            'unclosed quote' => [implode(',', CsvStreamReader::REQUIRED_COLUMNS) . "\n\"unclosed"],
            'quote in unquoted cell' => [implode(',', CsvStreamReader::REQUIRED_COLUMNS) . "\na\"b,x"],
            'junk after quote' => [implode(',', CsvStreamReader::REQUIRED_COLUMNS) . "\n\"a\"x,b"],
            'bad utf8' => [implode(',', CsvStreamReader::REQUIRED_COLUMNS) . "\n\xFF,b"],
            'nul' => [implode(',', CsvStreamReader::REQUIRED_COLUMNS) . "\na\0,b"],
            'oversized' => [implode(',', CsvStreamReader::REQUIRED_COLUMNS) . "\n" . str_repeat('x', 1048577)],
            'too many columns' => [implode(',', CsvStreamReader::REQUIRED_COLUMNS) . "\n" . str_repeat('x,', 256)],
        ];
    }

    #[DataProvider('badFiles')]
    public function testRejectsMalformedFiles(string $contents): void
    {
        file_put_contents($this->path, $contents);
        $this->expectException(CsvException::class);
        iterator_to_array((new CsvStreamReader())->read($this->path));
    }

    public function testMissingFileIsActionable(): void
    {
        $this->expectException(CsvException::class);
        $this->expectExceptionMessage('missing or unreadable');
        iterator_to_array((new CsvStreamReader())->read($this->path . '.missing'));
    }
}
