<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use EnrolmentSync\Core\Apply\StalePreviewException;
use EnrolmentSync\Core\Csv\CsvException;
use EnrolmentSync\Http\HttpException;
use JsonException;
use stdClass;
use Throwable;

final class StdioMcpServer
{
    private bool $initialized = false;
    private bool $ready = false;

    public function __construct(private readonly ImportToolHandler $tools)
    {
    }

    /** @param resource $input
     * @param resource $output
     */
    public function run($input, $output): void
    {
        while (($line = fgets($input, 65538)) !== false) {
            if (strlen($line) > 65536) {
                while (!str_ends_with($line, "\n") && ($line = fgets($input, 65538)) !== false) {
                    // Drain this oversized frame without retaining its contents.
                }
                $response = $this->error(null, -32600, 'Message exceeds 64 KiB.');
            } elseif (trim($line) === '') {
                continue;
            } else {
                $response = $this->handle($line);
            }
            if ($response !== null) {
                fwrite($output, json_encode($response, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n");
                fflush($output);
            }
        }
    }

    /** @return array<string, mixed>|null */
    private function handle(string $line): ?array
    {
        try {
            $request = json_decode($line, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->error(null, -32700, 'Invalid JSON.');
        }
        if (
            !$request instanceof stdClass || ($request->jsonrpc ?? null) !== '2.0'
            || !is_string($request->method ?? null)
            || (isset($request->params) && !$request->params instanceof stdClass)
        ) {
            return $this->error(null, -32600, 'Invalid JSON-RPC request.');
        }
        if (!property_exists($request, 'id')) {
            if ($request->method === 'notifications/initialized' && $this->initialized) {
                $this->ready = true;
            }
            return null;
        }
        $id = $request->id;
        if (!is_string($id) && !is_int($id)) {
            return $this->error(null, -32600, 'Request ID must be a string or integer.');
        }
        $params = $request->params ?? new stdClass();
        if ($request->method === 'initialize') {
            if ($this->initialized) {
                return $this->error($id, -32600, 'Server is already initialized.');
            }
            if (
                !is_string($params->protocolVersion ?? null) || !($params->capabilities ?? null) instanceof stdClass
                || !($params->clientInfo ?? null) instanceof stdClass
            ) {
                return $this->error(
                    $id,
                    -32602,
                    'Initialization requires protocolVersion, capabilities and clientInfo.',
                );
            }
            $this->initialized = true;
            return $this->result($id, [
                'protocolVersion' => '2025-06-18', 'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => 'enrolment-sync', 'version' => '0.1.0'],
                'instructions' => 'Preview the local file and inspect the result before calling apply_import.',
            ]);
        }
        if ($request->method === 'ping') {
            return $this->result($id, new stdClass());
        }
        if (!$this->ready) {
            return $this->error($id, -32002, 'Initialize the server before calling tools.');
        }
        if ($request->method === 'tools/list') {
            return $this->result($id, ['tools' => $this->definitions()]);
        }
        if ($request->method !== 'tools/call') {
            return $this->error($id, -32601, 'Method not found.');
        }
        $name = $params->name ?? null;
        $arguments = $params->arguments ?? null;
        if (!in_array($name, ['preview_import', 'apply_import'], true) || !$arguments instanceof stdClass) {
            return $this->error($id, -32602, 'Choose a listed tool and provide an arguments object.');
        }
        $allowed = $name === 'preview_import' ? ['file_path'] : ['file_path', 'preview_token'];
        $keys = array_keys(get_object_vars($arguments));
        if (array_diff($keys, $allowed) !== [] || array_diff($allowed, $keys) !== []) {
            return $this->error($id, -32602, 'Tool arguments do not match the input schema.');
        }
        foreach ($allowed as $key) {
            if (!is_string($arguments->$key) || $arguments->$key === '' || str_contains($arguments->$key, "\0")) {
                return $this->error($id, -32602, 'Arguments must be non-empty text without NUL bytes.');
            }
        }
        try {
            $data = $name === 'preview_import'
                ? $this->tools->preview($arguments->file_path)
                : $this->tools->apply($arguments->file_path, $arguments->preview_token);
            $failed = false;
        } catch (HttpException $error) {
            $data = ['error' => ['code' => $error->errorCode, 'message' => $error->getMessage()]];
            $failed = true;
        } catch (StalePreviewException) {
            $data = ['error' => ['code' => 'STALE_PREVIEW', 'message' => 'State changed. Preview again.']];
            $failed = true;
        } catch (CsvException $error) {
            $data = ['error' => ['code' => 'INVALID_CSV', 'message' => $error->getMessage()]];
            $failed = true;
        } catch (Throwable) {
            $data = ['error' => ['code' => 'IMPORT_FAILED', 'message' => 'Check database and storage.']];
            $failed = true;
        }
        return $this->result($id, [
            'content' => [['type' => 'text', 'text' => json_encode($data, JSON_THROW_ON_ERROR)]],
            'structuredContent' => $data, 'isError' => $failed,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function definitions(): array
    {
        $result = [];
        foreach (['preview_import', 'apply_import'] as $name) {
            $preview = $name === 'preview_import';
            $properties = ['file_path' => ['type' => 'string', 'minLength' => 1]];
            if (!$preview) {
                $properties['preview_token'] = ['type' => 'string', 'minLength' => 1];
            }
            $result[] = [
                'name' => $name,
                'description' => $preview ? 'Read-only preview of a local CSV; inspect changes before applying.'
                    : 'Apply the exact previewed local file using its unexpired token; writes to PostgreSQL.',
                'inputSchema' => ['type' => 'object', 'properties' => $properties,
                    'required' => array_keys($properties), 'additionalProperties' => false],
                'annotations' => ['readOnlyHint' => $preview, 'destructiveHint' => !$preview,
                    'idempotentHint' => true, 'openWorldHint' => false],
            ];
        }
        return $result;
    }

    /** @param array<string, mixed>|stdClass $data
     * @return array<string, mixed>
     */
    private function result(int|string $id, array|stdClass $data): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $data];
    }

    /** @return array<string, mixed> */
    private function error(int|string|null $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
