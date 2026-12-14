<?php

declare(strict_types=1);

namespace EnrolmentSync\Core\Csv;

use Generator;

final class CsvStreamReader
{
    public const array REQUIRED_COLUMNS = [
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at',
    ];
    public const int MAX_RECORD_BYTES = 1048576;
    private const int MAX_COLUMNS = 256;

    /** @return Generator<int, CsvRow> */
    public function read(string $path): Generator
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new CsvException('CSV file is missing or unreadable.');
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new CsvException('Unable to open CSV file.');
        }

        try {
            if (fread($handle, 3) !== "\xEF\xBB\xBF") {
                rewind($handle);
            }
            $headers = null;
            $originalHeaders = [];
            $line = 0;
            $pendingBlanks = 0;
            foreach ($this->records($handle) as $raw) {
                if ($headers === null) {
                    $raw[0] = preg_replace('/^\xEF\xBB\xBF/', '', $raw[0]) ?? $raw[0];
                    $originalHeaders = $raw;
                    $headers = array_map(static fn(string $name): string => strtolower(trim($name)), $raw);
                    if (count(array_unique($headers)) !== count($headers)) {
                        throw new CsvException('CSV contains duplicate headers.');
                    }
                    $missing = array_diff(self::REQUIRED_COLUMNS, $headers);
                    if ($missing !== []) {
                        throw new CsvException('CSV is missing required headers: ' . implode(', ', $missing) . '.');
                    }
                    continue;
                }
                if ($raw === ['']) {
                    $pendingBlanks++;
                    continue;
                }
                while ($pendingBlanks > 0) {
                    yield $this->row(++$line, [''], $headers, $originalHeaders);
                    $pendingBlanks--;
                }
                yield $this->row(++$line, $raw, $headers, $originalHeaders);
            }
            if ($headers === null) {
                throw new CsvException('CSV file is empty.');
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param list<string> $raw
     * @param list<string> $headers
     * @param list<string> $originalHeaders
     */
    private function row(int $line, array $raw, array $headers, array $originalHeaders): CsvRow
    {
        $fields = [];
        foreach ($headers as $index => $name) {
            $fields[$name] = $raw[$index] ?? '';
        }
        return new CsvRow(
            $line,
            $fields,
            $raw,
            $originalHeaders,
            count($raw) === count($headers) ? null : 'Column count does not match the header.',
        );
    }

    /**
     * Strict RFC-4180 state machine; PHP fgetcsv accepts unterminated quotes.
     * A byte/column limit bounds memory even for maliciously large records.
     * @param resource $handle
     * @return Generator<int, list<string>>
     */
    private function records($handle): Generator
    {
        $fields = [];
        $field = '';
        $state = 'start';
        $bytes = 0;
        $skipLf = false;
        while (($chunk = fgets($handle, 8193)) !== false) {
            $length = strlen($chunk);
            for ($i = 0; $i < $length; $i++) {
                $char = $chunk[$i];
                if ($skipLf) {
                    $skipLf = false;
                    if ($char === "\n") {
                        continue;
                    }
                }
                if (++$bytes > self::MAX_RECORD_BYTES) {
                    throw new CsvException('CSV record exceeds the 1 MiB limit.');
                }
                if ($state === 'quoted') {
                    if ($char === '"') {
                        $state = 'after_quote';
                    } else {
                        $field .= $char;
                    }
                    continue;
                }
                if ($state === 'after_quote' && $char === '"') {
                    $field .= '"';
                    $state = 'quoted';
                    continue;
                }
                if ($char === ',' || $char === "\n" || $char === "\r") {
                    $fields[] = $field;
                    if (count($fields) > self::MAX_COLUMNS) {
                        throw new CsvException('CSV record exceeds the 256 column limit.');
                    }
                    $field = '';
                    $state = 'start';
                    if ($char !== ',') {
                        $this->checkEncoding($fields);
                        yield $fields;
                        $fields = [];
                        $bytes = 0;
                        $skipLf = $char === "\r";
                    }
                    continue;
                }
                if ($state === 'after_quote' || ($char === '"' && $state !== 'start')) {
                    throw new CsvException('Malformed CSV quoting.');
                }
                if ($char === '"') {
                    $state = 'quoted';
                } else {
                    $field .= $char;
                    $state = 'unquoted';
                }
            }
        }
        if (!feof($handle)) {
            throw new CsvException('Unable to read CSV file.');
        }
        if ($state === 'quoted') {
            throw new CsvException('Unterminated quoted CSV field.');
        }
        if ($bytes > 0) {
            $fields[] = $field;
            if (count($fields) > self::MAX_COLUMNS) {
                throw new CsvException('CSV record exceeds the 256 column limit.');
            }
            $this->checkEncoding($fields);
            yield $fields;
        }
    }

    /** @param list<string> $fields */
    private function checkEncoding(array $fields): void
    {
        foreach ($fields as $value) {
            if (!mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
                throw new CsvException('CSV must be UTF-8 without NUL bytes.');
            }
        }
    }
}
