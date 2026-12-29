<?php

use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;
use OM\MorphTrack\Analysis\AnalysisContext;
use OM\MorphTrack\Analysis\AnalysisResult;
use OM\MorphTrack\Analysis\Analyzer;
use OM\MorphTrack\Analysis\AnalyzeCommand;
use OM\MorphTrack\AnalyzeEndpointServiceProvider;
use OM\MorphTrack\Core\Git\Comparison;
use OM\MorphTrack\Endpoints\Console\Command\CheckApiCommand;
use OM\MorphTrack\Endpoints\Services\OpenApiDiff;
use OM\MorphTrack\Instructions\Console\Command\GenerateInstructionCommand;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

require dirname(__DIR__).'/vendor/autoload.php';

final class FixtureAnalyzer implements Analyzer
{
    public function __construct(private Illuminate\Contracts\Config\Repository $config) {}

    public function analyze(AnalysisContext $context): AnalysisResult
    {
        return new AnalysisResult(added: [$this->config->get('fixture').count($context->changes())]);
    }
}

function rejects(callable $operation, string $fragment): void
{
    try {
        $operation();
    } catch (InvalidArgumentException $error) {
        check(str_contains($error->getMessage(), $fragment), $fragment);

        return;
    }

    throw new RuntimeException("Expected error containing $fragment");
}

function check(bool $result, string $message): void
{
    if (! $result) {
        throw new RuntimeException($message);
    }
    echo "PASS $message\n";
}

function gitRun(string ...$args): string
{
    return trim((new Process(['git', ...$args]))->mustRun()->getOutput());
}

require __DIR__.'/console.php';
require __DIR__.'/openapi.php';
require __DIR__.'/database.php';
require __DIR__.'/dependencies.php';
require __DIR__.'/configuration.php';
require __DIR__.'/runtime.php';

$fs = new Filesystem;
$cwd = getcwd();
$dir = sys_get_temp_dir().'/morph-test-'.bin2hex(random_bytes(8));
mkdir($dir, 0700);
chdir($dir);

try {
    $app = new Application($dir);
    Facade::setFacadeApplication($app);
    $app->instance('config', new Repository([
        'endpoints' => ['pretty_print' => [], 'route_pipelines' => [], 'working_dir' => '/legacy', 'field_change_locale' => 'fr'],
        'morph_track_config' => ['field_change_locale' => 'en', 'checks' => ['fail_on_warning' => false]],
    ]));
    $loader = new FileLoader($fs, dirname(__DIR__).'/resources/lang');
    $app->instance('translator', new Translator($loader, 'en'));
    (new AnalyzeEndpointServiceProvider($app))->register();
    check(config('morph_track_config.working_dir') === '/legacy'
        && config('morph_track_config.field_change_locale') === 'en'
        && config('morph_track_config.checks.fail_on_breaking') === false, 'legacy config, precedence and partial defaults');
    $generate = new GenerateInstructionCommand;
    $generate->setLaravel($app);
    $command = new CommandTester($generate);

    gitRun('init', '-q');
    gitRun('config', 'user.name', 'Fixture');
    gitRun('config', 'user.email', 'fixture@example.invalid');
    gitRun('config', 'commit.gpgsign', 'false');
    mkdir('database/seeders', 0700, true);
    file_put_contents('database/seeders/Removed.php', 'removed');
    file_put_contents('old file', 'rename me');
    file_put_contents('.env.example', "OLD=hidden\nSAME=1\n");
    $spec = ['openapi' => '3.0.3', 'paths' => [
        '/old' => ['get' => ['responses' => []]],
        '/users' => ['post' => [
            'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/User']]]],
            'responses' => [200 => ['content' => ['application/json' => ['schema' => ['properties' => ['id' => ['type' => 'integer']]]]]]],
        ]],
    ], 'components' => ['schemas' => ['User' => ['properties' => ['id' => ['type' => 'integer']]]]]];
    file_put_contents('api.json', json_encode($spec));
    gitRun('add', '.');
    gitRun('commit', '-qm', 'before');
    $base = gitRun('rev-parse', 'HEAD');
    gitRun('rm', 'database/seeders/Removed.php');
    gitRun('mv', 'old file', 'new file');
    mkdir('app/Console/Commands', 0700, true);
    file_put_contents('app/Console/Commands/Demo.php', 'protected $signature = "demo:run";');
    file_put_contents('.env.example', "NEW=secret_value\nSAME=2\n");
    mkdir('database/migrations', 0700, true);
    file_put_contents('database/migrations/up.php', '<?php Schema::drop("items");');
    unset($spec['paths']['/old']);
    $spec['paths']['/new'] = ['get' => ['responses' => []]];
    $spec['paths']['/users']['post']['responses'] = [204 => []];
    $spec['components']['schemas']['User']['required'] = ['id'];
    $spec['components']['schemas']['User']['properties']['id']['type'] = 'string';
    file_put_contents('api.json', json_encode($spec));
    gitRun('add', '.');
    mkdir('app/Jobs', 0700, true);
    file_put_contents('app/Jobs/Publish.php', '<?php namespace App\\Jobs; class Publish { public function handle() {} }');
    file_put_contents('composer.json', '{}');
    gitRun('add', '.');
    gitRun('commit', '-qm', 'after');
    file_put_contents('app/Console/Commands/Demo.php', 'uncommitted');
    $options = ['--from' => $base, '--to' => 'HEAD', '--json' => true];
    check($command->execute($options) === 0, 'generate release report');
    $json = $command->getDisplay();
    $report = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    $review = implode("\n", $report['review']);
    check(str_contains($review, 'old file -> new file'), 'rename with spaces');
    check(str_contains($review, 'Removed.php') && ! str_contains($json, 'db:seed'), 'deleted seeder excluded');
    check(str_contains($json, 'demo:run') && ! str_contains($json, 'uncommitted'), 'target snapshot');
    check(str_contains($review, 'NEW') && str_contains($review, 'OLD') && ! str_contains($json, 'secret_value'), 'environment names only');
    check(str_contains($review, 'destructive'), 'migration warning');
    check($command->execute(['--from' => 'HEAD']) === 0, 'empty comparison succeeds');
    try {
        new Comparison('unknown-branch', 'HEAD');
        throw new RuntimeException('Invalid ref accepted');
    } catch (ProcessFailedException) {
        check(true, 'invalid ref fails');
    }

    $api = new CheckApiCommand;
    $api->setLaravel($app);
    $tester = new CommandTester($api);
    $options['spec'] = 'api.json';
    check($tester->execute($options) === 0, 'report mode');
    check($tester->execute($options + ['--fail-on-breaking' => true]) === 2, 'breaking exit code');
    $report = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
    check(count($report['breaking']) === 4 && $report['added'] === ['GET /new'], 'OpenAPI local refs, removed route, required field, type, response and additions');
    $yaml = "openapi: 3.0.0\npaths: {}\n";
    check((new OpenApiDiff)->compare($yaml, $yaml)['breaking'] === [], 'unchanged YAML');
    file_put_contents('.env.example', "ONLY_KEY=not_for_output\n");
    gitRun('commit', '-qm', 'environment only', '--', '.env.example');
    check($command->execute(['--from' => 'HEAD~1']) === 0
        && str_contains($command->getDisplay(), 'ONLY_KEY')
        && ! str_contains($command->getDisplay(), 'Nothing to do')
        && ! str_contains($command->getDisplay(), 'not_for_output'), 'review-only output');

    $options['--from'] = 'HEAD~1';
    check($tester->execute($options + ['--fail-on-breaking' => true]) === 0, 'compatible exit code');
    try {
        (new OpenApiDiff)->compare($yaml, "openapi: 3.0.0\npaths:\n  /bad:\n    \$ref: '#/missing'\n");
        throw new RuntimeException('Missing reference accepted');
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), 'Missing reference:'), 'invalid local reference');
    }

    $analyze = new AnalyzeCommand;
    $analyze->setLaravel($app);
    $combined = new CommandTester($analyze);
    $args = ['--from' => $base, '--json' => true];
    check($combined->execute($args) === 0, 'combined report succeeds');
    $data = json_decode($combined->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
    check($data['base'] === $base && $data['target'] === gitRun('rev-parse', 'HEAD')
        && array_keys($data['results']) === ['files', 'environment', 'configuration', 'dependencies', 'queues', 'events', 'scheduler', 'database']
        && count($data['results']['dependencies']['warnings']) === 1
        && count($data['results']['queues']['added']) === 1, 'default analyzers and revisions');
    check($combined->execute($args + ['--spec' => 'api.json', '--fail-on-breaking' => true]) === 2,
        'combined breaking policy');
    check($combined->execute($args + ['--only' => ['environment', 'files'], '--fail-on-warning' => true]) === 2
        && count(json_decode($combined->getDisplay(), true)['results']) === 2, 'repeatable selection and warning policy');
    check($combined->execute(['--from' => 'HEAD', '--only' => ['files']]) === 0
        && str_contains($combined->getDisplay(), '[files] 0 findings'), 'empty text report');
    rejects(fn () => $combined->execute($args + ['--only' => ['typo']]), 'Unknown or disabled analyzer: typo');
    rejects(fn () => $combined->execute($args + ['--only' => ['api']]), 'Provide an OpenAPI path');

    consoleTests($combined, $tester, $base);
    $warningBase = gitRun('rev-parse', 'HEAD');
    $spec['paths']['/users']['post']['responses'][429] = ['description' => 'Rate limited'];
    file_put_contents('api.json', json_encode($spec));
    gitRun('commit', '-qm', 'warning only', '--', 'api.json');
    $warningArgs = ['--from' => $warningBase, '--json' => true];
    check($tester->execute($warningArgs + ['spec' => 'api.json', '--fail-on-breaking' => true]) === 0
        && count(json_decode($tester->getDisplay(), true)['warnings']) === 1, 'warning does not trigger breaking policy');
    check($tester->execute($warningArgs + ['spec' => 'api.json', '--fail-on-warning' => true]) === 2, 'check warning policy');
    check($combined->execute($warningArgs + ['--spec' => 'api.json', '--fail-on-warning' => true]) === 2
        && count(json_decode($combined->getDisplay(), true)['results']['api']['warnings']) === 1, 'analyze warning policy');
    config(['morph_track_config.checks.fail_on_warning' => true]);
    check($tester->execute(['spec' => 'api.json', '--from' => $warningBase]) === 2
        && str_contains($tester->getDisplay(), 'added HTTP 429'), 'configured warning policy and text');
    config(['morph_track_config.checks.fail_on_warning' => false]);

    databaseGitTests($combined);
    dependencyGitTests($combined, $command);
    configurationGitTests($combined, $command);
    runtimeGitTests($combined, $command);
    dispatchGitTests($combined);
    runtimePolicyTests($combined);
    dynamicWorkerTests($combined);

    config([
        'fixture' => 'count-',
        'morph_track_config.analyzers.fixture' => FixtureAnalyzer::class,
        'morph_track_config.analyzers.environment' => false,
        'morph_track_config.report.format' => 'json',
        'morph_track_config.openapi_spec' => 'api.json',
        'morph_track_config.checks.fail_on_breaking' => true,
    ]);
    check($combined->execute(['--from' => $base]) === 2, 'configured spec and failure policy');
    $results = json_decode($combined->getDisplay(), true, 512, JSON_THROW_ON_ERROR)['results'];
    check(! isset($results['environment']) && $results['fixture']['added'] === ['count-'.count((new Comparison($base, 'HEAD'))->changes())],
        'disabled analyzer and custom analyzer with dependency injection');
    $command->execute($args);
    check(! str_contains($command->getDisplay(), 'ONLY_KEY') && str_contains($command->getDisplay(), 'count-'),
        'release command honors analyzer configuration');
    config(['morph_track_config.analyzers.api' => false]);
    rejects(fn () => $tester->execute($options), 'Unknown or disabled analyzer: api');
    config(['morph_track_config.analyzers.bad' => stdClass::class]);
    rejects(fn () => $combined->execute($args), "Analyzer 'bad' must implement");
} finally {
    chdir($cwd);
    $fs->deleteDirectory($dir);
}
