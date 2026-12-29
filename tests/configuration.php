<?php

use OM\MorphTrack\Analysis\Configuration\EnvironmentTemplate;
use Symfony\Component\Console\Tester\CommandTester;

function configFinding(array $report, string $category, string $fragment): void
{
    check(str_contains(implode("\n", $report[$category]), $fragment), "$category $fragment");
}

function configCommit(string $message): string
{
    gitRun('add', '--', 'config', '.env.example', 'app/Settings.php');
    gitRun('commit', '-qm', $message);

    return gitRun('rev-parse', 'HEAD');
}

function configurationGitTests(CommandTester $combined, CommandTester $command): void
{
    $template = new EnvironmentTemplate(<<<'ENV'
# IGNORE=unused
export EXPORTED="a # b" # comment
MULTI="line one
IMPOSTOR=not_a_key"
EMPTY=
ZERO=0
REPEAT=first
REPEAT=second
ENV);
    check($template->valid && array_keys($template->entries) === ['EXPORTED', 'MULTI', 'EMPTY', 'ZERO', 'REPEAT'],
        'dotenv exports, quotes, inline comments and multiline values');
    check($template->entries['EMPTY']['empty'] && ! $template->entries['ZERO']['empty'], 'empty versus zero');
    check(isset($template->duplicates['REPEAT']), 'duplicate assignments');
    check((new EnvironmentTemplate("X=abc # old\n"))->entries === (new EnvironmentTemplate("X=\"abc\"\r\n"))->entries,
        'dotenv equivalent quoting and CRLF');
    check(! (new EnvironmentTemplate('X="unclosed'))->valid, 'invalid dotenv syntax');

    mkdir('config/sub', 0700, true);
    file_put_contents('.env.example', "KEEP=1\nROUTE_KEY=1\nREMOVED=1\nOPTIONAL=2\nUNUSED=3\nCHANGED=old-private\n");
    file_put_contents('config/stable.php', <<<'SRC'
<?php return ['used' => env('REMOVED'), 'optional' => env('OPTIONAL', false)];
SRC);
    file_put_contents('app/Settings.php', '<?php // env("COMMENT")');
    file_put_contents('config/sub/client.php', <<<'SRC'
<?php
return [
    'http' => [
        'timeout' => 30,
        'token' => env('OLD_TOKEN'),
        'host' => env('HOST', 'old-private'),
        'port' => env('PORT', 10),
        'cast' => (int) env('CAST', 10),
        'limit' => env('LIMIT', 100),
        'retry' => false,
        'enabled' => env('KEEP', false),
        'remove' => ['deep' => 1],
    ],
    'allow' => ['alpha', 'beta'],
    'fixed' => 'old-private',
];
SRC);
    file_put_contents('config/old.php', '<?php return ["mode" => "private-mode"];');
    file_put_contents('config/gone.php', '<?php return ["obsolete" => true];');
    file_put_contents('config/mixed.php', '<?php return ["static" => 3, "was" => false];');
    file_put_contents('config/reorder.php', '<?php return ["a" => 1, "b" => [1,2]];');
    mkdir('routes');
    file_put_contents('routes/web.php', '<?php $route = env("ROUTE_KEY");');
    gitRun('add', 'routes/web.php');
    $base = configCommit('configuration baseline');
    file_put_contents('.env.example', "KEEP=1\nCHANGED=new-private\nEMPTY=\nADDED=private-example\nADDED=private-duplicate\n");
    file_put_contents('config/sub/client.php', <<<'SRC'
<?php
use Illuminate\Support\Env as Settings;
file_put_contents('unexpected-config-execution', 'oops');
return [
    'http' => [
        'timeout' => '30',
        'token' => env('NEW_TOKEN'),
        'host' => env('HOST', 'new-private'),
        'port' => env('PORT', '10'),
        'cast' => (bool) env('CAST', 10),
        'limit' => env('LIMIT'),
        'retry' => true,
        'enabled' => false,
        'extra' => ['nested' => 1],
    ],
    'allow' => ['beta', 'alpha'],
    'fixed' => 'new-private',
    'optional' => env('MISSING_OPTIONAL', false),
    'zero' => env('ZERO_DEFAULT', 0),
    'explicit' => env('NO_DEFAULT', null),
    'empty' => Settings::get('EMPTY'),
    'named' => env(default: true, key: 'NAMED'),
    'dynamic' => env($unknown),
    'native' => getenv('NATIVE', true),
    'array' => $_ENV['ARRAY_ENV'],
    'fallback' => $_ENV['WITH_FALLBACK'] ?? 0,
    'coalesce' => env('COALESCE') ?? false,
    'string' => "env('NOT_A_LOOKUP')",
    // env('COMMENT')
];
SRC);
    file_put_contents('app/Settings.php', '<?php function settings() { return env("OUTSIDE", "private-outside"); }');
    gitRun('mv', 'config/old.php', 'config/renamed.php');
    gitRun('rm', 'config/gone.php');
    file_put_contents('config/mixed.php', '<?php return ["static" => "3", ...$dynamic];');
    file_put_contents('config/reorder.php', '<?php /* changed */ return ["b" => [1, 2], "a" => 1];');
    $target = configCommit('configuration changes');
    file_put_contents('config/sub/client.php', '<?php throw new Exception("uncommitted");');
    file_put_contents('.env.example', 'UNCOMMITTED=secret');
    file_put_contents('.env', 'LOCAL_PRIVATE=secret');
    $args = ['--from' => $base, '--only' => ['environment', 'configuration'], '--json' => true];
    check($combined->execute($args + ['--fail-on-breaking' => true]) === 2, 'configuration breaking exit');
    $json = $combined->getDisplay();
    $results = json_decode($json, true, 512, JSON_THROW_ON_ERROR)['results'];
    $env = $results['environment'];
    $config = $results['configuration'];
    configFinding($env, 'added', 'ADDED');
    foreach (['Duplicate environment key: ADDED', 'CHANGED', 'UNUSED', 'OPTIONAL falls back', 'EMPTY has an empty',
        'MISSING_OPTIONAL', 'ZERO_DEFAULT', 'NAMED', 'WITH_FALLBACK', 'COALESCE', 'OUTSIDE read outside config', 'dynamic environment lookup'] as $fragment) {
        configFinding($env, 'warnings', $fragment);
    }
    foreach (['REMOVED still referenced at config/stable.php', 'ROUTE_KEY still referenced at routes/web.php', 'NEW_TOKEN', 'LIMIT', 'NO_DEFAULT', 'NATIVE', 'ARRAY_ENV'] as $fragment) {
        configFinding($env, 'breaking', $fragment);
    }
    check(! str_contains(implode('', $env['breaking']), 'ZERO_DEFAULT'), 'zero counts as fallback');
    foreach (['sub.client.http.timeout changed type from int to string', 'sub.client.http.token environment binding changed',
        'sub.client.http.port changed default type', 'sub.client.http.cast changed type from int to bool',
        'sub.client.http.limit removed environment default', 'removed sub.client.http.remove',
        'removed configuration namespace old', 'removed configuration namespace gone'] as $fragment) {
        configFinding($config, 'breaking', $fragment);
    }
    configFinding($config, 'breaking', 'mixed.static changed type');
    check(! str_contains($json, 'mixed.was'), 'unresolved spread does not imply a removed key');
    check(! str_contains($json, 'reorder.php'), 'map order, whitespace and comments are ignored');
    check(! str_contains(implode('', $config['breaking']), 'remove.deep'), 'one finding per removed subtree');
    foreach (['http.host environment default', 'http.retry value', 'http.enabled changed environment binding', 'allow value', 'fixed value'] as $fragment) {
        configFinding($config, 'warnings', $fragment);
    }
    configFinding($config, 'added', 'sub.client.http.extra.nested');
    configFinding($config, 'added', 'added configuration namespace renamed');
    check(! is_file('unexpected-config-execution'), 'configuration source never executed');
    check($combined->execute(['--from' => $base, '--only' => ['configuration']]) === 0, 'independent configuration selection');
    $text = $combined->getDisplay();
    check(str_contains($text, 'sub.client.http') && ! str_contains($text, '[environment]'), 'configuration text output');
    $command->execute(['--from' => $base, '--json' => true]);
    $release = $command->getDisplay();
    check(str_contains($release, 'sub.client.http.timeout') && str_contains($release, 'REMOVED still referenced'), 'release review integration');
    foreach (['old-private', 'new-private', 'private-duplicate', 'private-example', 'private-mode', 'private-outside',
        'uncommitted', 'UNCOMMITTED', 'LOCAL_PRIVATE', 'NOT_A_LOOKUP', 'COMMENT'] as $secret) {
        check(! str_contains($json.$release.$text, $secret), 'values and non-lookups omitted: '.$secret);
    }
    check($combined->execute(['--from' => $target, '--only' => ['configuration', 'environment'], '--fail-on-warning' => true]) === 0,
        'empty comparison ignores local files');

    file_put_contents('.env.example', 'BROKEN="private-malformed');
    file_put_contents('config/sub/client.php', '<?php return ["private-syntax" => ];');
    file_put_contents('config/duplicate.php', '<?php return ["key" => true, "key" => false];');
    file_put_contents('config/dynamic.php', '<?php return [$key => 1, ...$extras];');
    file_put_contents('config/expression.php', '<?php return array_merge([], $extras);');
    configCommit('invalid settings');
    $args['--from'] = $target;
    check($combined->execute($args + ['--fail-on-warning' => true]) === 2, 'configuration warning exit');
    $output = $combined->getDisplay();
    $bad = json_decode($output, true, 512, JSON_THROW_ON_ERROR)['results'];
    configFinding($bad['environment'], 'warnings', 'Invalid .env.example in target');
    foreach (['Cannot parse PHP', 'Duplicate configuration key', 'Dynamic or non-string', 'Cannot statically resolve'] as $fragment) {
        configFinding($bad['configuration'], 'warnings', $fragment);
    }
    check(! $bad['configuration']['breaking'] && ! $bad['environment']['breaking'], 'malformed files do not imply removals');
    check(! str_contains($output, 'private-'), 'malformed input never echoed');
    check($combined->execute(['--from' => $base, '--to' => $target, '--only' => ['environment'], '--fail-on-breaking' => true]) === 2,
        'explicit historical target independent of HEAD');
}
