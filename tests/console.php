<?php

use OM\MorphTrack\Analysis\AnalysisReport;
use OM\MorphTrack\Analysis\AnalysisResult;
use OM\MorphTrack\Analysis\ConsoleReport;
use OM\MorphTrack\Core\Git\Comparison;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

function consoleTests(CommandTester $combined, CommandTester $api, string $base): void
{
    $args = ['--from' => $base, '--spec' => 'api.json'];
    check($combined->execute($args) === 0, 'high risk alone does not fail');
    $plain = $combined->getDisplay();
    check(str_contains($plain, substr($base, 0, 8).' → '.substr(gitRun('rev-parse', 'HEAD'), 0, 8)), 'report range');
    check(str_contains($plain, 'RISK  HIGH  │  5 breaking  │  6 warnings  │  3 added'), 'combined counts');
    check(! str_contains($plain, "\033") && ! str_contains($plain, 'Policy failed'), 'plain report without policy');
    check(strpos($plain, 'BREAKING') < strpos($plain, 'WARNINGS') && strpos($plain, 'WARNINGS') < strpos($plain, 'ADDED')
        && strpos($plain, 'ADDED') < strpos($plain, 'RECOMMENDATIONS'), 'ordered severity groups');
    check(substr_count($plain, 'Test existing clients') === 1 && str_contains($plain, 'Rehearse migrations')
        && ! str_contains($plain, 'Verify listener bindings'), 'recommendations only once per affected analyzer');
    check($combined->execute($args + ['--fail-on-breaking' => true], ['decorated' => true]) === 2, 'decorated failure');
    $colored = $combined->getDisplay();
    foreach (['31' => 'RISK  HIGH', '33' => 'WARNINGS', '32' => 'ADDED', '36' => 'RECOMMENDATIONS'] as $code => $label) {
        check((bool) preg_match("/\033\\[[0-9;]*{$code}[0-9;]*m$label/", $colored), "colored $label");
    }
    check(str_contains($colored, 'Policy failed'), 'policy failure visible');
    $combined->execute($args + ['--json' => true], ['decorated' => true]);
    check(array_keys(json_decode($combined->getDisplay(), true, 512, JSON_THROW_ON_ERROR)) === ['base', 'target', 'results'], 'raw JSON in color mode');
    $combined->execute(['--from' => $base, '--only' => ['queues']]);
    check(str_contains($combined->getDisplay(), 'RISK  LOW') && ! str_contains($combined->getDisplay(), '[api]'), 'only additions');
    check($combined->execute(['--from' => $base, '--only' => ['files'], '--fail-on-warning' => true]) === 2
        && str_contains($combined->getDisplay(), 'RISK  MEDIUM'), 'warnings only');
    $api->execute(['spec' => 'api.json', '--from' => $base]);
    check(str_contains($api->getDisplay(), '4 breaking  │  1 warning  │  1 added')
        && str_contains($api->getDisplay(), 'Test existing clients'), 'API console report');
    $api->execute(['spec' => 'api.json', '--from' => 'HEAD']);
    check(str_contains($api->getDisplay(), 'NONE DETECTED') && ! str_contains($api->getDisplay(), 'RECOMMENDATIONS'), 'clean API report');

    $buffer = new BufferedOutput;
    $results = [];
    foreach (['configuration', 'events', 'scheduler'] as $name) {
        $results[$name] = new AnalysisResult(warnings: ['Review change']);
    }
    (new ConsoleReport)->write($buffer, new Comparison($base, 'HEAD'), new AnalysisReport($results), false);
    $advice = $buffer->fetch();
    foreach (['configuration' => 'Check config', 'events' => 'Verify listener', 'scheduler' => 'Check run times'] as $name => $prefix) {
        check(str_contains($advice, "[$name] $prefix"), "recommendation for $name");
    }
    foreach (['files' => 'Update references', 'environment' => 'Check required', 'dependencies' => 'Verify lock', 'queues' => 'Check pending'] as $name => $prefix) {
        check(str_contains($plain, "[$name] $prefix"), "recommendation for $name");
    }

    $report = new AnalysisReport(['custom' => new AnalysisResult(warnings: ["<error>path</error>\n\033[31m"])]);
    (new ConsoleReport)->write($buffer, new Comparison($base, 'HEAD'), $report, false);
    $custom = $buffer->fetch();
    check(str_contains($custom, '<error>path</error>  [31m') && ! str_contains($custom, "\033"), 'untrusted text stays literal');
    check(str_contains($custom, '[custom] Verify the reported changes'), 'custom analyzer fallback');
}
