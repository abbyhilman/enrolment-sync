<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Core\Apply\StalePreviewException;
use EnrolmentSync\Core\Csv\CsvException;
use EnrolmentSync\Core\Export\RejectsCsvWriter;
use EnrolmentSync\Core\ImportService;
use EnrolmentSync\Core\Index\TempImportStore;
use EnrolmentSync\Core\Model\ActionType;
use EnrolmentSync\Core\Model\ReasonCode;
use JsonException;
use PDOException;
use Throwable;

final readonly class Application
{
    public function __construct(private ImportService $service, private PreviewWorkspace $workspace)
    {
    }

    public function run(): void
    {
        try {
            $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
            $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
            if ($method === 'GET' && $path === '/api/health') {
                $this->json(['status' => 'ok', 'db' => 'connected']);
                return;
            }
            if ($method === 'GET' && $path === '/api/sample.csv') {
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="enrolments_sample.csv"');
                readfile(dirname(__DIR__, 2) . '/sample/enrolments_sample.csv');
                return;
            }
            $this->workspace->cleanExpired();
            if ($method === 'POST' && $path === '/api/imports/preview') {
                $this->upload();
                return;
            }
            $routePattern = '#^/api/imports/([a-f0-9-]+)/(rows|apply|rejects\.csv)$#D';
            if (!is_string($path) || preg_match($routePattern, $path, $match) !== 1) {
                throw new HttpException(404, 'NOT_FOUND', 'Endpoint not found.');
            }
            $store = $this->workspace->open($match[1]);
            $lock = fopen($store->directory() . '/.lock', 'c');
            if ($lock === false) {
                throw new HttpException(503, 'STORAGE_UNAVAILABLE', 'Preview storage is unavailable.');
            }
            try {
                if (!flock($lock, LOCK_EX | LOCK_NB)) {
                    throw new HttpException(409, 'PREVIEW_BUSY', 'This preview is busy. Please try again.');
                }
                if ((int) $store->metadata('expires_at') <= time()) {
                    throw new HttpException(404, 'PREVIEW_EXPIRED', 'Preview expired. Upload the file again.');
                }
                if ($method === 'GET' && $match[2] === 'rows') {
                    $this->json($this->page($store, $match[1]));
                } elseif ($method === 'POST' && $match[2] === 'apply') {
                    $body = file_get_contents('php://input', false, null, 0, 4097);
                    if ($body === false || strlen($body) > 4096) {
                        throw new HttpException(400, 'INVALID_REQUEST', 'Apply request is too large.');
                    }
                    $input = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
                    $token = is_array($input) ? ($input['preview_token'] ?? null) : null;
                    if (!is_string($token) || !hash_equals($store->metadata('token_hash'), hash('sha256', $token))) {
                        throw new HttpException(
                            403,
                            'INVALID_PREVIEW_TOKEN',
                            'A valid token for this preview is required.',
                        );
                    }
                    $this->json([
                        'preview_id' => $match[1], 'status' => 'applied', ...$this->service->apply($store, $match[1]),
                    ]);
                } elseif ($method === 'GET' && $match[2] === 'rejects.csv') {
                    header('Content-Type: text/csv; charset=utf-8');
                    header('Content-Disposition: attachment; filename="rejects.csv"');
                    header('Cache-Control: no-store');
                    $output = fopen('php://output', 'wb');
                    if ($output !== false) {
                        (new RejectsCsvWriter())->write($store, $output);
                        fclose($output);
                    }
                } else {
                    throw new HttpException(405, 'METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.');
                }
            } finally {
                fclose($lock);
                $store->close();
            }
        } catch (HttpException $error) {
            $this->error($error->status, $error->errorCode, $error->getMessage());
        } catch (StalePreviewException $error) {
            $this->error(409, 'STALE_PREVIEW', $error->getMessage());
        } catch (CsvException $error) {
            $this->error(422, 'INVALID_CSV', $error->getMessage());
        } catch (JsonException) {
            $this->error(400, 'INVALID_JSON', 'Request body must contain valid JSON.');
        } catch (PDOException $error) {
            $this->error(
                $error->getCode() === '55P03' ? 409 : 503,
                'DATABASE_UNAVAILABLE',
                'Database is unavailable or busy. Please try again.',
            );
        } catch (Throwable) {
            $this->error(500, 'IMPORT_FAILED', 'Import could not be completed. Please try again.');
        }
    }

    private function upload(): void
    {
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 101 * 1024 * 1024) {
            throw new HttpException(413, 'FILE_TOO_LARGE', 'Choose a CSV file smaller than 100 MB.');
        }
        $file = $_FILES['file'] ?? null;
        if (!is_array($file) || !is_string($file['tmp_name'] ?? null) || !is_string($file['name'] ?? null)) {
            throw new HttpException(400, 'FILE_REQUIRED', 'Choose a CSV file to preview.');
        }
        $tooLarge = in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
        if ($tooLarge || $file['size'] > 100 * 1024 * 1024) {
            throw new HttpException(413, 'FILE_TOO_LARGE', 'Choose a CSV file smaller than 100 MB.');
        }
        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            throw new HttpException(400, 'UPLOAD_FAILED', 'File upload failed. Choose the file again.');
        }
        $store = $this->service->preview($file['tmp_name'], $this->workspace->root);
        try {
            $hex = substr(basename($store->directory()), 10);
            $id = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
                . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
            $token = bin2hex(random_bytes(32));
            $name = basename(str_replace('\\', '/', $file['name']));
            $name = preg_replace('/[\x00-\x1F\x7F]/', '', $name) ?? 'import.csv';
            $name = mb_check_encoding($name, 'UTF-8') ? mb_strcut($name, 0, 240, 'UTF-8') : 'import.csv';
            $store->setMetadata('file_name', $name);
            $store->setMetadata('token_hash', hash('sha256', $token));
            $store->setMetadata('expires_at', (string) (time() + max(60, $this->workspace->ttl)));
            $payload = $this->page($store, $id);
            $store->retain();
            $this->json([...$payload, 'preview_token' => $token], 201);
        } finally {
            $store->close();
        }
    }

    /** @return array<string, mixed> */
    private function page(TempImportStore $store, string $id): array
    {
        $action = $this->parameter('action');
        $reason = $this->parameter('reason');
        $search = $this->parameter('q');
        if (
            ($action !== '' && !in_array($action, array_column(ActionType::cases(), 'value'), true))
            || ($reason !== '' && !in_array($reason, array_column(ReasonCode::cases(), 'value'), true))
            || !mb_check_encoding($search, 'UTF-8') || mb_strlen($search, 'UTF-8') > 200
        ) {
            throw new HttpException(400, 'INVALID_FILTER', 'Choose valid filters; limit search to 200 characters.');
        }
        $page = filter_var($this->parameter('page', '1'), FILTER_VALIDATE_INT);
        $perPage = filter_var($this->parameter('per_page', '25'), FILTER_VALIDATE_INT);
        if ($page === false || $page < 1 || $perPage === false || $perPage < 1 || $perPage > 200) {
            throw new HttpException(400, 'INVALID_PAGINATION', 'Use a positive page and page size between 1 and 200.');
        }
        $conditions = ['1=1'];
        $params = [];
        foreach (['action' => $action, 'reason' => $reason] as $field => $value) {
            if ($value !== '') {
                $conditions[] = "$field = ?";
                $params[] = $value;
            }
        }
        if ($search !== '') {
            $conditions[] = "(email || ' ' || course_code || ' ' || values_json) LIKE ? ESCAPE '\\'";
            $params[] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
        }
        $where = implode(' AND ', $conditions);
        $count = $store->database()->prepare('SELECT COUNT(*) FROM rows WHERE ' . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $offset = ($page - 1) * $perPage;
        $query = $store->database()->prepare(
            "SELECT * FROM rows WHERE $where ORDER BY line LIMIT $perPage OFFSET $offset",
        );
        $query->execute($params);
        $rows = [];
        while (($row = $query->fetch()) !== false) {
            /** @var array{line: int, action: string, reason: string, detail: string,
             *     values_json: string, changes_json: string} $row */
            /** @var array<string, string> $values */
            $values = json_decode($row['values_json'], true, 512, JSON_THROW_ON_ERROR);
            $rows[] = [
                'line' => $row['line'], 'action' => $row['action'],
                'reason' => $row['reason'], 'detail' => $row['detail'],
                ...$values, 'changes' => (object) json_decode($row['changes_json'], true, 512, JSON_THROW_ON_ERROR),
            ];
        }
        $applied = $this->service->applied($id) !== null;
        return [
            'preview_id' => $id, 'file_name' => $store->metadata('file_name'),
            'file_sha256' => $store->metadata('file_sha256'),
            'db_revision' => (int) $store->metadata('db_revision'),
            'expires_at' => (int) $store->metadata('expires_at'),
            'summary' => $store->summary(), 'rows' => $rows, 'applied' => $applied,
            'stale' => !$applied && $this->service->revision() !== (int) $store->metadata('db_revision'),
            'pagination' => ['page' => $page, 'per_page' => $perPage, 'total_items' => $total, 'total_pages' => $pages],
        ];
    }

    private function parameter(string $name, string $default = ''): string
    {
        $value = $_GET[$name] ?? $default;
        if (!is_string($value)) {
            throw new HttpException(400, 'INVALID_PARAMETER', 'Query parameters must be single text values.');
        }
        return $value;
    }

    /** @param array<string, mixed> $data */
    private function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private function error(int $status, string $code, string $message): void
    {
        $this->json(['error' => ['code' => $code, 'message' => $message, 'details' => new \stdClass()]], $status);
    }
}
