<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

final class TestDatabaseIsolationTest extends TestCase
{
    public function testIsolatedTestDatabaseDoesNotMutatePrimaryDatabase(): void
    {
        $testDb = TestDatabase::fromEnvironment();
        $testDb->resetPublicSchema();

        $testPdo = $testDb->connect();
        $testPdo->exec('CREATE TABLE t02_isolation_probe (id INT PRIMARY KEY)');
        $testPdo->exec('INSERT INTO t02_isolation_probe (id) VALUES (1)');

        $countStatement = $testPdo->query('SELECT COUNT(*) FROM t02_isolation_probe');
        self::assertNotFalse($countStatement);
        $probeCount = (int) $countStatement->fetchColumn();
        self::assertSame(1, $probeCount);

        $primaryPdo = $testDb->connectPrimaryReadOnly();
        $primaryStatement = $primaryPdo->query("SELECT to_regclass('public.t02_isolation_probe')");
        self::assertNotFalse($primaryStatement);
        $primaryProbe = $primaryStatement->fetchColumn();
        self::assertNull($primaryProbe);

        $testDb->resetPublicSchema();
        $resetStatement = $testPdo->query("SELECT to_regclass('public.t02_isolation_probe')");
        self::assertNotFalse($resetStatement);
        $afterReset = $resetStatement->fetchColumn();
        self::assertNull($afterReset);
    }
}
