<?php

namespace OM\MorphTrack\Analysis\Analyzers;

use InvalidArgumentException;
use JsonException;
use OM\MorphTrack\Analysis\AnalysisContext;
use OM\MorphTrack\Analysis\AnalysisResult;
use OM\MorphTrack\Analysis\Analyzer;
use OM\MorphTrack\Analysis\Dependencies\DependencyDiff;
use OM\MorphTrack\Analysis\Dependencies\DependencyFiles;

final class DependenciesAnalyzer implements Analyzer
{
    public function __construct(private DependencyFiles $files) {}

    public function analyze(AnalysisContext $context): AnalysisResult
    {
        $result = new AnalysisResult;
        $changes = $context->changes();
        $paths = array_merge(array_column($changes, 'path'), array_column($changes, 'previous'));
        $comparison = $context->comparison;
        $roots = [];
        foreach (DependencyFiles::MANIFESTS as $manifest => $lock) {
            if (! array_intersect([$manifest, $lock], $paths)) {
                continue;
            }
            $roots[0] ??= $comparison->rootFiles(true);
            $roots[1] ??= $comparison->rootFiles();
            $snapshots = [[], []];
            foreach ([$manifest, $lock] as $path) {
                foreach ($roots as $index => $entries) {
                    if (! in_array($path, $entries, true)) {
                        continue;
                    }
                    try {
                        $snapshots[$index][$path] = $this->files->parse($path, $comparison->read($path, $index === 0));
                    } catch (JsonException|InvalidArgumentException) {
                        $side = $index === 0 ? 'base' : 'target';
                        $result->warnings[] = "$path invalid or unsupported $side file, comparison incomplete";
                        // An unreadable file is not evidence that its packages disappeared.
                        unset($snapshots[0][$path], $snapshots[1][$path]);
                        break;
                    }
                }
            }
            (new DependencyDiff($manifest, $lock, $result))->compare(...$snapshots);
        }

        return $result;
    }
}
