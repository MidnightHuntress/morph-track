<?php

namespace OM\MorphTrack\Analysis\Configuration;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\NodeDumper;
use PhpParser\NodeFinder;

final class ConfigFile
{
    public array $keys = [];

    public array $references = [];

    public array $workerSettings = [];

    public array $diagnostics = [];

    public bool $dynamicEnv = false;

    public bool $valid = true;

    public bool $parseFailed = false;

    public bool $partial = false;

    public function inspect(array $nodes, bool $config): void
    {
        $finder = new NodeFinder;
        foreach ($finder->findInstanceOf($nodes, Expr\BinaryOp\Coalesce::class) as $coalesce) {
            if ($this->environmentCall($coalesce->left)) {
                $coalesce->left->setAttribute('fallback', $coalesce->right);
            }
        }
        foreach ($finder->find($nodes, fn ($n) => $this->environmentCall($n)) as $call) {
            $ref = $this->reference($call);
            if ($ref === null) {
                $this->dynamicEnv = true;

                continue;
            }
            $this->references[$ref['key']][] = ['line' => $call->getStartLine(), 'required' => $ref['required']];
        }
        if (! $config) {
            return;
        }
        $returns = array_values(array_filter($nodes, fn ($n) => $n instanceof Node\Stmt\Return_));
        if (count($returns) !== 1 || ! $returns[0]->expr instanceof Expr\Array_) {
            $this->diagnostics[] = 'Cannot statically resolve the returned configuration array';
            $this->valid = false;

            return;
        }
        $this->flatten($returns[0]->expr, '');
    }

    private function flatten(Expr\Array_ $array, string $prefix): void
    {
        foreach ($array->items as $item) {
            if ($item->unpack || ! $item->key instanceof Scalar\String_
                || ! preg_match('/^[a-zA-Z0-9_.:-]+$/D', $item->key->value)) {
                $this->diagnostics[] = 'Dynamic or non-string configuration key at line '.$item->getStartLine();
                $this->partial = true;

                continue;
            }
            $key = $prefix.$item->key->value;
            if (isset($this->keys[$key])) {
                $this->diagnostics[] = "Duplicate configuration key $key";
                $this->valid = false;
            }
            $value = $item->value;
            if ($value instanceof Scalar\Int_ && in_array($item->key->value, ['timeout', 'retry_after', 'minProcesses', 'maxProcesses'], true)) {
                $this->workerSettings[$key] = $value->value;
            } elseif ($value instanceof Scalar\String_ && $item->key->value === 'connection'
                && preg_match('/^[A-Za-z0-9_-]+$/D', $value->value)) {
                $this->workerSettings[$key] = $value->value;
            } elseif (in_array($item->key->value, ['connection', 'timeout', 'retry_after', 'minProcesses', 'maxProcesses'], true)) {
                // A dynamic override masks the corresponding Horizon default.
                $this->workerSettings[$key] = null;
            }
            $lookup = $value instanceof Expr\Cast ? $value->expr : $value;
            if ($lookup instanceof Expr\BinaryOp\Coalesce) {
                $lookup = $lookup->left;
            }
            $nested = $value instanceof Expr\Array_ && $this->isMap($value);
            $this->keys[$key] = [
                'type' => $this->type($value),
                'fingerprint' => $nested ? null : $this->fingerprint($value),
                'reference' => $this->environmentCall($lookup) ? $this->reference($lookup) : null,
                'line' => $item->getStartLine(),
            ];
            if ($nested) {
                $this->flatten($value, $key.'.');
            }
        }
    }

    private function isMap(Expr\Array_ $array): bool
    {
        foreach ($array->items as $item) {
            if ($item->unpack || ($item->key !== null && ! $item->key instanceof Scalar\Int_)) {
                return true;
            }
        }

        return false;
    }

    private function type(Expr $value): string
    {
        return match (true) {
            $value instanceof Scalar\String_, $value instanceof Expr\Cast\String_ => 'string',
            $value instanceof Scalar\Int_, $value instanceof Expr\Cast\Int_ => 'int',
            $value instanceof Scalar\Float_, $value instanceof Expr\Cast\Double => 'float',
            $value instanceof Expr\Cast\Bool_ => 'bool',
            $value instanceof Expr\Array_, $value instanceof Expr\Cast\Array_ => 'array',
            $value instanceof Expr\ConstFetch => match (strtolower($value->name->toString())) {
                'true', 'false' => 'bool',
                'null' => 'null',
                default => 'expression',
            },
            default => 'expression',
        };
    }

    private function environmentCall(Node $node): bool
    {
        if ($node instanceof Expr\ArrayDimFetch && $node->var instanceof Expr\Variable) {
            return $node->var->name === '_ENV';
        }
        if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
            return in_array(strtolower($node->name->toString()), ['env', 'getenv'], true);
        }

        return $node instanceof Expr\StaticCall && $node->class instanceof Node\Name
            && $node->class->getLast() === 'Env' && $node->name instanceof Node\Identifier
            && $node->name->toLowerString() === 'get';
    }

    private function reference(Expr $call): ?array
    {
        $fallback = $call->getAttribute('fallback');
        if ($call instanceof Expr\ArrayDimFetch) {
            $key = $call->dim;
            $default = $fallback;
        } else {
            if ($call->isFirstClassCallable()) {
                return null;
            }
            $args = [];
            foreach ($call->getArgs() as $index => $arg) {
                $args[$arg->name?->name ?? $index] = $arg->value;
            }
            $key = $args['key'] ?? $args['name'] ?? $args[0] ?? null;
            $native = $call instanceof Expr\FuncCall && strtolower($call->name->toString()) === 'getenv';
            $default = $native ? null : ($args['default'] ?? $args[1] ?? null);
            if (! $native && (! $default || $this->type($default) === 'null')) {
                $default = $fallback;
            }
        }
        if (! $key instanceof Scalar\String_ || ! preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/D', $key->value)) {
            return null;
        }

        return [
            'key' => $key->value,
            'required' => $default === null || $this->type($default) === 'null',
            'type' => $default ? $this->type($default) : 'null',
        ];
    }

    private function fingerprint(Expr $value): string
    {
        return hash('sha256', (new NodeDumper)->dump($value));
    }
}
