<?php

namespace OM\MorphTrack\Endpoints\Console\Command;

use Illuminate\Console\Command;
use OM\MorphTrack\Analysis\AnalysisContext;
use OM\MorphTrack\Analysis\AnalysisRunner;
use OM\MorphTrack\Analysis\ConsoleReport;
use OM\MorphTrack\Core\Git\Comparison;
use Symfony\Component\Console\Output\OutputInterface;

final class CheckApiCommand extends Command
{
    protected $signature = 'morph:check {spec : Tracked OpenAPI 3 JSON or YAML file}
        {--from=origin/main} {--to=HEAD} {--json} {--fail-on-breaking} {--fail-on-warning}';

    protected $description = 'Compare committed OpenAPI snapshots for potential breaking changes';

    public function handle(AnalysisRunner $runner): int
    {
        $comparison = new Comparison($this->option('from'), $this->option('to'));
        $path = $this->argument('spec');
        $analysis = $runner->run(new AnalysisContext($comparison, $path), ['api']);
        $result = $analysis->results['api'];
        $report = ['breaking' => $result->breaking, 'added' => $result->added, 'warnings' => $result->warnings];
        $failed = $analysis->fails(
            $this->option('fail-on-breaking') || config('morph_track_config.checks.fail_on_breaking'),
            $this->option('fail-on-warning') || config('morph_track_config.checks.fail_on_warning'),
        );

        if ($this->option('json')) {
            $output = json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $this->output->writeln($output, OutputInterface::OUTPUT_RAW);
        } else {
            (new ConsoleReport)->write($this->output, $comparison, $analysis, $failed);
        }

        return $failed ? 2 : self::SUCCESS;
    }
}
