<?php

namespace OM\MorphTrack\Analysis\Analyzers;

use OM\MorphTrack\Analysis\AnalysisContext;
use OM\MorphTrack\Analysis\AnalysisResult;
use OM\MorphTrack\Analysis\Analyzer;

final class FilesAnalyzer implements Analyzer
{
    public function analyze(AnalysisContext $context): AnalysisResult
    {
        $notes = [];
        foreach ($context->changes() as $change) {
            ['status' => $status, 'path' => $path, 'previous' => $old] = $change;
            if ($status === 'D') {
                $notes[] = "Review deletion: $path";
            } elseif ($status === 'R') {
                $notes[] = "Review rename: $old -> $path";
            }
        }

        return new AnalysisResult(warnings: $notes);
    }
}
