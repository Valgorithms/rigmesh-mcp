<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Mcp;

use InvalidArgumentException;
use JsonException;
use Throwable;

/**
 * Minimal, fail-closed, line-delimited JSON-RPC 2.0 MCP server over stdio.
 *
 * Unknown methods, unknown tools, and unexpected arguments are rejected with standard
 * JSON-RPC errors (-32601 / -32602). Tool results and errors are scrubbed via McpSanitizer.
 */
final class McpServer
{
    public const string DEFAULT_PROTOCOL_VERSION = '2024-11-05';

    /** @var list<string> */
    public const array SUPPORTED_PROTOCOL_VERSIONS = [
        '2024-11-05',
        '2025-03-26',
        '2025-06-18',
    ];

    /** @var array<string, McpToolDefinition> */
    private array $tools = [];

    /** @var array<string, callable(array<string, mixed>): array<string, mixed>> */
    private array $handlers = [];

    /**
     * @param list<McpToolDefinition>|array<string, McpToolDefinition> $toolDefinitions
     * @param array<string, callable(array<string, mixed>): array<string, mixed>> $handlers
     */
    public function __construct(
        array $toolDefinitions,
        array $handlers = [],
        private readonly string $serverName = 'rigmesh-mcp',
        private readonly string $serverVersion = '0.1.0',
    ) {
        foreach ($toolDefinitions as $def) {
            $this->tools[$def->name] = $def;
        }
        foreach ($handlers as $tool => $handler) {
            if (!isset($this->tools[$tool])) {
                throw new InvalidArgumentException("Cannot register non-allowlisted MCP tool: '{$tool}'.");
            }
            $this->handlers[$tool] = $handler;
        }
    }

    /**
     * @return list<string>
     */
    public function toolNames(): array
    {
        return array_keys($this->tools);
    }

    /**
     * Process a single line-delimited JSON-RPC 2.0 request.
     * Returns a single-line JSON response string, or null for empty lines and notifications.
     */
    public function handleLine(string $line): ?string
    {
        $trimmed = trim($line);
        if ($trimmed === '') {
            return null;
        }

        try {
            $decoded = json_decode($trimmed, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->encodeError(null, -32700, 'Parse error');
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            return $this->encodeError(null, -32600, 'Invalid Request');
        }

        $hasId = array_key_exists('id', $decoded);
        $id = $hasId ? $decoded['id'] : null;
        if ($hasId && !is_int($id) && !is_string($id) && $id !== null) {
            return $this->encodeError(null, -32600, 'Invalid Request: id must be string, integer, or null.');
        }

        if (($decoded['jsonrpc'] ?? null) !== '2.0' || !is_string($decoded['method'] ?? null) || $decoded['method'] === '') {
            return $this->encodeError($id, -32600, 'Invalid Request');
        }

        $method = $decoded['method'];
        $params = $decoded['params'] ?? [];
        if (!is_array($params)) {
            return $this->encodeError($id, -32602, 'Invalid params: expected object.');
        }

        if ($method === 'notifications/initialized') {
            return null;
        }
        if (str_starts_with($method, 'notifications/') && !$hasId) {
            return null;
        }
        if (!$hasId) {
            return null;
        }

        return match ($method) {
            'initialize' => $this->handleInitialize($id, $params),
            'ping' => $this->encodeResult($id, (object) []),
            'tools/list' => $this->handleToolsList($id),
            'tools/call' => $this->handleToolsCall($id, $params),
            default => $this->encodeError($id, -32601, "Method not found: {$method}"),
        };
    }

    /**
     * Serve line-delimited JSON-RPC 2.0 over the provided streams until EOF.
     *
     * @param resource $in
     * @param resource $out
     */
    public function runStdio($in = STDIN, $out = STDOUT): int
    {
        while (($line = fgets($in)) !== false) {
            $response = $this->handleLine(rtrim($line, "\r\n"));
            if ($response !== null) {
                fwrite($out, $response . "\n");
                fflush($out);
            }
        }

        return 0;
    }

    /**
     * @param array<array-key, mixed> $params
     */
    private function handleInitialize(int|string|null $id, array $params): string
    {
        $requested = is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : self::DEFAULT_PROTOCOL_VERSION;
        $version = in_array($requested, self::SUPPORTED_PROTOCOL_VERSIONS, true)
            ? $requested
            : self::DEFAULT_PROTOCOL_VERSION;

        return $this->encodeResult($id, [
            'protocolVersion' => $version,
            'capabilities' => [
                'tools' => ['listChanged' => false],
            ],
            'serverInfo' => [
                'name' => $this->serverName,
                'version' => $this->serverVersion,
            ],
        ]);
    }

    private function handleToolsList(int|string|null $id): string
    {
        $tools = [];
        foreach ($this->tools as $def) {
            $tools[] = $def->toListEntry();
        }

        return $this->encodeResult($id, ['tools' => $tools]);
    }

    /**
     * @param array<array-key, mixed> $params
     */
    private function handleToolsCall(int|string|null $id, array $params): string
    {
        $name = $params['name'] ?? null;
        if (!is_string($name) || !isset($this->tools[$name])) {
            return $this->encodeError($id, -32602, 'Unknown tool.');
        }

        $allowedParamKeys = ['name', 'arguments', '_meta'];
        foreach (array_keys($params) as $k) {
            if (!is_string($k) || !in_array($k, $allowedParamKeys, true)) {
                return $this->encodeError($id, -32602, "Unexpected parameter: '{$k}'.");
            }
        }

        $rawArgs = $params['arguments'] ?? [];
        if (!is_array($rawArgs) || ($rawArgs !== [] && array_is_list($rawArgs))) {
            return $this->encodeError($id, -32602, 'Tool arguments must be an object.');
        }

        $def = $this->tools[$name];
        foreach (array_keys($rawArgs) as $argKey) {
            if (!is_string($argKey) || !in_array($argKey, $def->allowedArgs, true)) {
                return $this->encodeError($id, -32602, "Unexpected argument '{$argKey}' for tool '{$name}'.");
            }
        }
        foreach ($def->requiredArgs as $reqKey) {
            if (!array_key_exists($reqKey, $rawArgs)) {
                return $this->encodeError($id, -32602, "Missing required argument '{$reqKey}' for tool '{$name}'.");
            }
        }

        if ($def->validator !== null) {
            $validationError = ($def->validator)($rawArgs);
            if ($validationError !== null) {
                return $this->encodeError($id, -32602, $validationError);
            }
        }

        if (!isset($this->handlers[$name])) {
            return $this->encodeError($id, -32603, "Tool '{$name}' is not configured.");
        }

        try {
            $rawResult = ($this->handlers[$name])($rawArgs);
        } catch (InvalidArgumentException $e) {
            return $this->encodeError($id, -32602, McpSanitizer::sanitizeText($e->getMessage()));
        } catch (Throwable $e) {
            return $this->encodeError($id, -32603, McpSanitizer::sanitizeText($e->getMessage()));
        }

        $sanitized = McpSanitizer::deepSanitize($rawResult);
        try {
            $text = json_encode($sanitized, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->encodeError($id, -32603, 'Tool result could not be serialized.');
        }

        return $this->encodeResult($id, [
            'content' => [
                ['type' => 'text', 'text' => $text],
            ],
            'structuredContent' => $sanitized,
            'isError' => false,
        ]);
    }

    private function encodeResult(int|string|null $id, mixed $result): string
    {
        return (string) json_encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function encodeError(int|string|null $id, int $code, string $message): string
    {
        return (string) json_encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => [
                'code' => $code,
                'message' => McpSanitizer::sanitizeText($message),
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
