<?php

namespace OM\MorphTrack\Analysis\Database;

use OM\MorphTrack\Analysis\AnalysisResult;

final class MigrationReview
{
    /** @var array<string, array<string, Column>> */
    private array $columns = [];

    private const INDEXES = ['index', 'unique', 'primary', 'fullText', 'spatialIndex', 'foreign', 'constrained'];

    private const DROP_KEYS = ['dropIndex', 'dropUnique', 'dropPrimary', 'dropFullText', 'dropSpatialIndex',
        'dropForeign', 'renameIndex'];

    private const TYPES = [
        'id', 'increments', 'bigIncrements', 'foreignId', 'foreignUuid', 'foreignUlid', 'uuid', 'ulid',
        'string', 'char', 'text', 'tinyText', 'mediumText', 'longText', 'binary', 'json', 'jsonb', 'boolean',
        'integer', 'tinyInteger', 'smallInteger', 'mediumInteger', 'bigInteger', 'unsignedInteger',
        'unsignedTinyInteger', 'unsignedSmallInteger', 'unsignedMediumInteger', 'unsignedBigInteger',
        'float', 'double', 'decimal', 'unsignedDecimal', 'enum', 'set', 'year', 'date', 'time', 'timeTz',
        'dateTime', 'dateTimeTz', 'timestamp', 'timestampTz', 'ipAddress', 'macAddress', 'geometry', 'geography',
    ];

    /** @param iterable<MigrationOperation> $operations */
    public function inspect(string $path, iterable $operations, ?AnalysisResult $result): void
    {
        // Replay unchanged history into the model without reporting old operations.
        $report = $result ?? new AnalysisResult;
        foreach ($operations as $op) {
            $where = "$path:$op->line";
            $table = $op->connection === '' ? $op->table : "$op->connection:$op->table";
            $subject = "$where $table";
            if ($op->kind === 'db') {
                $this->databaseCall($report, $where, $op);
            } elseif ($op->kind === 'unknown' || $op->table === '?' || $op->connection === '?') {
                $report->warnings[] = "$where Review dynamic migration operation ($op->method)";
            } elseif ($op->kind === 'schema') {
                $this->schema($report, $op, $table, $subject);
            } else {
                $this->blueprint($report, $op, $table, $subject);
            }
        }
    }

    private function schema(AnalysisResult $report, MigrationOperation $op, string $table, string $subject): void
    {
        switch ($op->method) {
            case 'create':
                $this->columns[$table] = [];
                $report->added[] = "$subject create table";
                break;
            case 'drop':
            case 'dropIfExists':
                unset($this->columns[$table]);
                $report->breaking[] = "$subject destructive table drop";
                break;
            case 'dropAllTables':
                $this->columns = [];
                $report->breaking[] = "$subject destructive dropAllTables";
                break;
            case 'rename':
                $next = $op->destination();
                $target = $op->connection === '' ? $next : "$op->connection:$next";
                $this->columns[$target] = $this->columns[$table] ?? [];
                unset($this->columns[$table]);
                $report->breaking[] = "$subject rename table to $next";
                break;
            default:
                if (! in_array($op->method, ['table', 'hasColumn', 'hasTable', 'hasIndex'], true)) {
                    $report->warnings[] = "$subject review Schema::$op->method";
                }
        }
    }

    private function blueprint(AnalysisResult $result, MigrationOperation $op, string $table, string $subject): void
    {
        $method = $op->method;
        $field = $op->field();
        if ($method === 'renameColumn') {
            $next = $op->destination();
            if (isset($this->columns[$table][$field])) {
                $this->columns[$table][$next] = $this->columns[$table][$field];
            }
            unset($this->columns[$table][$field]);
            $result->breaking[] = "$subject.$field rename column to $next";

            return;
        }
        if (in_array($method, self::DROP_KEYS, true)) {
            $result->warnings[] = "$subject $method may affect integrity, query plans or locks";

            return;
        }
        if (str_starts_with($method, 'drop')) {
            $names = $op->args['columns'] ?? $op->args[0] ?? null;
            $columns = $method === 'dropColumn' ? (is_array($names) ? $names : $op->args) : [$field];
            foreach ($columns ?: ['?'] as $column) {
                $column = is_string($column) ? $column : '?';
                unset($this->columns[$table][$column]);
                $result->breaking[] = "$subject.$column destructive $method";
            }

            return;
        }
        if ($op->kind === 'alter') {
            foreach (array_intersect(self::INDEXES, [$method, ...array_keys($op->modifiers)]) as $index) {
                $result->warnings[] = "$subject $index may scan or lock existing rows";
            }
        }
        if (in_array($method, self::INDEXES, true)) {
            return;
        }
        if (! in_array($method, self::TYPES, true) || $field === '?') {
            if (in_array($method, ['timestamps', 'timestampsTz', 'softDeletes', 'softDeletesTz', 'rememberToken'], true)) {
                $result->added[] = "$subject add $method";
            } else {
                $result->warnings[] = "$subject review blueprint operation $method";
            }

            return;
        }
        $previous = $this->columns[$table][$field] ?? null;
        $column = Column::from($method, $op->args, $op->modifiers);
        $this->columns[$table][$field] = $column;
        if ($op->kind === 'alter') {
            $this->column($result, "$subject.$field", $op, $previous, $column);
        }
    }

    private function column(AnalysisResult $result, string $subject, MigrationOperation $op, ?Column $previous, Column $column): void
    {
        $modifiers = $op->modifiers;
        $method = $op->method;
        $default = $modifiers['default']['value'] ?? $modifiers['default'][0] ?? null;
        if (isset($modifiers['change'])) {
            $change = ($previous?->label() ?? 'unknown').' -> '.$column->label();
            $risks = $previous?->risks($column) ?? [];
            if ($risks) {
                $result->breaking[] = "$subject $change (".implode(', ', $risks).')';
            }
            $result->warnings[] = "$subject change $change may rewrite or lock the table";
        } elseif (! $column->nullable && ! isset($modifiers['autoIncrement'])
            && ! in_array($method, ['id', 'increments', 'bigIncrements'], true)
            && ! isset($modifiers['useCurrent']) && $default === null) {
            $result->warnings[] = "$subject NOT NULL without a known default, check existing rows";
        } else {
            $result->added[] = "$subject add ".$column->label();
        }
        if (isset($modifiers['after']) || isset($modifiers['first'])) {
            $result->warnings[] = "$subject column positioning may rebuild the table";
        }
    }

    private function databaseCall(AnalysisResult $result, string $where, MigrationOperation $op): void
    {
        $method = $op->method;
        $table = $op->table;
        $filtered = array_filter(array_keys($op->modifiers), fn ($key) => str_starts_with($key, 'where'));
        if ($method === 'truncate' || ($method === 'delete' && $table !== '?' && ! $filtered && empty($op->modifiers['delete']))) {
            $result->breaking[] = "$where $table destructive $method";

            return;
        }

        $sql = $op->args['query'] ?? $op->args[0] ?? null;
        if ($table === '?' && is_string($sql) && $this->destructiveSql($sql)) {
            $result->breaking[] = "$where potentially destructive SQL";

            return;
        }
        $result->warnings[] = "$where review DB::$method for data changes and locks";
    }

    private function destructiveSql(string $sql): bool
    {
        // Do not interpret keywords inside quoted values or comments as statements.
        $sql = preg_replace("~'(?:''|[^'])*'|/\\*.*?\\*/|--[^\\r\\n]*~s", ' ', $sql);
        foreach (explode(';', $sql) as $statement) {
            if (preg_match('/^\\s*(?:DROP\\s+(?:TABLE|DATABASE|SCHEMA)\\b|TRUNCATE\\b|RENAME\\s+TABLE\\b)/i', $statement)
                || (preg_match('/^\\s*DELETE\\s+FROM\\b/i', $statement) && ! preg_match('/\\bWHERE\\b/i', $statement))
                || preg_match('/^\\s*ALTER\\s+TABLE\\b.*?\\b(?:DROP\\s+(?!INDEX\\b|KEY\\b|CONSTRAINT\\b|FOREIGN\\b|PRIMARY\\b)|RENAME\\b)/is', $statement)) {
                return true;
            }
        }

        return false;
    }
}
