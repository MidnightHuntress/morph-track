<?php

namespace OM\MorphTrack\Analysis;

use OM\MorphTrack\Analysis\Configuration\ConfigurationScan;
use OM\MorphTrack\Core\Git\Comparison;

final class AnalysisContext
{
    private ?array $changes = null;

    private ?ConfigurationScan $configuration = null;

    public function configuration(): ConfigurationScan
    {
        return $this->configuration ??= new ConfigurationScan($this->comparison, $this->changes());
    }

    public function __construct(public Comparison $comparison, public ?string $spec = null) {}

    /** @return list<array{status:string,path:string,previous:?string}> */
    public function changes(): array
    {
        return $this->changes ??= $this->comparison->changes();
    }
}
