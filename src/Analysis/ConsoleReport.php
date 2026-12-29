<?php

namespace OM\MorphTrack\Analysis;

use OM\MorphTrack\Core\Git\Comparison;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

final class ConsoleReport
{
    private const COLORS = ['breaking' => 'red', 'warnings' => 'yellow', 'added' => 'green'];

    private const ACTIONS = [
        'files' => 'Update references to moved or deleted files.',
        'environment' => 'Check required keys and defaults in each deployment environment.',
        'configuration' => 'Check config consumers and refresh cached settings after deployment.',
        'dependencies' => 'Verify lock files and test a clean install on the target platform.',
        'queues' => 'Check pending payloads and worker timeouts before restarting workers.',
        'events' => 'Verify listener bindings and test consumers with the new payloads.',
        'scheduler' => 'Check run times, time zones and overlap locks on each scheduler host.',
        'database' => 'Rehearse migrations and verify recovery on a copy of production data.',
        'api' => 'Test existing clients against the changed endpoints and response codes.',
    ];

    public function write(OutputInterface $output, Comparison $comparison, AnalysisReport $report, bool $failed): void
    {
        $counts = array_fill_keys(array_keys(self::COLORS), 0);
        $groups = $clean = [];
        foreach ($report->results as $name => $result) {
            if (! $result->messages()) {
                $clean[] = "[$name]";
            }
            foreach (self::COLORS as $category => $color) {
                if ($result->$category) {
                    $groups[$category][$name] = $result->$category;
                    $counts[$category] += count($result->$category);
                }
            }
        }

        [$risk, $color] = match (true) {
            $counts['breaking'] > 0 => ['HIGH', 'red'],
            $counts['warnings'] > 0 => ['MEDIUM', 'yellow'],
            $counts['added'] > 0 => ['LOW', 'green'],
            default => ['NONE DETECTED', 'green'],
        };
        $formatter = new OutputFormatter($output->isDecorated());
        $label = static fn (string $text, string $color) => $formatter->format("<fg=$color;options=bold>$text</>");
        $safe = static fn (string $text) => preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]/u', ' ', $text) ?? '[invalid UTF-8]';

        $range = substr($comparison->base, 0, 8).' → '.substr($comparison->target, 0, 8);
        $lines = ['', $label('MorphTrack', 'cyan').'  '.$range.'  ·  Checks run  '.count($report->results)];
        $summary = [$label("RISK  $risk", $color)];
        foreach (self::COLORS as $category => $color) {
            $summary[] = $label($counts[$category].' '.($category === 'warnings' && $counts[$category] === 1 ? 'warning' : $category), $color);
        }
        $lines[] = implode('  │  ', $summary);
        if ($failed) {
            $lines[] = $label('Policy failed', 'red').'  ·  exit 2';
        }

        $actions = [];
        foreach (self::COLORS as $category => $color) {
            if (! $counts[$category]) {
                continue;
            }
            $lines[] = '';
            $lines[] = $label(strtoupper($category).'  ·  '.$counts[$category], $color);
            foreach ($groups[$category] as $name => $messages) {
                $lines[] = '  '.$safe("[$name]");
                foreach ($messages as $message) {
                    $lines[] = '    • '.$safe($message);
                }
                $actions[$name] = self::ACTIONS[$name] ?? 'Verify the reported changes with the owner of this check.';
            }
        }
        if ($actions) {
            $lines[] = '';
            $lines[] = $label('RECOMMENDATIONS', 'cyan');
            foreach ($actions as $name => $action) {
                $lines[] = '  '.$safe("[$name]").' '.$action;
            }
        } else {
            $lines[] = 'No changes detected within the supported checks.';
        }
        if ($clean) {
            $lines[] = '';
            $lines[] = $label('CLEAR', 'green').'  '.$safe(implode(' ', $clean)).' 0 findings';
        }
        // Only trusted labels are formatted. Findings can contain arbitrary Git paths and markup.
        $output->writeln($lines, OutputInterface::OUTPUT_RAW);
    }
}
