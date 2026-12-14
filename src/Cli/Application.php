<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Config\ConfigurationException;
use EnrolmentSync\Config\DatabaseConfig;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\SchemaManager;
use Throwable;

final class Application
{
    /** @param list<string> $arguments */
    public function run(array $arguments): int
    {
        if (($arguments[0] ?? '') === 'import') {
            return (new ImportCommand())->run(array_slice($arguments, 1));
        }
        if ($arguments !== ['create-schema']) {
            fwrite(
                STDERR,
                "Usage: php bin/sync create-schema\n"
                . "       php bin/sync import --file <csv> [--dry-run] [--format=json|text]\n",
            );
            return 2;
        }

        try {
            $config = DatabaseConfig::fromEnvironment();
            (new SchemaManager(ConnectionFactory::connect($config)))->createSchema();
            fwrite(STDOUT, "Schema is ready.\n");
            return 0;
        } catch (ConfigurationException $error) {
            fwrite(STDERR, $error->getMessage() . "\n");
            return 1;
        } catch (Throwable) {
            fwrite(STDERR, "Unable to create schema. Check database availability and configuration.\n");
            return 1;
        }
    }
}
