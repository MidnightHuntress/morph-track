<?php

namespace OM\MorphTrack\Analysis;

final class AnalysisResult
{
    /**
     * @param  list<string>  $warnings
     * @param  list<string>  $breaking
     * @param  list<string>  $added
     */
    public function __construct(
        public array $warnings = [],
        public array $breaking = [],
        public array $added = [],
    ) {}

    public function messages(): array
    {
        return array_merge($this->breaking, $this->warnings, $this->added);
    }
}
