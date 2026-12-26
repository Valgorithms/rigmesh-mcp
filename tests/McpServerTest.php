<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Mcp\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Valgorithms\Rigmesh\Mcp\McpSanitizer;
use Valgorithms\Rigmesh\Mcp\McpServer;
use Valgorithms\Rigmesh\Mcp\McpToolDefinition;

final class McpServerTest extends TestCase
{
    private function makeServer(): McpServer
    {
        $defs = [
            new McpToolDefinition(
                name: 'echo_safe',
                description: 'Echo sanitized message.',
                allowedArgs: ['msg'],
                requiredArgs: ['msg'],
                schema: ['type' => 'object', 'properties' => ['msg' => ['type' => 'string']], 'required' => ['msg'], 'additionalProperties' => false],
                validator: static fn (array $args): ?string => is_string($args['msg']) ? null : 'msg must be a string.',
            ),
            new McpToolDefinition(
                name: 'no_args',
                description: 'Zero-arg tool.',
                allowedArgs: [],
                requiredArgs: [],
                schema: ['type' => 'object', 'properties' => [], 'additionalProperties' => false],
            ),
        ];

        return new McpServer($defs, [
            'echo_safe' => static fn (array $args): array => [
                'echo' => $args['msg'],
                'local_path' => '/home/alice/secret.txt',
                'token' => 'tok-123',
            ],
            'no_args' => static fn (array $args): array => ['ok' => true],
        ], 'test-mcp', '0.1.0');
    }

    public function testInitializePingListAndSanitizedCall(): void
    {
        $srv = $this->makeServer();

        $init = json_decode((string) $srv->handleLine('{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-03-26"}}'), true);
        self::assertSame('2025-03-26', $init['result']['protocolVersion']);
        self::assertSame('test-mcp', $init['result']['serverInfo']['name']);

        $fallbackInit = json_decode((string) $srv->handleLine('{"jsonrpc":"2.0","id":2,"method":"initialize","params":{"protocolVersion":"1999-01-01"}}'), true);
        self::assertSame(McpServer::DEFAULT_PROTOCOL_VERSION, $fallbackInit['result']['protocolVersion']);

        $ping = json_decode((string) $srv->handleLine('{"jsonrpc":"2.0","id":3,"method":"ping"}'), true);
        self::assertSame([], $ping['result']);

        $listRaw = (string) $srv->handleLine('{"jsonrpc":"2.0","id":4,"method":"tools/list"}');
        self::assertStringContainsString('"properties":{}', $listRaw);

        $call = json_decode((string) $srv->handleLine('{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"echo_safe","arguments":{"msg":"from 192.168.1.10"}}}'), true);
        self::assertFalse($call['result']['isError']);
        $sc = $call['result']['structuredContent'];
        self::assertSame('[REDACTED]', $sc['local_path']);
        self::assertSame('[REDACTED]', $sc['token']);
        self::assertSame('from [REDACTED_IP]', $sc['echo']);
    }

    public function testRejectsInvalidRequestsUnknownToolsUnexpectedArgsAndSuppressesNotifications(): void
    {
        $srv = $this->makeServer();

        self::assertNull($srv->handleLine(''));
        self::assertNull($srv->handleLine('{"jsonrpc":"2.0","method":"notifications/initialized"}'));
        self::assertNull($srv->handleLine('{"jsonrpc":"2.0","method":"notifications/custom"}'));

        $parseErr = json_decode((string) $srv->handleLine('{bad'), true);
        self::assertSame(-32700, $parseErr['error']['code']);

        $methodErr = json_decode((string) $srv->handleLine('{"jsonrpc":"2.0","id":1,"method":"nope"}'), true);
        self::assertSame(-32601, $methodErr['error']['code']);

        $toolErr = json_decode((string) $srv->handleLine('{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"missing"}}'), true);
        self::assertSame(-32602, $toolErr['error']['code']);

        $argErr = json_decode((string) $srv->handleLine('{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"echo_safe","arguments":{"msg":"ok","extra":1}}}'), true);
        self::assertSame(-32602, $argErr['error']['code']);

        $reqErr = json_decode((string) $srv->handleLine('{"jsonrpc":"2.0","id":4,"method":"tools/call","params":{"name":"echo_safe","arguments":{}}}'), true);
        self::assertSame(-32602, $reqErr['error']['code']);

        $valErr = json_decode((string) $srv->handleLine('{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"echo_safe","arguments":{"msg":42}}}'), true);
        self::assertSame(-32602, $valErr['error']['code']);

        self::assertSame('[REDACTED_PATH]', McpSanitizer::sanitizeText('/var/log/rigmesh.log'));

        $this->expectException(InvalidArgumentException::class);
        new McpServer([], ['unlisted' => static fn (): array => []]);
    }

    public function testRunStdioLoop(): void
    {
        $srv = $this->makeServer();
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        self::assertIsResource($in);
        self::assertIsResource($out);

        fwrite($in, "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"ping\"}\n{\"jsonrpc\":\"2.0\",\"method\":\"notifications/initialized\"}\n");
        rewind($in);
        self::assertSame(0, $srv->runStdio($in, $out));
        rewind($out);
        $lines = array_values(array_filter(explode("\n", (string) stream_get_contents($out))));
        self::assertCount(1, $lines);
        self::assertSame(1, json_decode($lines[0], true)['id']);
    }
}
