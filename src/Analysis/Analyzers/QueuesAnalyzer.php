<?php

namespace OM\MorphTrack\Analysis\Analyzers;

use OM\MorphTrack\Analysis\AnalysisContext;
use OM\MorphTrack\Analysis\AnalysisResult;
use OM\MorphTrack\Analysis\Runtime\RuntimeAnalyzer;
use OM\MorphTrack\Analysis\Runtime\RuntimeSnapshot;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;

final class QueuesAnalyzer extends RuntimeAnalyzer
{
    private const OPTIONS = [
        'queue', 'connection', 'tries', 'timeout', 'backoff', 'maxExceptions', 'failOnTimeout',
        'delay', 'afterCommit', 'uniqueFor', 'deleteWhenMissingModels', 'middleware',
    ];

    public function analyze(AnalysisContext $context): AnalysisResult
    {
        $result = parent::analyze($context);
        $scan = $context->configuration();
        foreach (['config/queue.php', 'config/horizon.php'] as $path) {
            if (! isset($scan->changed[$path], $scan->files[$path])) {
                continue;
            }
            [$old, $new] = $scan->files[$path];
            if (! $new) {
                $result->breaking[] = "$path worker configuration removed";

                continue;
            }
            if (! $new->valid || $new->partial || $old?->valid === false || $old?->partial) {
                $result->warnings[] = "$path dynamic worker settings require review";
            }
            if (! $new->valid || $old?->valid === false) {
                continue;
            }
            $before = $old?->keys ?? [];
            foreach (array_keys($before + $new->keys) as $key) {
                if (($new->partial && ! isset($new->keys[$key])) || ($old?->partial && ! isset($before[$key]))) {
                    continue;
                }
                if (! isset($new->keys[$key])) {
                    if (preg_match('/^(connections|defaults|environments)\.[^.]+$/D', $key)) {
                        $result->breaking[] = "$path $key removed";
                    } else {
                        $result->warnings[] = "$path $key removed";
                    }
                } elseif (! isset($before[$key])) {
                    $result->added[] = "$path $key added";
                } elseif ($before[$key]['fingerprint'] !== $new->keys[$key]['fingerprint']) {
                    $result->warnings[] = "$path $key changed, review worker routing and restart";
                }
            }
        }

        $queue = $scan->files['config/queue.php'] ?? [null, null];
        $horizon = $scan->files['config/horizon.php'] ?? [null, null];
        $prior = $this->workerRisks($queue[0]?->workerSettings ?? [], $horizon[0]?->workerSettings ?? []);
        $target = $this->workerRisks($queue[1]?->workerSettings ?? [], $horizon[1]?->workerSettings ?? []);
        foreach (array_diff($target, $prior) as $risk) {
            $result->breaking[] = $risk;
        }

        return $result;
    }

    private function workerRisks(array $queue, array $horizon): array
    {
        $risks = [];
        foreach (array_keys($horizon) as $key) {
            if (! preg_match('/^(defaults|environments\\.[^.]+)\\.([^.]+)\\.[^.]+$/D', $key, $match)) {
                continue;
            }
            $pool = $match[1].'.'.$match[2];
            $defaults = 'defaults.'.$match[2];
            $setting = fn ($option) => array_key_exists("$pool.$option", $horizon)
                ? $horizon["$pool.$option"]
                : ($horizon["$defaults.$option"] ?? null);
            $timeout = $setting('timeout');
            $connection = $setting('connection');
            $retry = $queue["connections.$connection.retry_after"] ?? null;
            if ($retry !== null && $timeout !== null && ($timeout === 0 || $timeout >= $retry)) {
                $risks["$pool.timeout"] = "config/horizon.php $pool timeout ($timeout) must be positive and below retry_after ($retry), duplicate delivery risk";
            }
            $min = $setting('minProcesses');
            $max = $setting('maxProcesses');
            if ($min !== null && $max !== null && $min > $max) {
                $risks["$pool.processes"] = "config/horizon.php $pool minProcesses ($min) exceeds maxProcesses ($max)";
            }
        }

        return $risks;
    }

    protected function collect(RuntimeSnapshot $snapshot, string $path, array $nodes): void
    {
        $this->dispatches($snapshot, $path, $nodes);
        $job = str_starts_with($path, 'app/Jobs/');
        foreach ($this->classes($nodes) as $name => $class) {
            $interfaces = $this->interfaces($class);
            $queue = array_intersect_key($interfaces, array_flip([
                'ShouldQueue', 'ShouldQueueAfterCommit', 'ShouldBeUnique', 'ShouldBeUniqueUntilProcessing', 'ShouldBeEncrypted',
            ]));
            if (! $job && ! $queue) {
                continue;
            }
            $fields = $queue + $this->payload($class, self::OPTIONS);
            foreach ($class->attrGroups as $group) {
                foreach ($group->attrs as $attribute) {
                    $option = lcfirst($attribute->name->getLast());
                    if (in_array($option, self::OPTIONS, true)) {
                        $fields[$option.' attribute'] = RuntimeSnapshot::fingerprint($attribute->args);
                    }
                }
            }
            $fields += $this->methodFields($class, [
                'handle', '__invoke', 'failed', 'backoff', 'retryUntil', 'tries', 'middleware', 'uniqueId',
                'uniqueVia', 'viaQueue', 'viaConnection', 'shouldQueue', 'withDelay', '__serialize', '__unserialize',
            ]);
            foreach ($class->getProperties() as $property) {
                foreach ($property->props as $prop) {
                    if (in_array($prop->name->name, self::OPTIONS, true)) {
                        if ($prop->name->name === 'afterCommit' && $prop->default instanceof Expr\ConstFetch
                            && $prop->default->name->toLowerString() === 'false') {
                            continue;
                        }
                        $fields[$prop->name->name] = RuntimeSnapshot::fingerprint($prop);
                    }
                }
            }
            foreach ($class->getMethod('__construct')?->params ?? [] as $param) {
                if ($param->flags && in_array($param->var->name, self::OPTIONS, true)) {
                    $fields[$param->var->name] = RuntimeSnapshot::fingerprint($param);
                }
            }
            $finder = new NodeFinder;
            foreach ($finder->findInstanceOf($class->stmts, Expr\MethodCall::class) as $call) {
                if ($call->name instanceof Node\Identifier && in_array($call->name->name, [
                    'onQueue', 'onConnection', 'afterCommit', 'beforeCommit', 'delay', 'through',
                ], true)) {
                    $fields[$call->name->name.' calls'][] = RuntimeSnapshot::fingerprint($call->args);
                }
            }
            foreach ($finder->findInstanceOf($class->stmts, Expr\Assign::class) as $assignment) {
                $var = $assignment->var;
                if ($var instanceof Expr\PropertyFetch && $var->var instanceof Expr\Variable && $var->var->name === 'this'
                    && $var->name instanceof Node\Identifier && in_array($var->name->name, self::OPTIONS, true)) {
                    $fields[$var->name->name.' assignments'][] = RuntimeSnapshot::fingerprint($assignment->expr);
                }
            }
            $kind = $job ? 'job' : 'queued handler';
            $snapshot->record($name, "$path:{$class->getStartLine()} $kind $name", $fields);
        }
    }

    private function dispatches(RuntimeSnapshot $snapshot, string $path, array $nodes): void
    {
        foreach ($this->chains($nodes) as [$root, $chain]) {
            if ($root instanceof Expr\StaticCall && $root->class instanceof Node\Name && $root->name instanceof Node\Identifier) {
                $name = $root->class->toString();
                $mode = $root->name->name;
                if (! str_contains($name, '\\Jobs\\') || ! in_array($mode, [
                    'dispatch', 'dispatchSync', 'dispatchAfterResponse', 'dispatchIf', 'dispatchUnless',
                ], true)) {
                    continue;
                }
            } elseif ($root instanceof Expr\FuncCall && $root->name instanceof Node\Name
                && in_array($root->name->toString(), ['dispatch', 'dispatch_sync'], true)) {
                $name = $this->className($root->args[0]->value ?? null);
                if (! $name) {
                    continue;
                }
                $mode = $root->name->toString();
            } else {
                continue;
            }
            if ($root->isFirstClassCallable()) {
                continue;
            }
            $fields = ['dispatch mode' => $mode, 'dispatch arguments' => RuntimeSnapshot::fingerprint($root->args)];
            foreach ($chain as $call) {
                if ($call->name instanceof Node\Identifier) {
                    $fields[$call->name->name][] = RuntimeSnapshot::fingerprint($call->args);
                }
            }
            $snapshot->record("dispatch:$name", "$path:{$root->getStartLine()} dispatch $name", $fields);
        }
    }
}
