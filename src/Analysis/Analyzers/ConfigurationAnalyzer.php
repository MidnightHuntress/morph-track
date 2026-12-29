<?php

namespace OM\MorphTrack\Analysis\Analyzers;

use OM\MorphTrack\Analysis\AnalysisContext;
use OM\MorphTrack\Analysis\AnalysisResult;
use OM\MorphTrack\Analysis\Analyzer;

final class ConfigurationAnalyzer implements Analyzer
{
    public function analyze(AnalysisContext $context): AnalysisResult
    {
        $scan = $context->configuration();
        $result = new AnalysisResult;
        foreach ($scan->files as $path => [$old, $new]) {
            if (! str_starts_with($path, 'config/') || ! isset($scan->changed[$path])) {
                continue;
            }
            $prefix = str_replace('/', '.', substr($path, 7, -4));
            if (! $new) {
                $result->breaking[] = "$path removed configuration namespace $prefix";

                continue;
            }
            foreach (['base' => $old, 'target' => $new] as $side => $file) {
                foreach ($file?->diagnostics ?? [] as $diagnostic) {
                    $result->warnings[] = "$path ($side) $diagnostic";
                }
            }
            if (! $new->valid || $old?->valid === false) {
                continue;
            }
            $before = $old?->keys ?? [];
            if (! $old) {
                $result->added[] = "$path added configuration namespace $prefix";
            }
            $removed = $new->partial ? [] : array_diff_key($before, $new->keys);
            foreach ($removed as $key => $_) {
                if (! $this->hasMissingParent((string) $key, $removed)) {
                    $result->breaking[] = "$path removed $prefix.$key";
                }
            }
            foreach ($new->keys as $key => $entry) {
                $label = "$path:".$entry['line']." $prefix.$key";
                $prior = $before[$key] ?? null;
                if (! $prior && $old?->partial) {
                    continue;
                }
                if (! $prior) {
                    $result->added[] = "$label added";
                } elseif ($prior['fingerprint'] !== $entry['fingerprint']) {
                    $this->changed($result, $label, $prior, $entry);
                }
            }
        }

        return $result;
    }

    private function hasMissingParent(string $key, array $removed): bool
    {
        while (($dot = strrpos($key, '.')) !== false) {
            $key = substr($key, 0, $dot);
            if (isset($removed[$key])) {
                return true;
            }
        }

        return false;
    }

    private function changed(AnalysisResult $result, string $label, array $old, array $new): void
    {
        $from = $old['reference'];
        $to = $new['reference'];
        if ($old['type'] !== $new['type'] && ! in_array('expression', [$old['type'], $new['type']], true)) {
            $result->breaking[] = "$label changed type from {$old['type']} to {$new['type']}";
        } elseif ($from && $to) {
            if ($from['key'] !== $to['key']) {
                $result->breaking[] = "$label environment binding changed from {$from['key']} to {$to['key']}";
            } elseif (! $from['required'] && $to['required']) {
                $result->breaking[] = "$label removed environment default";
            } elseif (! $from['required'] && $from['type'] !== $to['type']
                && ! in_array('expression', [$from['type'], $to['type']], true) && $old['type'] === 'expression') {
                $result->breaking[] = "$label changed default type from {$from['type']} to {$to['type']}";
            } else {
                $result->warnings[] = "$label environment default or lookup changed";
            }
        } elseif ($from || $to) {
            $result->warnings[] = "$label changed environment binding";
        } else {
            $result->warnings[] = "$label value or expression changed";
        }
    }
}
