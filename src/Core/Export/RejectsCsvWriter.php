<?php

declare(strict_types=1);

namespace EnrolmentSync\Core\Export;

use EnrolmentSync\Core\Csv\CsvStreamReader;
use EnrolmentSync\Core\Index\TempImportStore;

final class RejectsCsvWriter
{
    /** @param resource $output */
    public function write(TempImportStore $store, $output): void
    {
        $headerWritten = false;
        foreach ($store->rows() as $row) {
            if (!in_array($row['action'], ['skip', 'conflict'], true)) {
                continue;
            }
            /** @var list<string> $headers */
            $headers = json_decode($row['headers_json'], true, 512, JSON_THROW_ON_ERROR);
            /** @var list<string> $raw */
            $raw = json_decode($row['raw_json'], true, 512, JSON_THROW_ON_ERROR);
            if (!$headerWritten) {
                $this->record($output, ['line', 'action', 'reason', 'detail', ...$headers]);
                $headerWritten = true;
            }
            $this->record($output, [(string) $row['line'], $row['action'], $row['reason'], $row['detail'], ...$raw]);
        }
        if (!$headerWritten) {
            $this->record($output, ['line', 'action', 'reason', 'detail', ...CsvStreamReader::REQUIRED_COLUMNS]);
        }
    }

    /** @param resource $output
     * @param list<string> $values
     */
    private function record($output, array $values): void
    {
        $escaped = array_map(static function (string $value): string {
            return preg_match('/^(?:[\t\r]|\s*[=+\-@])/u', $value) === 1 ? "'" . $value : $value;
        }, $values);
        fputcsv($output, $escaped, ',', '"', '', "\r\n");
    }
}
