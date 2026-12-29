<?php

use OM\MorphTrack\Analysis\AnalysisResult;
use OM\MorphTrack\Analysis\Dependencies\DependencyDiff;
use OM\MorphTrack\Analysis\Dependencies\DependencyFiles;
use OM\MorphTrack\Analysis\Dependencies\Versions;
use Symfony\Component\Console\Tester\CommandTester;

function dependencyReport(array $base, array $target, bool $npm = false): AnalysisResult
{
    $files = new DependencyFiles;
    $manifest = $npm ? 'package.json' : 'composer.json';
    $lock = DependencyFiles::MANIFESTS[$manifest];
    $snapshots = [[], []];
    foreach ([$base, $target] as $index => $snapshot) {
        foreach ($snapshot as $key => $doc) {
            $path = $key === 0 ? $manifest : $lock;
            $snapshots[$index][$path] = $files->parse($path, json_encode((object) $doc, JSON_THROW_ON_ERROR));
        }
    }
    $result = new AnalysisResult;
    (new DependencyDiff($manifest, $lock, $result))->compare(...$snapshots);

    return $result;
}

function dependencyFinding(AnalysisResult $result, string $level, string $fragment): void
{
    check(str_contains(implode("\n", $result->$level), $fragment), "dependency $level $fragment");
}

function dependencyTests(): void
{
    foreach ([
        ['v1.0.0', '1.0.0', 'equivalent'],
        ['v1.0.1', '1.0.0', 'downgrade'],
        ['1.0.1', '1.0.2', 'patch update'],
        ['1.0.0', '1.2.0', 'minor update'],
        ['0.1.0', '0.2.0', 'pre-1.0 minor update'],
        ['1.0.0', '2.0.0', 'major update'],
        ['dev-main', 'dev-next', 'version changed'],
    ] as [$a, $b, $kind]) {
        check(Versions::change($a, $b) === $kind, "version $kind");
    }
    foreach ([
        ['^1.0', '^2.0', 'incompatible'],
        ['>=8.1', '>=8.3', 'narrowed'],
        ['^1.0', '^1.0 || ^2.0', 'widened'],
        ['1.0', '1.0.0', 'equivalent'],
        ['dev-main', '^1.0', 'changed'],
    ] as [$a, $b, $kind]) {
        check(Versions::constraint($a, $b, true) === $kind, "composer constraint $kind");
    }
    check(Versions::satisfies('1.2.3', 'workspace:*', false) === null, 'unsupported npm constraint is not guessed');
    check(Versions::satisfies('1.2.3', '^1.1.0', false) === true, 'npm stable caret');
    check(Versions::satisfies('1.0.0-beta', '^1.0.0', true) === null, 'prerelease requires review');

    $base = ['require' => ['php' => '>=8.1', 'acme/lib' => '^1.0', 'acme/old' => '*', 'acme/tool' => '*'],
        'require-dev' => ['acme/test' => '^1.0'], 'config' => ['platform' => ['php' => '8.2.0']]];
    $target = ['require' => ['php' => '>=8.3', 'ext-json' => '*', 'acme/lib' => '^2.0', 'acme/new' => '*'],
        'require-dev' => ['acme/tool' => '*', 'acme/test' => '^2.0'], 'config' => ['platform' => ['php' => '8.3.0']]];
    $oldLock = ['packages' => [
        ['name' => 'acme/lib', 'version' => 'v1.4.0'],
        ['name' => 'acme/sub', 'version' => '2.0.0'],
        ['name' => 'acme/old', 'version' => '1.0.0'],
        ['name' => 'acme/tool', 'version' => '1.0.0'],
        ['name' => 'acme/ref', 'version' => 'dev-main', 'source' => ['reference' => 'old']],
    ]];
    $newLock = ['packages' => [
        ['name' => 'acme/lib', 'version' => 'v2.0.0', 'require' => ['ext-curl' => '*', 'php' => '>=8.3']],
        ['name' => 'acme/sub', 'version' => '1.9.0'],
        ['name' => 'acme/new', 'version' => '1.0.0'],
        ['name' => 'acme/ref', 'version' => 'dev-main', 'source' => ['reference' => 'new']],
    ], 'packages-dev' => [['name' => 'acme/tool', 'version' => '1.0.0']]];
    $report = dependencyReport([$base, $oldLock], [$target, $newLock]);
    foreach (['removed runtime dependency acme/old', 'acme/tool moved runtime -> dev', 'php narrowed',
        'platform:php incompatible', 'acme/lib incompatible', 'direct production acme/lib major update'] as $message) {
        dependencyFinding($report, 'breaking', $message);
    }
    foreach (['acme/test incompatible', 'verify ext-curl', 'verify php', 'ext-json verify', 'acme/new floating',
        'transitive production acme/sub downgrade', 'reference or integrity changed', 'changed installation scope',
        'removed direct acme/old', 'no direct entry for acme/test'] as $message) {
        dependencyFinding($report, 'warnings', $message);
    }
    dependencyFinding($report, 'added', 'acme/new added runtime');
    dependencyFinding($report, 'added', 'direct production acme/new added');
    dependencyFinding(dependencyReport([$base], []), 'breaking', 'composer.json removed');
    dependencyFinding(dependencyReport([$base, $oldLock], [$base]), 'warnings', 'composer.lock removed');
    dependencyFinding(dependencyReport([$base], [$base, $oldLock]), 'added', 'composer.lock added');
    dependencyFinding(dependencyReport([$base, $oldLock], [$target, $oldLock]), 'warnings', 'without a matching');
    dependencyFinding(dependencyReport([$base, $oldLock], [$target, $oldLock]), 'breaking', 'outside declared constraint');
    $wrongPlatform = $target;
    $wrongPlatform['config']['platform']['php'] = '8.1.0';
    $platformReport = dependencyReport([$target, $newLock], [$wrongPlatform, $newLock]);
    dependencyFinding($platformReport, 'breaking', 'config.platform.php outside required PHP range');
    dependencyFinding($platformReport, 'breaking', 'acme/lib does not support config.platform.php');
    foreach ([
        ['1.2.3', '~1.1.0', false], ['1.1.9', '~1.1.0', true], ['1.2.3', '^1', true],
        ['0.1.1', '^0.0', false], ['0.4.0', '^0', true], ['2.9.5', '2', true],
        ['2.9.5', '2.8', false], ['20.1.0', '>=20', true], ['20.1.0', '>20', false],
        ['20.1.0', '<=20', true], ['2.0.0', '~1', false],
    ] as [$version, $constraint, $expected]) {
        check(Versions::satisfies($version, $constraint, false) === $expected, "npm $constraint against $version");
    }
    $runtime = ['require' => ['acme/tool' => '*']];
    dependencyFinding(dependencyReport([], [$runtime, $newLock]), 'breaking', 'only installed in dev');
    $virtual = ['require' => ['acme/virtual' => '*']];
    foreach (['replace', 'provide'] as $key) {
        $lock = ['packages' => [['name' => 'acme/real', 'version' => '1.0.0', $key => ['acme/virtual' => '*']]]];
        check(! dependencyReport([$virtual, $lock], [$virtual, $lock])->messages(), "composer $key");
    }
    $platform = ['require' => ['ext-curl' => '*'], 'config' => ['platform' => ['php' => '8.1.0', 'ext-curl' => false]]];
    $pinned = dependencyReport([], [$platform, $newLock]);
    dependencyFinding($pinned, 'breaking', 'acme/lib does not support config.platform.php');
    dependencyFinding($pinned, 'breaking', 'acme/lib does not support config.platform.ext-curl');
    dependencyFinding($pinned, 'breaking', 'required ext-curl disabled');
    $files = new DependencyFiles;
    foreach ([
        ['package-lock.json', '{"lockfileVersion":4}'],
        ['package-lock.json', '{"lockfileVersion":1,"dependencies":null}'],
        ['composer.json', '{"require":{"pkg":false}}'],
        ['composer.lock', '{"packages":[{"name":"vendor/tool"}]}'],
        ['composer.lock', '{"packages":[{"name":"a/b","version":"1"},{"name":"a/b","version":"2"}]}'],
    ] as [$file, $invalid]) {
        try {
            $files->parse($file, $invalid);
            throw new RuntimeException("Accepted invalid $file");
        } catch (InvalidArgumentException) {
            check(true, "reject malformed $file");
        }
    }
    $downgrade = dependencyReport([$runtime, ['packages' => [['name' => 'acme/tool', 'version' => '1.5.0']]]],
        [$runtime, ['packages' => [['name' => 'acme/tool', 'version' => '1.4.0']]]]);
    dependencyFinding($downgrade, 'breaking', 'acme/tool downgrade');
    $metadata = dependencyReport([$runtime + ['description' => 'old']], [$runtime + ['description' => 'new']]);
    check(! $metadata->messages(), 'ignore manifest metadata only');
    $secret = 'git+https://user:secret@private.example/pkg.git';
    $private = dependencyReport([], [['require' => ['acme/private' => $secret]]]);
    check(! str_contains(implode('', $private->messages()), 'secret'), 'private URLs omitted');

    $manifest = ['dependencies' => ['@team/lib' => '^1.0.0']];
    $root = ['dependencies' => ['@team/lib' => '^2.0.0'], 'engines' => ['node' => '>=20.0.0'],
        'peerDependencies' => ['react' => '^18.0.0'], 'optionalDependencies' => ['optional' => '^1.0.0']];
    $v1 = ['lockfileVersion' => 1, 'dependencies' => ['@team/lib' => ['version' => '1.2.0',
        'dependencies' => ['nested' => ['version' => '2.0.0']]]]];
    $v2 = ['lockfileVersion' => 2, 'packages' => ['' => $manifest,
        'node_modules/@team/lib' => ['version' => '1.2.0'],
        'node_modules/@team/lib/node_modules/nested' => ['version' => '2.0.0']]];
    check(! dependencyReport([$manifest, $v1], [$manifest, $v2], true)->messages(), 'npm v1 to v2 unchanged packages');
    $v3 = ['lockfileVersion' => 3, 'packages' => ['' => $root,
        'node_modules/@team/lib' => ['version' => '2.0.0'],
        'node_modules/@team/lib/node_modules/nested' => ['version' => '2.0.1'],
        'node_modules/nested' => ['version' => '1.0.0', 'dev' => true]]];
    $npm = dependencyReport([$manifest, $v2], [$root, $v3], true);
    dependencyFinding($npm, 'breaking', 'direct production @team/lib major');
    dependencyFinding($npm, 'warnings', 'transitive production @team/lib/node_modules/nested patch');
    dependencyFinding($npm, 'warnings', 'verify new peer requirement');
    dependencyFinding($npm, 'warnings', 'verify new engine requirement');
    dependencyFinding($npm, 'added', 'optional requirement');
    dependencyFinding($npm, 'added', 'transitive dev nested');
    dependencyFinding(dependencyReport([], [$root, $v2], true), 'warnings', 'root requirements differ');
    $link = $v2;
    $link['packages']['node_modules/@team/lib'] = ['link' => true];
    check(! dependencyReport([$manifest, $link], [$manifest, $link], true)->messages(), 'npm workspace links');
    $integrity = $v2;
    $integrity['packages']['node_modules/@team/lib']['integrity'] = 'changed';
    dependencyFinding(dependencyReport([$manifest, $v2], [$manifest, $integrity], true), 'warnings', 'integrity changed');
}

function dependencyGitTests(CommandTester $combined, CommandTester $command): void
{
    file_put_contents('composer.json', '{"require":{"demo/lib":"^1.0"}}');
    file_put_contents('composer.lock', '{"packages":[{"name":"demo/lib","version":"1.1.0"}]}');
    gitRun('add', 'composer.json', 'composer.lock');
    gitRun('commit', '-qm', 'dependency baseline');
    $args = ['--from' => gitRun('rev-parse', 'HEAD'), '--only' => ['dependencies'], '--json' => true];
    file_put_contents('composer.lock', '{"packages":[{"name":"demo/lib","version":"2.0.0"}]}');
    gitRun('commit', '-qm', 'locked update', '--', 'composer.lock');
    file_put_contents('composer.lock', 'broken local changes');
    check($combined->execute($args + ['--fail-on-breaking' => true]) === 2, 'lock-only breaking exit code');
    $result = json_decode($combined->getDisplay(), true, 512, JSON_THROW_ON_ERROR)['results']['dependencies'];
    check(str_contains(implode('', $result['breaking']), 'major update 1.1.0 -> 2.0.0'), 'lock uses committed versions');
    $command->execute(['--from' => $args['--from']]);
    check(str_contains($command->getDisplay(), 'major update'), 'release report includes versions');
    gitRun('commit', '-qm', 'invalid lock', '--', 'composer.lock');
    check($combined->execute($args + ['--fail-on-warning' => true]) === 2, 'invalid lock warning exit code');
    $result = json_decode($combined->getDisplay(), true, 512, JSON_THROW_ON_ERROR)['results']['dependencies'];
    check(! $result['breaking'] && str_contains(implode('', $result['warnings']), 'unsupported target file')
        && ! str_contains(implode('', $result['warnings']), 'removed'), 'no false removals for invalid lock');
}

dependencyTests();
