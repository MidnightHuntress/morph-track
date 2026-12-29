<?php

namespace OM\MorphTrack\Analysis\Analyzers;

use OM\MorphTrack\Analysis\Runtime\RuntimeAnalyzer;
use OM\MorphTrack\Analysis\Runtime\RuntimeSnapshot;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;

final class EventsAnalyzer extends RuntimeAnalyzer
{
    protected function collect(RuntimeSnapshot $snapshot, string $path, array $nodes): void
    {
        foreach ($this->classes($nodes) as $name => $class) {
            $interfaces = $this->interfaces($class);
            $label = "$path:{$class->getStartLine()}";
            if (str_starts_with($path, 'app/Events/')) {
                $fields = $this->payload($class);
                $fields += array_intersect_key($interfaces, array_flip([
                    'ShouldBroadcast', 'ShouldBroadcastNow', 'ShouldDispatchAfterCommit', 'ShouldRescue',
                ]));
                $fields += $this->methodFields($class, [
                    'broadcastOn', 'broadcastAs', 'broadcastWith', 'broadcastWhen', 'broadcastQueue',
                ]);
                $snapshot->record("event:$name", "$label event $name", $fields);
            }
            if (str_starts_with($path, 'app/Listeners/') || str_starts_with($path, 'app/Subscribers/')) {
                $fields = array_intersect_key($interfaces, array_flip(['ShouldQueue', 'ShouldQueueAfterCommit']));
                $fields += $this->methodFields($class, ['handle', '__invoke', 'subscribe', 'shouldQueue', 'failed']);
                foreach ($class->getMethods() as $method) {
                    $entry = $method->name->name;
                    if ($method->isPublic() && ($entry === '__invoke' || str_starts_with($entry, 'handle'))) {
                        $type = $method->params[0]->type ?? null;
                        $types = $type instanceof Node\UnionType ? $type->types : [$type];
                        $signatures = array_map([RuntimeSnapshot::class, 'fingerprint'], $types);
                        sort($signatures);
                        $fields['listener event types'][$entry] = $signatures;
                        $fields[$entry] = RuntimeSnapshot::fingerprint($method->stmts ?? []);
                    }
                }
                if (isset($fields['listener event types'])) {
                    ksort($fields['listener event types']);
                }
                $snapshot->record("listener:$name", "$label listener $name", $fields);
            }
            if (str_starts_with($path, 'app/Providers/')) {
                foreach ($class->getProperties() as $property) {
                    foreach ($property->props as $prop) {
                        if (! in_array($prop->name->name, ['listen', 'subscribe'], true) || ! $prop->default instanceof Expr\Array_) {
                            continue;
                        }
                        foreach ($prop->default->items as $item) {
                            if ($prop->name->name === 'subscribe') {
                                $this->binding($snapshot, $path, null, $item->value);

                                continue;
                            }
                            if ($item->value instanceof Expr\Array_) {
                                foreach ($item->value->items as $listener) {
                                    $this->binding($snapshot, $path, $item->key, $listener->value);
                                }
                            } else {
                                $this->binding($snapshot, $path, $item->key, $item->value);
                            }
                        }
                    }
                }
            }
        }
        foreach ($this->chains($nodes) as [$root]) {
            $event = null;
            if ($root instanceof Expr\StaticCall && $root->class instanceof Node\Name && $root->name instanceof Node\Identifier
                && $root->name->name === 'dispatch') {
                if ($root->class->getLast() === 'Event') {
                    $event = $this->className($root->args[0]->value ?? null);
                } elseif (str_contains($root->class->toString(), '\\Events\\')) {
                    $event = $root->class->toString();
                }
            } elseif ($root instanceof Expr\FuncCall && $root->name instanceof Node\Name && $root->name->toString() === 'event') {
                $event = $this->className($root->args[0]->value ?? null);
            }
            if ($event && ! $root->isFirstClassCallable()) {
                $snapshot->record("dispatch:$event", "$path:{$root->getStartLine()} dispatch $event", [
                    'dispatch arguments' => RuntimeSnapshot::fingerprint($root->args),
                ]);
            }
        }
        foreach ((new NodeFinder)->findInstanceOf($nodes, Expr\StaticCall::class) as $call) {
            if (! $call->class instanceof Node\Name || $call->class->getLast() !== 'Event'
                || ! $call->name instanceof Node\Identifier || $call->isFirstClassCallable()) {
                continue;
            }
            $args = $call->args;
            if ($call->name->name === 'listen' && isset($args[1])) {
                $events = $args[0]->value;
                if ($events instanceof Expr\Array_) {
                    foreach ($events->items as $event) {
                        $this->binding($snapshot, $path, $event->value, $args[1]->value);
                    }
                } else {
                    $this->binding($snapshot, $path, $events, $args[1]->value);
                }
            } elseif ($call->name->name === 'listen' && isset($args[0]->value->params[0]->type)) {
                $this->binding($snapshot, $path, $args[0]->value->params[0]->type, $args[0]->value);
            } elseif ($call->name->name === 'subscribe' && isset($args[0])) {
                $this->binding($snapshot, $path, null, $args[0]->value);
            }
        }
    }

    private function binding(RuntimeSnapshot $snapshot, string $path, ?Node $event, Node $listener): void
    {
        $source = $event ? $this->symbol($event) : 'subscriber';
        $target = $this->symbol($listener);
        $label = "$path:{$listener->getStartLine()} binding $source -> $target";
        $identity = $event ? RuntimeSnapshot::fingerprint($event) : 'subscribe';
        $fields = [];
        if ($listener instanceof Expr\Closure || $listener instanceof Expr\ArrowFunction) {
            $fields['callback'] = RuntimeSnapshot::fingerprint($listener);
            $identity .= ':closure';
        } else {
            $identity .= ':'.RuntimeSnapshot::fingerprint($listener);
        }
        $snapshot->record("binding:$identity", $label, $fields);
    }

    private function symbol(Node $node): string
    {
        if ($node instanceof String_ && preg_match('/^[A-Za-z0-9_.:*-]+$/D', $node->value)) {
            return $node->value;
        }

        return $node instanceof Node\Name ? $node->toString() : ($this->className($node) ?? 'callback');
    }
}
