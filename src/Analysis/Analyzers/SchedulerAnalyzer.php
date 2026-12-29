<?php

namespace OM\MorphTrack\Analysis\Analyzers;

use OM\MorphTrack\Analysis\Runtime\RuntimeAnalyzer;
use OM\MorphTrack\Analysis\Runtime\RuntimeSnapshot;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;

final class SchedulerAnalyzer extends RuntimeAnalyzer
{
    private const ACTIONS = ['command', 'job', 'call', 'exec'];

    protected function collect(RuntimeSnapshot $snapshot, string $path, array $nodes): void
    {
        $finder = new NodeFinder;
        $variables = ['schedule'];
        foreach ($finder->findInstanceOf($nodes, Node\Param::class) as $param) {
            if ($param->type instanceof Node\Name && $param->type->getLast() === 'Schedule') {
                $variables[] = $param->var->name;
            }
        }
        foreach ($this->chains($nodes) as [$root, $chain]) {
            if ($root instanceof Expr\StaticCall && $root->class instanceof Node\Name && $root->class->getLast() === 'Schedule') {
                array_unshift($chain, $root);
            } elseif (! $root instanceof Expr\Variable || ! in_array($root->name, $variables, true)) {
                continue;
            }
            $this->task($snapshot, $path, $chain);
        }
    }

    private function task(RuntimeSnapshot $snapshot, string $path, array $chain): void
    {
        $action = null;
        $fields = [];
        $label = "$path:".$chain[0]->getStartLine();
        foreach ($chain as $call) {
            if (! $call->name instanceof Node\Identifier || $call->isFirstClassCallable()) {
                continue;
            }
            $method = $call->name->name;
            if (in_array($method, self::ACTIONS, true)) {
                $action = $method;
                $argument = $call->args[0]->value ?? null;
                $name = $this->className($argument);
                if ($method === 'command' && $argument instanceof String_
                    && preg_match('/^([a-zA-Z0-9:_-]+)(?:\s|$)/', $argument->value, $matches)) {
                    $name = $matches[1];
                }
                $identity = $method.':'.($name ?? $path);
                $label .= " scheduled $method".($name ? " $name" : '');
                $fields['arguments or callback'] = RuntimeSnapshot::fingerprint($call->args);
            } elseif ($method === 'group') {
                $action = 'group';
                $identity = 'group:'.$path;
                $label .= ' schedule group';
            } else {
                $fields[$method][] = RuntimeSnapshot::fingerprint($call->args);
            }
        }
        if ($action !== null) {
            $snapshot->record($identity, $label, $fields);
        }
    }
}
