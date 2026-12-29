<?php

namespace OM\MorphTrack\Analysis\Runtime;

use OM\MorphTrack\Analysis\AnalysisContext;
use OM\MorphTrack\Analysis\AnalysisResult;
use OM\MorphTrack\Analysis\Analyzer;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;

abstract class RuntimeAnalyzer implements Analyzer
{
    abstract protected function collect(RuntimeSnapshot $snapshot, string $path, array $nodes): void;

    public function analyze(AnalysisContext $context): AnalysisResult
    {
        $scan = $context->configuration();
        $result = new AnalysisResult;
        $snapshots = [new RuntimeSnapshot, new RuntimeSnapshot];
        $invalid = [];
        foreach ($scan->syntax as $files) {
            foreach ($files as $path => $nodes) {
                if ($nodes === null) {
                    $invalid[$path] = true;
                }
            }
        }
        foreach ($context->changes() as $change) {
            if ($change['previous'] && (isset($invalid[$change['path']]) || isset($invalid[$change['previous']]))) {
                $invalid[$change['path']] = $invalid[$change['previous']] = true;
            }
        }
        foreach ($invalid as $path => $_) {
            $result->warnings[] = "$path cannot compare PHP declarations";
        }
        foreach ($scan->syntax as $side => $files) {
            foreach (array_diff_key($files, $invalid) as $path => $nodes) {
                $this->collect($snapshots[$side], $path, $nodes);
            }
        }
        $snapshots[0]->compare($snapshots[1], $result);

        return $result;
    }

    protected function classes(array $nodes): iterable
    {
        foreach ((new NodeFinder)->findInstanceOf($nodes, Class_::class) as $class) {
            if (! $class->isAnonymous()) {
                yield $class->namespacedName->toString() => $class;
            }
        }
    }

    protected function interfaces(Class_ $class): array
    {
        return array_fill_keys(array_map(fn ($name) => $name->getLast(), $class->implements), true);
    }

    protected function payload(Class_ $class, array $exclude = []): array
    {
        $fields = [];
        foreach ($class->getProperties() as $property) {
            if ($property->isStatic()) {
                continue;
            }
            foreach ($property->props as $prop) {
                $name = $prop->name->name;
                if (! in_array($name, $exclude, true)) {
                    $fields["payload $name"] = [$property->flags, RuntimeSnapshot::fingerprint($property->type)];
                }
            }
        }
        $required = [];
        foreach ($class->getMethod('__construct')?->params ?? [] as $param) {
            $name = $param->var->name;
            $type = RuntimeSnapshot::fingerprint($param->type);
            if ($param->flags && ! in_array($name, $exclude, true)) {
                $fields["payload $name"] = [$param->flags, $type];
            }
            if (! $param->default && ! $param->variadic) {
                $required[] = [$name, $type];
            }
        }
        $fields['constructor contract'] = $required;

        return $fields;
    }

    protected function methodFields(Class_ $class, array $names): array
    {
        $fields = [];
        foreach ($names as $name) {
            if ($method = $class->getMethod($name)) {
                $fields[$name] = RuntimeSnapshot::fingerprint($method);
            }
        }

        return $fields;
    }

    /** @return iterable<array{Expr, list<Expr>}> */
    protected function chains(array $nodes): iterable
    {
        $calls = (new NodeFinder)->find($nodes, fn ($node) => $node instanceof Expr\MethodCall
            || $node instanceof Expr\StaticCall || $node instanceof Expr\FuncCall);
        $inner = [];
        foreach ($calls as $call) {
            if ($call instanceof Expr\MethodCall) {
                $inner[spl_object_id($call->var)] = true;
            }
        }
        foreach ($calls as $call) {
            if (isset($inner[spl_object_id($call)])) {
                continue;
            }
            $chain = [];
            while ($call instanceof Expr\MethodCall) {
                array_unshift($chain, $call);
                $call = $call->var;
            }
            yield [$call, $chain];
        }
    }

    protected function className(?Node $node): ?string
    {
        if ($node instanceof Expr\New_ && $node->class instanceof Node\Name) {
            return $node->class->toString();
        }
        if ($node instanceof Expr\ClassConstFetch && $node->class instanceof Node\Name
            && $node->name instanceof Node\Identifier && $node->name->toLowerString() === 'class') {
            return $node->class->toString();
        }

        return null;
    }
}
