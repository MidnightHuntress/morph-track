<?php

namespace OM\MorphTrack\Analysis\Analyzers;

use OM\MorphTrack\Analysis\AnalysisContext;
use OM\MorphTrack\Analysis\AnalysisResult;
use OM\MorphTrack\Analysis\Analyzer;
use OM\MorphTrack\Analysis\Configuration\ConfigurationScan;

final class EnvironmentAnalyzer implements Analyzer
{
    public function analyze(AnalysisContext $context): AnalysisResult
    {
        $scan = $context->configuration();
        $result = new AnalysisResult;
        $before = $scan->before?->entries ?? [];
        $after = $scan->after?->entries ?? [];
        $valid = $scan->before?->valid !== false && $scan->after?->valid !== false;
        if (! $valid) {
            $result->warnings[] = 'Invalid .env.example in '.($scan->before?->valid === false ? 'base' : 'target').', key comparison incomplete';
        } elseif (isset($scan->changed[ConfigurationScan::TEMPLATE])) {
            foreach ($scan->after?->duplicates ?? [] as $key => $_) {
                $result->warnings[] = "Duplicate environment key: $key";
            }
            foreach ($after as $key => $entry) {
                if (! isset($before[$key])) {
                    $result->added[] = "Configure environment key: $key";
                } elseif ($before[$key] !== $entry) {
                    $result->warnings[] = "Environment example changed: $key";
                }
            }
        }

        $used = [];
        foreach ($scan->files as $path => [$old, $new]) {
            if (! $new) {
                continue;
            }
            $config = str_starts_with($path, 'config/');
            if ($new->dynamicEnv && isset($scan->changed[$path])) {
                $result->warnings[] = "$path dynamic environment lookup needs review";
            }
            if ($new->parseFailed) {
                $result->warnings[] = "$path cannot inspect environment lookups";
            }
            foreach ($new->references as $key => $uses) {
                $requiredIndex = array_search(true, array_column($uses, 'required'), true);
                $line = $uses[$requiredIndex === false ? 0 : $requiredIndex]['line'];
                $prior = $old?->references[$key] ?? [];
                $required = $requiredIndex !== false;
                if (! isset($used[$key]) || $required) {
                    $used[$key] = ['location' => "$path:$line", 'required' => $required];
                }
                $previouslyRequired = in_array(true, array_column($prior, 'required'), true);
                $introduced = ! $old?->parseFailed && (! $prior || ($required && ! $previouslyRequired));
                if (! $config && count($uses) > count($prior)) {
                    $result->warnings[] = "$path:$line $key read outside config, check Laravel config caching";
                }
                if (! $valid || (! $introduced && ! isset($scan->changed[ConfigurationScan::TEMPLATE]))) {
                    continue;
                }
                if (! isset($after[$key]) && $introduced && ! isset($before[$key])) {
                    $message = "$path:$line $key missing from .env.example";
                    if ($required) {
                        $result->breaking[] = "$message and used without a non-null default";
                    } else {
                        $result->warnings[] = $message;
                    }
                } elseif ($required && ($after[$key]['empty'] ?? false)
                    && ($introduced || ! ($before[$key]['empty'] ?? false))) {
                    $result->warnings[] = "$path:$line $key has an empty example and no non-null default";
                }
            }
        }

        if ($valid) {
            foreach (array_diff_key($before, $after) as $key => $_) {
                if ($used[$key]['required'] ?? false) {
                    $result->breaking[] = "Removed environment key $key still referenced at {$used[$key]['location']}";
                } elseif (isset($used[$key])) {
                    $result->warnings[] = "Removed environment key $key falls back to a default at {$used[$key]['location']}";
                } else {
                    $result->warnings[] = "Review removed environment key: $key";
                }
            }
        }

        return $result;
    }
}
