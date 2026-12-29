<?php

namespace OM\MorphTrack\Analysis\Runtime;

use OM\MorphTrack\Analysis\AnalysisResult;
use PhpParser\Node;
use PhpParser\NodeDumper;

final class RuntimeSnapshot
{
    private array $records = [];

    public static function fingerprint(Node|array|null $node): string
    {
        return $node === null ? 'absent' : hash('sha256', (new NodeDumper)->dump($node));
    }

    public function record(string $id, string $label, array $fields): void
    {
        ksort($fields);
        $this->records[$id][] = compact('label', 'fields');
    }

    public function compare(self $target, AnalysisResult $result): void
    {
        foreach (array_keys($this->records + $target->records) as $id) {
            $before = $this->records[$id] ?? [];
            $after = $target->records[$id] ?? [];
            // Eliminate exact matches first. Repeated commands can move or swap lines.
            $matches = [];
            foreach ($before as $index => $record) {
                $matches[serialize($record['fields'])][] = $index;
            }
            foreach ($after as $index => $record) {
                $key = serialize($record['fields']);
                if (! empty($matches[$key])) {
                    unset($before[array_pop($matches[$key])], $after[$index]);
                }
            }
            $before = array_values($before);
            $after = array_values($after);
            foreach ($before as $index => $record) {
                if (! isset($after[$index])) {
                    $result->breaking[] = $record['label'].' removed';

                    continue;
                }
                $this->changes($record['fields'], $after[$index]['fields'], $after[$index]['label'], $result);
            }
            foreach (array_diff_key($after, $before) as $record) {
                $result->added[] = $record['label'].' added';
            }
        }
    }

    private function changes(array $old, array $new, string $label, AnalysisResult $result): void
    {
        foreach (array_keys($old + $new) as $key) {
            if (($old[$key] ?? null) === ($new[$key] ?? null)) {
                continue;
            }
            $action = ! isset($old[$key]) ? 'added' : (! isset($new[$key]) ? 'removed' : 'changed');
            $message = "$label $key $action";
            if ($this->breaking($key, $action)) {
                $result->breaking[] = $message;
            } else {
                $result->warnings[] = $message;
            }
        }
    }

    private function breaking(string $key, string $action): bool
    {
        if (str_starts_with($key, 'payload ')) {
            return $action !== 'added';
        }
        if (in_array($key, ['constructor contract', 'listener event types', 'ShouldQueue', 'ShouldQueueAfterCommit', 'dispatch mode'], true)) {
            return true;
        }

        return $action === 'removed' && in_array($key, [
            'handle', '__invoke', 'afterCommit calls', 'ShouldBeEncrypted', 'subscribe', 'ShouldBeUnique', 'ShouldBeUniqueUntilProcessing', 'ShouldDispatchAfterCommit',
            'withoutOverlapping', 'onOneServer', 'afterCommit', 'ShouldBroadcast', 'ShouldBroadcastNow',
        ], true);
    }
}
