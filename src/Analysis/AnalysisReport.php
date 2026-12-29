<?php

namespace OM\MorphTrack\Analysis;

final class AnalysisReport
{
    /** @param array<string, AnalysisResult> $results */
    public function __construct(public array $results) {}

    public function messages(): array
    {
        $notes = [];
        foreach ($this->results as $result) {
            array_push($notes, ...$result->messages());
        }

        return $notes;
    }

    public function fails(bool $breaking, bool $warnings): bool
    {
        foreach ($this->results as $result) {
            if (($breaking && $result->breaking) || ($warnings && $result->warnings)) {
                return true;
            }
        }

        return false;
    }
}
