<?php

namespace OM\MorphTrack\Analysis\Analyzers;

use OM\MorphTrack\Analysis\AnalysisContext;
use OM\MorphTrack\Analysis\AnalysisResult;
use OM\MorphTrack\Analysis\Analyzer;
use OM\MorphTrack\Analysis\Database\MigrationHistory;
use OM\MorphTrack\Analysis\Database\MigrationParser;
use OM\MorphTrack\Analysis\Database\MigrationReview;
use PhpParser\Error;

final class DatabaseAnalyzer implements Analyzer
{
    public function __construct(private MigrationParser $parser, private MigrationHistory $history) {}

    public function analyze(AnalysisContext $context): AnalysisResult
    {
        $result = new AnalysisResult;
        $changed = [];
        foreach ($context->changes() as $change) {
            ['status' => $status, 'path' => $path, 'previous' => $previous] = $change;
            if ($previous && $this->migration($previous)) {
                $result->warnings[] = "Renamed migration $previous -> $path may run twice";
            }
            if (! $this->migration($path)) {
                continue;
            }
            if ($status === 'D') {
                $result->warnings[] = "Deleted migration $path may prevent rollback or fresh installs";

                continue;
            }
            if ($status === 'M') {
                $result->warnings[] = "Changed migration $path may already have run";
            }
            $changed[$path] = true;
        }

        if (! $changed) {
            return $result;
        }

        $review = new MigrationReview;
        foreach ($this->history->sources($context->comparison->target) as $path => $source) {
            $report = isset($changed[$path]) ? $result : null;
            unset($changed[$path]);
            try {
                $review->inspect($path, $this->parser->operations($source), $report);
            } catch (Error $error) {
                if ($report) {
                    $result->warnings[] = "$path:".$error->getStartLine().' Cannot parse migration, verify schema manually';
                } else {
                    // An unreadable migration may have changed any previously inferred column.
                    $review = new MigrationReview;
                }
            }
        }
        foreach ($changed as $path => $_) {
            $result->warnings[] = "Cannot inspect migration $path";
        }

        return $result;
    }

    private function migration(string $path): bool
    {
        return str_starts_with($path, 'database/migrations/') && str_ends_with($path, '.php');
    }
}
