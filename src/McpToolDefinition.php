<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Mcp;

use Closure;
use InvalidArgumentException;

/**
 * Immutable allowlisted MCP tool specification with optional argument validator.
 */
final readonly class McpToolDefinition
{
    /** @var Closure(array<string, mixed>): ?string|null */
    public ?Closure $validator;

    /**
     * @param list<string> $allowedArgs
     * @param list<string> $requiredArgs
     * @param array<string, mixed> $schema
     * @param (callable(array<string, mixed>): ?string)|null $validator
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $allowedArgs,
        public array $requiredArgs,
        public array $schema,
        ?callable $validator = null,
    ) {
        if (trim($this->name) === '') {
            throw new InvalidArgumentException('MCP tool name must not be empty.');
        }
        $this->validator = $validator !== null
            ? ($validator instanceof Closure ? $validator : Closure::fromCallable($validator))
            : null;
    }

    /**
     * @param array{description: string, allowed_args: list<string>, required_args: list<string>, schema: array<string, mixed>} $raw
     * @param (callable(array<string, mixed>): ?string)|null $validator
     */
    public static function fromArray(string $name, array $raw, ?callable $validator = null): self
    {
        return new self(
            name: $name,
            description: $raw['description'],
            allowedArgs: $raw['allowed_args'],
            requiredArgs: $raw['required_args'],
            schema: $raw['schema'],
            validator: $validator,
        );
    }

    /**
     * @return array{name: string, description: string, inputSchema: array<string, mixed>}
     */
    public function toListEntry(): array
    {
        $schema = $this->schema;
        if (($schema['properties'] ?? null) === []) {
            $schema['properties'] = (object) [];
        }

        return [
            'name' => $this->name,
            'description' => $this->description,
            'inputSchema' => $schema,
        ];
    }
}
