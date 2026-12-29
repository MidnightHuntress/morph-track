<?php

namespace OM\MorphTrack\Analysis;

interface Analyzer
{
    public function analyze(AnalysisContext $context): AnalysisResult;
}
