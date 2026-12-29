<?php

namespace OM\MorphTrack\Analysis\Database;

final class Column
{
    private const INTEGER_WIDTH = [
        'tinyInteger' => 8, 'smallInteger' => 16, 'mediumInteger' => 24,
        'integer' => 32, 'bigInteger' => 64,
    ];

    private function __construct(
        public string $type,
        public bool $nullable,
        public bool $unsigned,
        public ?int $size,
        public ?int $scale,
        public ?array $allowed,
    ) {}

    public static function from(string $method, array $args, array $modifiers): self
    {
        $type = match ($method) {
            'id', 'bigIncrements', 'foreignId' => 'unsignedBigInteger',
            'increments' => 'unsignedInteger',
            default => $method,
        };
        $unsigned = str_starts_with($type, 'unsigned') || self::enabled($modifiers, 'unsigned');
        $type = lcfirst(preg_replace('/^unsigned/', '', $type));
        $size = match ($type) {
            'string', 'char' => $args['length'] ?? (array_key_exists(1, $args) ? $args[1] : 255),
            'decimal' => $args['total'] ?? (array_key_exists(1, $args) ? $args[1] : 8),
            default => null,
        };
        $scale = $type === 'decimal' ? ($args['places'] ?? (array_key_exists(2, $args) ? $args[2] : 2)) : null;
        $allowed = $type === 'enum' ? ($args['allowed'] ?? $args[1] ?? null) : null;

        return new self($type, self::enabled($modifiers, 'nullable'), $unsigned,
            is_int($size) ? $size : null, is_int($scale) ? $scale : null, is_array($allowed) ? $allowed : null);
    }

    private static function enabled(array $modifiers, string $key): bool
    {
        return isset($modifiers[$key]) && ($modifiers[$key]['value'] ?? $modifiers[$key][0] ?? true) !== false;
    }

    public function label(): string
    {
        $size = $this->size === null ? '' : '('.$this->size.($this->scale !== null ? ','.$this->scale : '').')';

        return ($this->unsigned ? 'unsigned ' : '').$this->type.$size;
    }

    public function risks(self $next): array
    {
        $risks = [];
        if ($this->nullable && ! $next->nullable) {
            $risks[] = 'nullable to NOT NULL';
        }
        if ($this->unsigned !== $next->unsigned) {
            $risks[] = 'signedness changed';
        }
        if (isset(self::INTEGER_WIDTH[$this->type], self::INTEGER_WIDTH[$next->type])) {
            if (self::INTEGER_WIDTH[$this->type] > self::INTEGER_WIDTH[$next->type]) {
                $risks[] = 'narrower integer';
            }
        } elseif ($this->type !== $next->type) {
            $risks[] = 'type conversion';
        } elseif ($this->type === 'decimal') {
            if (isset($this->size, $this->scale, $next->size, $next->scale)
                && ($next->scale < $this->scale || $next->size - $next->scale < $this->size - $this->scale)) {
                $risks[] = 'reduced decimal range or scale';
            }
        } elseif (isset($this->size, $next->size) && $next->size < $this->size) {
            $risks[] = 'shorter column';
        } elseif ($this->allowed !== null && $next->allowed !== null
            && array_diff($this->allowed, $next->allowed)) {
            $risks[] = 'removed enum values';
        }

        return $risks;
    }
}
