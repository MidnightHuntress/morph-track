<?php

namespace OM\MorphTrack\Analysis;

use Illuminate\Console\Command;
use InvalidArgumentException;
use OM\MorphTrack\Core\Git\Comparison;
use Symfony\Component\Console\Output\OutputInterface;

final class AnalyzeCommand extends Command
{
    protected $signature = 'morph:analyze
        {--from=origin/main : Base Git ref}
        {--to=HEAD : Target Git ref}
        {--spec= : Tracked OpenAPI 3 file}
        {--only=* : Run a named analyzer (repeatable)}
        {--json : Print JSON}
        {--fail-on-breaking : Exit with code 2 for breaking changes}
        {--fail-on-warning : Exit with code 2 for warnings}';

    protected $description = 'Run configured MorphTrack analyzers on committed changes';

    public function handle(AnalysisRunner $runner): int
    {
        $format = $this->option('json') ? 'json' : config('morph_track_config.report.format');
        if (! in_array($format, ['text', 'json'], true)) {
            throw new InvalidArgumentException('Expected text or json for report.format.');
        }

        $comparison = new Comparison($this->option('from'), $this->option('to'));
        $spec = $this->option('spec') ?? config('morph_track_config.openapi_spec');
        $only = $this->option('only');
        if ($this->option('spec') !== null && ! $only && ! config('morph_track_config.analyzers.api')) {
            throw new InvalidArgumentException('The API analyzer is disabled.');
        }
        $report = $runner->run(new AnalysisContext($comparison, $spec), $only);
        if (! $report->results) {
            throw new InvalidArgumentException('No analyzers selected. Enable a check or provide --spec.');
        }

        $failed = $report->fails(
            $this->option('fail-on-breaking') || config('morph_track_config.checks.fail_on_breaking'),
            $this->option('fail-on-warning') || config('morph_track_config.checks.fail_on_warning'),
        );

        if ($format === 'json') {
            $output = json_encode([
                'base' => $comparison->base,
                'target' => $comparison->target,
                'results' => $report->results,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $this->output->writeln($output, OutputInterface::OUTPUT_RAW);
        } else {
            (new ConsoleReport)->write($this->output, $comparison, $report, $failed);
        }

        return $failed ? 2 : self::SUCCESS;
    }
}
