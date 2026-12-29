<?php

namespace OM\MorphTrack\Analysis\Database;

final class MigrationOperation
{
    public function __construct(
        public string $kind,
        public string $method,
        public string $table,
        public array $args,
        public array $modifiers,
        public int $line,
        public string $connection = '',
    ) {}

    public function field(): string
    {
        $name = $this->args['column'] ?? $this->args['from'] ?? $this->args[0] ?? ($this->method === 'id' ? 'id' : null);

        return is_string($name) ? $name : '?';
    }

    public function destination(): string
    {
        $next = $this->args['to'] ?? $this->args[1] ?? null;

        return is_string($next) ? $next : '?';
    }
}
