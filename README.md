# rigmesh-mcp

Fail-closed, line-delimited JSON-RPC 2.0 stdio MCP server framework, allowlisted tool schema validator, and deep privacy sanitizer extracted from `rigmesh` (PHP 8.6).

## Components

- **`McpToolDefinition`**: Immutable tool contract (`name`, `description`, `allowedArgs`, `requiredArgs`, JSON Schema, optional validator closure).
- **`McpSanitizer`**: Deep privacy redaction via `rigmesh-protocol`'s `PrivacySanitizer` plus generic Windows/POSIX absolute path scrubbing.
- **`McpServer`**: Strict JSON-RPC 2.0 dispatcher handling `initialize`, `ping`, `tools/list`, `tools/call`, notification suppression, and stdio serving (`runStdio`).

## Verification

```bash
composer install --no-interaction
composer test
```

## License

MIT — see [LICENSE](LICENSE).
