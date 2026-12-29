<?php

namespace OM\MorphTrack\Analysis\Database;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;

final class MigrationParser
{
    private Parser $parser;

    public function __construct()
    {
        $this->parser = (new ParserFactory)->createForNewestSupportedVersion();
    }

    /** @return iterable<MigrationOperation> */
    public function operations(string $source): iterable
    {
        $nodes = $this->parser->parse($source) ?? [];
        $nodes = (new NodeTraverser(new NameResolver))->traverse($nodes);
        $finder = new NodeFinder;
        $classes = $finder->findInstanceOf($nodes, Stmt\Class_::class);
        foreach ($classes as $class) {
            $up = $class->getMethod('up');
            if ($up) {
                yield from $this->walk($up->stmts ?? []);

                return;
            }
        }

        if ($classes || ! str_contains($source, '<?php')) {
            yield new MigrationOperation('unknown', 'missing up()', '?', [], [], 1);

            return;
        }

        yield from $this->walk($nodes);
    }

    private function walk(
        array $nodes,
        ?string $variable = null,
        string $table = '?',
        bool $creating = false,
        string $connection = '',
    ): iterable {
        foreach ($nodes as $node) {
            if (! $node instanceof Node || $node instanceof Stmt\ClassLike || $node instanceof Stmt\Function_) {
                continue;
            }
            if ($node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall) {
                yield from $this->chain($node, $variable, $table, $creating, $connection);

                continue;
            }
            foreach ($node->getSubNodeNames() as $key) {
                $children = $node->$key;
                yield from $this->walk(is_array($children) ? $children : [$children], $variable, $table, $creating, $connection);
            }
        }
    }

    private function chain(Expr $node, ?string $variable, string $table, bool $creating, string $connection): iterable
    {
        $calls = [];
        while ($node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall) {
            array_unshift($calls, $node);
            $node = $node instanceof Expr\MethodCall ? $node->var : $node->class;
        }
        $kind = match (true) {
            $node instanceof Node\Name => $node->getLast(),
            $node instanceof Expr\Variable && $variable !== null && $node->name === $variable => 'Blueprint',
            default => 'unknown',
        };
        $first = array_shift($calls);
        if ($kind === 'unknown') {
            yield new MigrationOperation('unknown', 'custom migration call', $table, [], [], $first->getStartLine());

            return;
        }
        if (in_array($kind, ['Schema', 'DB'], true) && $this->name($first) === 'connection' && $calls) {
            $connection = $this->identifier($this->arguments($first)[0] ?? null);
            $first = array_shift($calls);
        }
        if ($first->isFirstClassCallable()) {
            yield new MigrationOperation('unknown', 'callable', $table, [], [], $first->getStartLine());

            return;
        }
        $method = $this->name($first);
        $args = $this->arguments($first);
        $line = $first->getStartLine();
        $modifiers = [];
        foreach ($calls as $call) {
            $modifiers[$this->name($call)] = $this->arguments($call);
        }

        if (($kind === 'DB' && $method === 'transaction')
            || ($kind === 'Schema' && $method === 'withoutForeignKeyConstraints')) {
            $callback = $first->getArgs()[0]->value ?? null;
            if ($callback instanceof Expr\Closure || $callback instanceof Expr\ArrowFunction) {
                yield from $this->walk($callback->getStmts());
            } else {
                yield new MigrationOperation('unknown', $method, $table, [], [], $line);
            }

            return;
        }

        if ($kind === 'Schema') {
            $table = $this->identifier($args['table'] ?? $args['from'] ?? $args[0] ?? null);
            if ($method === 'dropAllTables') {
                $table = '*';
            }
            yield new MigrationOperation('schema', $method, $table, $args, $modifiers, $line, $connection);
            if (in_array($method, ['create', 'table'], true)) {
                foreach ($first->getArgs() as $arg) {
                    $callback = $arg->value;
                    if ($callback instanceof Expr\Closure || $callback instanceof Expr\ArrowFunction) {
                        $var = $callback->params[0]->var->name ?? null;
                        yield from $this->walk($callback->getStmts(), $var, $table, $method === 'create', $connection);

                        return;
                    }
                }
                yield new MigrationOperation('unknown', 'dynamic schema callback', $table, [], [], $line, $connection);
            }
        } elseif ($kind === 'Blueprint') {
            yield new MigrationOperation($creating ? 'create' : 'alter', $method, $table, $args, $modifiers, $line, $connection);
        } elseif ($kind === 'DB') {
            if ($method === 'table') {
                $table = $this->identifier($args[0] ?? null);
                $method = array_key_last($modifiers) ?? $method;
            }
            yield new MigrationOperation('db', $method, $table, $args, $modifiers, $line, $connection);
        } else {
            yield new MigrationOperation('unknown', 'custom migration call', $table, [], [], $line, $connection);
        }
    }

    private function name(Expr $call): string
    {
        return $call->name instanceof Node\Identifier ? $call->name->name : '?';
    }

    private function arguments(Expr $call): array
    {
        if ($call->isFirstClassCallable()) {
            return [];
        }
        $args = [];
        foreach ($call->getArgs() as $i => $arg) {
            $args[$arg->name?->name ?? $i] = $this->literal($arg->value);
        }

        return $args;
    }

    private function literal(Expr $value): mixed
    {
        if ($value instanceof Expr\Array_) {
            return array_map(fn ($item) => $item ? $this->literal($item->value) : null, $value->items);
        }
        if ($value instanceof Expr\ConstFetch) {
            return match (strtolower($value->name->toString())) {
                'true' => true,
                'false' => false,
                default => null,
            };
        }

        return $value instanceof Node\Scalar\String_ || $value instanceof Node\Scalar\Int_
            || $value instanceof Node\Scalar\Float_ ? $value->value : null;
    }

    private function identifier(mixed $name): string
    {
        return is_string($name) ? $name : '?';
    }
}
