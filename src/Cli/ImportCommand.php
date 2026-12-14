<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Config\DatabaseConfig;
use EnrolmentSync\Core\Csv\CsvException;
use EnrolmentSync\Core\ImportService;
use EnrolmentSync\Database\ConnectionFactory;
use InvalidArgumentException;
use Throwable;

final class ImportCommand
{
    /** @param list<string> $arguments */
    public function run(array $arguments): int
    {
        try {
            $file = null;
            $dryRun = false;
            $format = 'text';
            $seen = [];
            for ($i = 0; $i < count($arguments); $i++) {
                $argument = $arguments[$i];
                $option = explode('=', $argument, 2)[0];
                if (isset($seen[$option])) {
                    throw new InvalidArgumentException('Options must not be repeated.');
                }
                $seen[$option] = true;
                if ($argument === '--dry-run') {
                    $dryRun = true;
                } elseif ($argument === '--file') {
                    $file = $arguments[++$i] ?? null;
                    if ($file === null || str_starts_with($file, '--')) {
                        throw new InvalidArgumentException('--file requires a path.');
                    }
                } elseif (str_starts_with($argument, '--format=')) {
                    $format = substr($argument, 9);
                } else {
                    throw new InvalidArgumentException('Unknown import argument.');
                }
            }
            if ($file === null || !in_array($format, ['json', 'text'], true)) {
                throw new InvalidArgumentException(
                    'Usage: php bin/sync import --file <csv> [--dry-run] [--format=json|text]',
                );
            }
            if (!is_file($file) || !is_readable($file)) {
                throw new CsvException('CSV file is missing or unreadable.');
            }
            $service = new ImportService(ConnectionFactory::connect(DatabaseConfig::fromEnvironment()));
            $store = $dryRun ? $service->preview($file) : $service->import($file);
            try {
                if ($format === 'json') {
                    fwrite(STDOUT, '{"rows":[');
                    $separator = '';
                    foreach ($store->rows() as $row) {
                        fwrite(STDOUT, $separator . json_encode([
                            'line' => $row['line'], 'action' => $row['action'], 'reason' => $row['reason'],
                        ], JSON_THROW_ON_ERROR));
                        $separator = ',';
                    }
                    fwrite(STDOUT, "]}\n");
                } else {
                    fwrite(STDOUT, ($dryRun ? 'Preview' : 'Import complete') . ': '
                        . json_encode($store->summary(), JSON_THROW_ON_ERROR) . "\n");
                    foreach ($store->rows() as $row) {
                        fwrite(STDOUT, sprintf(
                            "%d\t%s\t%s\t%s\n",
                            $row['line'],
                            $row['action'],
                            $row['reason'],
                            $row['detail'],
                        ));
                    }
                }
            } finally {
                $store->close();
            }
            return 0;
        } catch (InvalidArgumentException | CsvException $error) {
            fwrite(STDERR, $error->getMessage() . "\n");
            return 2;
        } catch (Throwable) {
            fwrite(STDERR, "Import failed. Check database, schema, temporary storage, or concurrent activity.\n");
            return 1;
        }
    }
}
