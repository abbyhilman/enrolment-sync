<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Core\Classification\IntraFileClassifier;
use EnrolmentSync\Core\Export\RejectsCsvWriter;
use EnrolmentSync\Http\PreviewWorkspace;
use EnrolmentSync\Tests\Support\CsvFixture;
use PHPUnit\Framework\TestCase;

final class RejectsAndWorkspaceTest extends TestCase
{
    public function testRejectsNeutraliseFormulasAndPreserveMultilineData(): void
    {
        $path = CsvFixture::write([
            CsvFixture::valid(['email' => '=danger', 'last_name' => "Multi\nLine"]),
            CsvFixture::valid(['email' => '+danger']),
            CsvFixture::valid(['email' => '@danger']),
        ]);
        $store = (new IntraFileClassifier())->classify($path);
        $stream = fopen('php://temp', 'w+b');
        self::assertNotFalse($stream);
        try {
            (new RejectsCsvWriter())->write($store, $stream);
            rewind($stream);
            $header = fgetcsv($stream, null, ',', '"', '');
            self::assertIsArray($header);
            self::assertSame('email', $header[4]);
            $first = fgetcsv($stream, null, ',', '"', '');
            self::assertIsArray($first);
            self::assertSame("'=danger", $first[4]);
            self::assertSame("Multi\nLine", $first[6]);
            $second = fgetcsv($stream, null, ',', '"', '');
            self::assertIsArray($second);
            self::assertSame("'+danger", $second[4]);
            $third = fgetcsv($stream, null, ',', '"', '');
            self::assertIsArray($third);
            self::assertSame("'@danger", $third[4]);
        } finally {
            fclose($stream);
            $store->close();
            unlink($path);
        }
    }

    public function testExpiredWorkspaceCleanupSkipsLockedPreviewThenRemovesIt(): void
    {
        $root = sys_get_temp_dir() . '/sync-ttl-' . bin2hex(random_bytes(8));
        mkdir($root, 0700);
        $path = CsvFixture::write([CsvFixture::valid()]);
        $store = (new IntraFileClassifier())->classify($path, $root);
        $directory = $store->directory();
        touch($directory . '/source.csv', time() - 120);
        $lock = fopen($directory . '/.lock', 'c');
        self::assertNotFalse($lock);
        $store->retain();
        $store->close();
        try {
            flock($lock, LOCK_EX);
            (new PreviewWorkspace($root, 60))->cleanExpired();
            self::assertDirectoryExists($directory);
            flock($lock, LOCK_UN);
            (new PreviewWorkspace($root, 60))->cleanExpired();
            self::assertDirectoryDoesNotExist($directory);
        } finally {
            fclose($lock);
            unlink($path);
            rmdir($root);
        }
    }
}
