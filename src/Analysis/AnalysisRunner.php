<?php

namespace OM\MorphTrack\Analysis;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

final class AnalysisRunner
{
    public function __construct(private Container $container, private Repository $config) {}

    /** @param list<string> $only */
    public function run(AnalysisContext $context, array $only = []): AnalysisReport
    {
        $analyzers = $this->config->get('morph_track_config.analyzers');
        if (! is_array($analyzers)) {
            throw new InvalidArgumentException('Expected an analyzers map in morph_track_config.');
        }

        foreach ($only as $name) {
            if (! isset($analyzers[$name]) || $analyzers[$name] === false) {
                throw new InvalidArgumentException("Unknown or disabled analyzer: $name");
            }
        }

        $results = [];
        foreach ($analyzers as $name => $class) {
            if ($class === false || ($only && ! in_array($name, $only, true))) {
                continue;
            }
            if ($name === 'api' && $context->spec === null && ! $only) {
                continue;
            }
            if (! is_string($name) || ! is_string($class) || ! is_a($class, Analyzer::class, true)) {
                throw new InvalidArgumentException("Analyzer '$name' must implement ".Analyzer::class.' or be false.');
            }
            $results[$name] = $this->container->make($class)->analyze($context);
        }

        return new AnalysisReport($results);
    }
}
