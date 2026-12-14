<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Core\Index\TempImportStore;
use RuntimeException;

final readonly class PreviewWorkspace
{
    public function __construct(public string $root, public int $ttl = 7200)
    {
        if (!is_dir($root) && !mkdir($root, 0700, true) && !is_dir($root)) {
            throw new RuntimeException('Unable to initialise preview storage.');
        }
    }

    public function open(string $id): TempImportStore
    {
        if (preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $id) !== 1) {
            throw new HttpException(404, 'PREVIEW_NOT_FOUND', 'Preview is unavailable. Upload the file again.');
        }
        $path = $this->root . '/enrolment-' . str_replace('-', '', $id);
        if (!is_dir($path) || is_link($path) || !is_file($path . '/import.sqlite')) {
            throw new HttpException(404, 'PREVIEW_NOT_FOUND', 'Preview is unavailable. Upload the file again.');
        }
        return new TempImportStore(existingDirectory: $path);
    }

    public function cleanExpired(): void
    {
        $entries = glob($this->root . '/enrolment-*', GLOB_ONLYDIR) ?: [];
        $cleaned = 0;
        foreach ($entries as $path) {
            if (is_link($path) || preg_match('/enrolment-[a-f0-9]{32}$/D', $path) !== 1) {
                continue;
            }
            $source = $path . '/source.csv';
            if (!is_file($source) || filemtime($source) > time() - max(60, $this->ttl)) {
                continue;
            }
            $lock = fopen($path . '/.lock', 'c');
            if ($lock === false) {
                continue;
            }
            try {
                if (flock($lock, LOCK_EX | LOCK_NB)) {
                    (new TempImportStore(existingDirectory: $path))->discard();
                    $cleaned++;
                }
            } finally {
                fclose($lock);
            }
            if ($cleaned >= 20) {
                break;
            }
        }
    }
}
