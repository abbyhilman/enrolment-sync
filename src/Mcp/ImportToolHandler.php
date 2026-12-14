<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use EnrolmentSync\Core\ImportService;
use EnrolmentSync\Http\HttpException;
use EnrolmentSync\Http\PreviewWorkspace;

final readonly class ImportToolHandler
{
    public function __construct(private ImportService $service, private PreviewWorkspace $workspace)
    {
    }

    /** @return array<string, mixed> */
    public function preview(string $file): array
    {
        $path = $this->path($file);
        $this->workspace->cleanExpired();
        $store = $this->service->preview($path, $this->workspace->root);
        try {
            $hex = substr(basename($store->directory()), 10);
            $id = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
                . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
            $token = $id . '.' . bin2hex(random_bytes(32));
            $expires = time() + max(60, $this->workspace->ttl);
            $store->setMetadata('mcp_file_path', $path);
            $store->setMetadata('token_hash', hash('sha256', $token));
            $store->setMetadata('expires_at', (string) $expires);
            $rows = [];
            foreach ($store->rows() as $row) {
                $rows[] = [
                    'line' => $row['line'], 'action' => $row['action'], 'reason' => $row['reason'],
                    'detail' => $row['detail'],
                    'values' => json_decode($row['values_json'], true, 512, JSON_THROW_ON_ERROR),
                    'changes' => json_decode($row['changes_json'], false, 512, JSON_THROW_ON_ERROR),
                ];
                if (count($rows) === 25) {
                    break;
                }
            }
            $result = [
                'preview_id' => $id, 'preview_token' => $token, 'expires_at' => $expires,
                'file_sha256' => $store->metadata('file_sha256'),
                'db_revision' => (int) $store->metadata('db_revision'),
                'summary' => $store->summary(), 'rows' => $rows,
            ];
            $store->retain();
            return $result;
        } finally {
            $store->close();
        }
    }

    /** @return array<string, mixed> */
    public function apply(string $file, string $token): array
    {
        $pattern = '/^([a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})\.[a-f0-9]{64}$/D';
        if (preg_match($pattern, $token, $match) !== 1) {
            throw new HttpException(403, 'INVALID_PREVIEW_TOKEN', 'A preview-issued token is required.');
        }
        $store = $this->workspace->open($match[1]);
        $lock = fopen($store->directory() . '/.lock', 'c');
        try {
            if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
                throw new HttpException(409, 'PREVIEW_BUSY', 'Preview is busy. Retry after the current operation.');
            }
            if (!hash_equals($store->metadata('token_hash'), hash('sha256', $token))) {
                throw new HttpException(403, 'INVALID_PREVIEW_TOKEN', 'A valid token for this preview is required.');
            }
            if ((int) $store->metadata('expires_at') <= time()) {
                throw new HttpException(404, 'PREVIEW_EXPIRED', 'Preview expired. Preview the file again.');
            }
            $path = $this->path($file);
            if (
                $path !== $store->metadata('mcp_file_path')
                || !hash_equals($store->metadata('file_sha256'), (string) hash_file('sha256', $path))
            ) {
                throw new HttpException(
                    409,
                    'FILE_CHANGED',
                    'Token does not match the supplied file. Preview it again.',
                );
            }
            return ['preview_id' => $match[1], 'status' => 'applied', ...$this->service->apply($store, $match[1])];
        } finally {
            if (is_resource($lock)) {
                fclose($lock);
            }
            $store->close();
        }
    }

    private function path(string $file): string
    {
        $path = realpath($file);
        if ($path === false || !is_file($path) || !is_readable($path)) {
            throw new HttpException(400, 'FILE_UNAVAILABLE', 'Choose a readable local CSV file.');
        }
        return $path;
    }
}
