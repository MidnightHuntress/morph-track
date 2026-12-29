<?php

namespace OM\MorphTrack\Analysis\Analyzers;

use InvalidArgumentException;
use OM\MorphTrack\Analysis\AnalysisContext;
use OM\MorphTrack\Analysis\AnalysisResult;
use OM\MorphTrack\Analysis\Analyzer;
use OM\MorphTrack\Endpoints\Services\OpenApiDiff;

final class ApiAnalyzer implements Analyzer
{
    public function __construct(private OpenApiDiff $diff) {}

    public function analyze(AnalysisContext $context): AnalysisResult
    {
        $path = $context->spec ?? throw new InvalidArgumentException('Provide an OpenAPI path with --spec.');
        $comparison = $context->comparison;
        $report = $this->diff->compare($comparison->read($path, true), $comparison->read($path));

        return new AnalysisResult(warnings: $report['warnings'], breaking: $report['breaking'], added: $report['added']);
    }
}
