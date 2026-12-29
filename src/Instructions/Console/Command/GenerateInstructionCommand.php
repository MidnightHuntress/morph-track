<?php

namespace OM\MorphTrack\Instructions\Console\Command;

use Illuminate\Console\Command;
use OM\MorphTrack\Analysis\AnalysisContext;
use OM\MorphTrack\Analysis\AnalysisRunner;
use OM\MorphTrack\Core\Git\Comparison;
use OM\MorphTrack\Instructions\Services\GenerateInstructionService;
use Symfony\Component\Console\Output\OutputInterface;

class GenerateInstructionCommand extends Command
{
    protected $signature = 'generate:instructions
                            {--from=origin/main : Base Git ref}
                            {--to=HEAD : Target Git ref}
                            {--json : Print a machine-readable report}';

    protected $description = 'Generate release instructions from committed changes';

    public function handle(GenerateInstructionService $service, AnalysisRunner $runner): int
    {
        $comparison = new Comparison($this->option('from'), $this->option('to'));
        $context = new AnalysisContext($comparison);
        $changes = $context->changes();
        $review = $runner->run($context)->messages();

        $instructions = $service->getInstructions($service::paths($changes), $comparison, (bool) $review);
        $report = [
            'base' => $comparison->base,
            'target' => $comparison->target,
            'changes' => $changes,
            'instructions' => $instructions,
            'review' => $review,
        ];
        $this->output->writeln($this->option('json')
            ? json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
            : implode("\n", array_merge($instructions, $review)), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
