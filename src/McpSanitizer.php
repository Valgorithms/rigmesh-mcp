<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Mcp;

use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

/**
 * Deep privacy sanitizer for MCP tool outputs and JSON-RPC error strings.
 */
final class McpSanitizer
{
    /** @var list<string> */
    private const array REDACTED_KEYS = [
        'local_path',
        'host_path',
        'root_path',
        'absolute_path',
        'file_path',
        'state_file',
        'endpoint',
        'public_key_b64',
    ];

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public static function deepSanitize(array $data): array
    {
        $sanitized = PrivacySanitizer::sanitizeArray($data);
        foreach ($sanitized as $k => $v) {
            if (is_string($k) && in_array(strtolower(trim($k)), self::REDACTED_KEYS, true)) {
                $sanitized[$k] = PrivacySanitizer::REDACTED;
                continue;
            }
            if (is_string($v)) {
                $sanitized[$k] = self::sanitizeText($v);
            } elseif (is_array($v)) {
                $sanitized[$k] = self::deepSanitize($v);
            }
        }

        return $sanitized;
    }

    public static function sanitizeText(string $text): string
    {
        $out = PrivacySanitizer::sanitizeString($text);
        $out = (string) preg_replace('/(?i)[A-Z]:\\\\(?:[^\s"\'\\\\]+\\\\)+[^\s"\'\\\\]*/', '[REDACTED_PATH]', $out);
        $out = (string) preg_replace('/(?<![\w\[])\/(?:home|Users|tmp|var|etc|opt|root|proc|sys)\/[^\s"\']*/', '[REDACTED_PATH]', $out);

        return $out;
    }
}
