<?php

use OM\MorphTrack\Analysis\Analyzers\SchedulerAnalyzer;
use Symfony\Component\Console\Tester\CommandTester;

function runtimeCheck(array $report, string $level, string $fragment): void
{
    check(str_contains(implode("\n", $report[$level]), $fragment), "$level $fragment");
}

function runtimeCommit(string $name, array $files): string
{
    foreach ($files as $path => $source) {
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        if ($source === null) {
            gitRun('rm', '-q', $path);
        } else {
            file_put_contents($path, "<?php\n".$source);
            gitRun('add', '--', $path);
        }
    }
    gitRun('commit', '-qm', $name);

    return gitRun('rev-parse', 'HEAD');
}

function runtimeGitTests(CommandTester $combined, CommandTester $command): void
{
    $job = <<<'SRC'
namespace App\Jobs;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldBeUnique;
final class Ship implements ShouldQueue, ShouldBeUnique {
    public $timeout = 60, $tries = 3;
    public $afterCommit = true;
    public string $tracking;
    public function __construct(public int $id) {
        $this->onQueue('shipping')->onConnection('redis');
        $this->delay(10);
        $this->backoff = 5;
    }
    public function handle(): void { runOld(); }
    public function retryUntil() { return now()->addMinutes(5); }
    public function middleware() { return [new RateLimit]; }
    public function uniqueId() { return $this->id; }
    public function failed() { logOld(); }
}
SRC;
    $event = <<<'SRC'
namespace App\Events;
final class Shipped implements ShouldBroadcast, ShouldDispatchAfterCommit {
    public function __construct(public int $id) {}
    public function broadcastOn() { return ['orders']; }
    public function broadcastWith() { return ['id' => $this->id]; }
    public function broadcastAs() { return 'shipped'; }
}
SRC;
    $listener = <<<'SRC'
namespace App\Listeners;
use App\Events\Shipped;
class Notify implements ShouldQueue {
    public function handle(Shipped|Refunded $event): void { notify(); }
    public function viaQueue() { return 'old'; }
}
SRC;
    $provider = <<<'SRC'
namespace App\Providers;
use App\Events\Shipped;
use App\Listeners\Notify;
use Illuminate\Support\Facades\Event as Bus;
class EventServiceProvider {
    protected $listen = [Shipped::class => [Notify::class, Audit::class]];
    protected $subscribe = [OrderSubscriber::class];
    public function boot() {
        Bus::listen('orders.created', Notify::class);
        Bus::listen(['orders.changed', 'orders.paid'], Audit::class);
        Bus::listen(function (Shipped $event) { oldCallback(); });
        Bus::subscribe(Billing::class);
    }
}
SRC;
    $schedule = <<<'SRC'
use Illuminate\Support\Facades\Schedule as Timer;
use App\Jobs\Ship;
Timer::command('billing:run --secret=private-flag')->dailyAt('07:00')->timezone('UTC')
    ->withoutOverlapping(60)->onOneServer()->runInBackground()->environments(['prod']);
Timer::job(new Ship(123), 'shipping')->cron('0 * * * *')->when(fn () => true);
Timer::call(fn () => oldCall())->everyMinute()->name('private-callback');
Timer::exec('private-script --secret')->hourly();
Timer::command('old:command')->weekly();
Timer::daily()->onOneServer()->group(function () { Timer::command('group:run'); });
SRC;
    $kernel = <<<'SRC'
namespace App\Console;
use Illuminate\Console\Scheduling\Schedule;
class Kernel {
    public function schedule(Schedule $tasks) {
        $tasks->command('queue:retry')->everyFiveMinutes()->withoutOverlapping(5);
    }
}
SRC;
    $old = runtimeCommit('runtime baseline', [
        'app/Jobs/Ship.php' => $job,
        'app/Jobs/Deleted.php' => 'namespace App\Jobs; class Deleted {}',
        'app/Events/Shipped.php' => $event,
        'app/Events/Removed.php' => 'namespace App\Events; class Removed {}',
        'app/Listeners/Notify.php' => $listener,
        'app/Listeners/Removed.php' => 'namespace App\Listeners; class Removed {}',
        'app/Providers/EventServiceProvider.php' => $provider,
        'routes/console.php' => $schedule,
        'app/Console/Kernel.php' => $kernel,
        'config/queue.php' => 'return ["default" => "redis", "connections" => ["redis" => ["retry_after" => 90], "old" => ["driver" => "sync"]]];',
        'config/horizon.php' => 'return ["defaults" => ["workers" => ["maxProcesses" => 2, "balance" => "auto"]]];',
    ]);
    $new = runtimeCommit('runtime changes', [
        'app/Jobs/Ship.php' => strtr($job, [
            ', ShouldBeUnique' => '', '60' => '80', 'tries = 3' => 'tries = 5', 'public $afterCommit = true;' => '',
            'public int $id' => 'public string $id, public $extra = null', 'public string $tracking;' => '',
            "'shipping'" => "'private-queue'", "'redis'" => "'private-connection'", 'delay(10)' => 'delay(15)',
            'backoff = 5' => 'backoff = 10', 'runOld' => 'runNew', 'addMinutes(5)' => 'addMinutes(9)',
            'new RateLimit' => 'new NewLimit', 'return $this->id;' => 'return "new";', 'logOld' => 'logNew',
        ]),
        'app/Jobs/Deleted.php' => null,
        'app/Jobs/Added.php' => 'namespace App\Jobs; class Added { public function handle() {} }',
        'app/Events/Shipped.php' => strtr($event, [
            ' implements ShouldBroadcast, ShouldDispatchAfterCommit' => '', 'int $id' => 'string $id',
            "'orders'" => "'private-channel'", "'shipped'" => "'new-name'", "'id' =>" => "'new' =>",
        ]),
        'app/Events/Removed.php' => null,
        'app/Events/Added.php' => 'namespace App\Events; class Added {}',
        'app/Listeners/Notify.php' => strtr($listener, [' implements ShouldQueue' => '', '|Refunded' => '', 'notify()' => 'changed()']),
        'app/Listeners/Removed.php' => null,
        'app/Listeners/Added.php' => 'namespace App\Listeners; class Added { public function __invoke(Shipped $event) {} }',
        'app/Providers/EventServiceProvider.php' => strtr($provider, [
            ', Audit::class]' => ', Archive::class]', 'OrderSubscriber' => 'NewSubscriber', "'orders.created'" => "'orders.updated'",
            "'orders.paid'" => "'orders.failed'", 'oldCallback' => 'newCallback', 'Billing::class' => 'Refunds::class',
        ]),
        'routes/console.php' => strtr($schedule, [
            'private-flag' => 'private-token', '07:00' => '08:00', 'UTC' => 'Europe/Paris',
            '->withoutOverlapping(60)->onOneServer()' => '', '->runInBackground()' => '', "'prod'" => "'dev'",
            '0 * * * *' => '10 * * * *', 'true' => 'false', 'oldCall' => 'newCall',
            'private-script' => 'private-new', 'old:command' => 'new:command', 'daily()->onOneServer()' => 'weekly()',
        ]),
        'app/Console/Kernel.php' => strtr($kernel, ['everyFiveMinutes' => 'everyTenMinutes', 'Overlapping(5)' => 'Overlapping(10)']),
        'config/queue.php' => 'return ["default" => "database", "connections" => ["redis" => ["retry_after" => 110]]];',
        'config/horizon.php' => 'return ["defaults" => ["workers" => ["maxProcesses" => 4, "balance" => "simple"]]];',
    ]);

    $args = ['--from' => $old, '--only' => ['queues', 'events', 'scheduler'], '--json' => true];
    check($combined->execute($args + ['--fail-on-breaking' => true]) === 2, 'runtime breaking exit code');
    $json = $combined->getDisplay();
    $results = json_decode($json, true, 512, JSON_THROW_ON_ERROR)['results'];
    $queues = $results['queues'];
    foreach (['payload id changed', 'payload tracking removed', 'constructor contract changed', 'ShouldBeUnique removed',
        'afterCommit removed', 'job App\Jobs\Deleted removed', 'connections.old removed'] as $fragment) {
        runtimeCheck($queues, 'breaking', $fragment);
    }
    foreach (['timeout changed', 'tries changed', 'onQueue calls changed', 'onConnection calls changed', 'delay calls changed',
        'backoff assignments changed', 'handle changed', 'middleware changed', 'retryUntil changed', 'uniqueId changed',
        'failed changed', 'payload extra added', 'default changed', 'redis.retry_after changed', 'workers.maxProcesses changed',
        'workers.balance changed'] as $fragment) {
        runtimeCheck($queues, 'warnings', $fragment);
    }
    runtimeCheck($queues, 'added', 'job App\Jobs\Added added');
    $events = $results['events'];
    foreach (['payload id changed', 'ShouldBroadcast removed', 'ShouldDispatchAfterCommit removed', 'event App\Events\Removed removed',
        'listener App\Listeners\Removed removed', 'listener event types changed', 'ShouldQueue removed',
        'binding App\Events\Shipped -> App\Providers\Audit removed', 'binding orders.created', 'binding orders.paid',
        'subscriber -> App\Providers\OrderSubscriber', 'subscriber -> App\Providers\Billing'] as $fragment) {
        runtimeCheck($events, 'breaking', $fragment);
    }
    foreach (['broadcastOn changed', 'broadcastWith changed', 'broadcastAs changed', 'callback changed', 'handle changed'] as $fragment) {
        runtimeCheck($events, 'warnings', $fragment);
    }
    foreach (['event App\Events\Added added', 'listener App\Listeners\Added added', 'binding orders.updated', 'binding orders.failed'] as $fragment) {
        runtimeCheck($events, 'added', $fragment);
    }
    $scheduler = $results['scheduler'];
    foreach (['billing:run withoutOverlapping removed', 'billing:run onOneServer removed', 'old:command removed', 'schedule group onOneServer removed'] as $fragment) {
        runtimeCheck($scheduler, 'breaking', $fragment);
    }
    foreach (['billing:run dailyAt changed', 'timezone changed', 'runInBackground removed', 'environments changed',
        'Ship cron changed', 'Ship when changed', 'scheduled call arguments or callback changed',
        'scheduled exec arguments or callback changed', 'queue:retry everyFiveMinutes removed',
        'queue:retry everyTenMinutes added', 'queue:retry withoutOverlapping changed'] as $fragment) {
        runtimeCheck($scheduler, 'warnings', $fragment);
    }
    runtimeCheck($scheduler, 'added', 'new:command added');
    $command->execute(['--from' => $old]);
    $text = $command->getDisplay();
    check(str_contains($text, 'billing:run') && str_contains($text, 'App\Events\Shipped') && str_contains($text, 'retry_after'), 'runtime release notes');
    check(! str_contains($json.$text, 'private-'), 'runtime arguments and literals redacted');

    gitRun('mv', 'app/Jobs/Added.php', 'app/Jobs/Moved.php');
    $source = substr(file_get_contents('routes/console.php'), 6);
    runtimeCommit('runtime cosmetic changes', ['routes/console.php' => $source."\n// Schedule::command('ignored');"]);
    $args['--from'] = $new;
    check($combined->execute($args + ['--fail-on-breaking' => true, '--fail-on-warning' => true]) === 0, 'moves and comments do not break contracts');
    foreach (json_decode($combined->getDisplay(), true)['results'] as $name => $report) {
        check(! array_merge(...array_values($report)), "no cosmetic findings $name");
    }
    $args['--from'] = gitRun('rev-parse', 'HEAD');
    runtimeCommit('invalid job', ['app/Jobs/Ship.php' => 'class Ship { private-invalid']);
    check($combined->execute($args + ['--fail-on-warning' => true]) === 2, 'runtime warning exit code');
    $invalid = json_decode($combined->getDisplay(), true)['results']['queues'];
    check(! $invalid['breaking'] && ! str_contains($combined->getDisplay(), 'private-invalid'), 'invalid PHP is not a deletion');
}

function dispatchGitTests(CommandTester $combined): void
{
    $calls = <<<'SRC'
namespace App\Http;
use App\Jobs\Ship;
use App\Events\Shipped;
use Illuminate\Support\Facades\Event;
Ship::dispatch($id)->onQueue('first')->afterCommit();
dispatch(new Ship(1))->delay(15);
event(new Shipped(1));
Shipped::dispatch(1);
Event::dispatch(new Shipped(2));
SRC;
    $daily = "Schedule::command('tasks:run --secret=private-a')->daily();";
    $weekly = "Schedule::command('tasks:run --secret=private-b')->weekly();";
    $horizon = <<<'SRC'
return [
    'defaults' => ['pool' => ['connection' => 'redis', 'timeout' => 80, 'minProcesses' => 1, 'maxProcesses' => 4]],
    'environments' => ['prod' => ['pool' => ['timeout' => 90, 'minProcesses' => 2]]],
];
SRC;
    $base = runtimeCommit('dispatch baseline', [
        'app/Http/Test.php' => $calls,
        'routes/console.php' => $daily.$weekly,
        'config/horizon.php' => $horizon,
        'config/queue.php' => 'return ["connections" => ["redis" => ["retry_after" => 120]]];',
    ]);
    $second = runtimeCommit('dispatch update', [
        'app/Http/Test.php' => strtr($calls, [
            'Ship::dispatch(' => 'Ship::dispatchSync(', 'first' => 'second', '->afterCommit()' => '',
            'delay(15)' => 'delay(20)', 'new Shipped(1)' => 'new Shipped(3)',
            'Shipped::dispatch(1);' => '', 'new Shipped(2)' => 'new Shipped(4)',
        ]),
        'routes/console.php' => $weekly.$daily,
        'config/queue.php' => 'return ["connections" => ["redis" => ["retry_after" => 90]]];',
    ]);
    $args = ['--from' => $base, '--json' => true, '--only' => ['queues', 'events', 'scheduler']];
    check($combined->execute($args) === 0, 'combined dispatch analysis');
    $results = json_decode($combined->getDisplay(), true, 512, JSON_THROW_ON_ERROR)['results'];
    runtimeCheck($results['queues'], 'breaking', 'dispatch mode changed');
    runtimeCheck($results['queues'], 'breaking', 'afterCommit removed');
    runtimeCheck($results['queues'], 'warnings', 'onQueue changed');
    runtimeCheck($results['queues'], 'warnings', 'delay changed');
    runtimeCheck($results['events'], 'breaking', 'dispatch App\Events\Shipped removed');
    runtimeCheck($results['events'], 'warnings', 'dispatch arguments changed');
    runtimeCheck($results['queues'], 'breaking', 'environments.prod.pool timeout (90)');
    check(! array_merge(...array_values($results['scheduler'])), 'reordered scheduling of the same command');
    $third = runtimeCommit('invalid pool', [
        'config/horizon.php' => strtr($horizon, ["'minProcesses' => 2" => "'minProcesses' => 6", "'timeout' => 80" => "'timeout' => 100"]),
        'routes/console.php' => $weekly,
    ]);
    $args['--from'] = $second;
    $combined->execute($args);
    $results = json_decode($combined->getDisplay(), true, 512, JSON_THROW_ON_ERROR)['results'];
    runtimeCheck($results['queues'], 'breaking', 'minProcesses (6) exceeds maxProcesses (4)');
    runtimeCheck($results['queues'], 'breaking', 'defaults.pool timeout (100)');
    check(! str_contains($combined->getDisplay(), 'environments.prod.pool timeout (90)'), 'old timeout risk not reported again');
    runtimeCheck($results['scheduler'], 'breaking', 'tasks:run removed');
    runtimeCommit('safe timeout', [
        'config/queue.php' => 'return ["connections" => ["redis" => ["retry_after" => 140]]];',
        'config/horizon.php' => $horizon,
    ]);
    $args['--from'] = $third;
    check($combined->execute($args + ['--fail-on-breaking' => true]) === 0, 'fixing worker limits clears breaking changes');
}

function runtimePolicyTests(CommandTester $combined): void
{
    $job = <<<'SRC'
namespace App\Jobs;
#[Tries(2)]
class Invoice implements ShouldQueue, ShouldBeEncrypted {
    public bool $afterCommit = true;
    public $failOnTimeout = false;
    public $maxExceptions = 3;
    public function __construct(public $queue = 'private-a') {}
    public function __invoke() {}
}
SRC;
    $listener = 'namespace App\Listeners; class Audit { public function handleOrder(Created|Paid $event) { save(); } }';
    $base = runtimeCommit('runtime policies', [
        'app/Jobs/Invoice.php' => $job,
        'app/Listeners/Audit.php' => $listener,
        'bootstrap/app.php' => 'App::configure()->withSchedule(function (Schedule $timer) { $timer->command("audit:run")->weekdays()->skip(fn () => false); });',
    ]);
    $revision = runtimeCommit('runtime policy changes', [
        'app/Jobs/Invoice.php' => strtr($job, ['Tries(2)' => 'Tries(4)', ' implements ShouldQueue, ShouldBeEncrypted' => '',
            'afterCommit = true' => 'afterCommit = false', 'failOnTimeout = false' => 'failOnTimeout = true',
            'private-a' => 'private-b', 'maxExceptions = 3' => 'maxExceptions = 1', 'public function __invoke() {}' => '']),
        'app/Listeners/Audit.php' => str_replace('Created|Paid', 'Paid|Created', $listener),
        'bootstrap/app.php' => 'App::configure()->withSchedule(function (Schedule $timer) { $timer->command("audit:run")->weekends()->skip(fn () => true); });',
    ]);
    foreach (['events', 'queues', 'scheduler'] as $name) {
        $combined->execute(['--from' => $base, '--only' => [$name], '--json' => true]);
        $results = json_decode($combined->getDisplay(), true, 512, JSON_THROW_ON_ERROR)['results'];
        check(array_keys($results) === [$name], "independent $name selection");
        $reports[$name] = $results[$name];
    }
    foreach (['ShouldQueue removed', 'ShouldBeEncrypted removed', 'afterCommit removed', '__invoke removed'] as $key) {
        runtimeCheck($reports['queues'], 'breaking', $key);
    }
    foreach (['tries attribute changed', 'queue changed', 'maxExceptions changed', 'failOnTimeout changed'] as $key) {
        runtimeCheck($reports['queues'], 'warnings', $key);
    }
    check(! array_merge(...array_values($reports['events'])), 'listener union order ignored');
    runtimeCheck($reports['scheduler'], 'warnings', 'audit:run weekdays removed');
    runtimeCheck($reports['scheduler'], 'warnings', 'audit:run weekends added');
    runtimeCheck($reports['scheduler'], 'warnings', 'audit:run skip changed');
    runtimeCommit('listener body', ['app/Listeners/Audit.php' => str_replace('save()', 'notify()', $listener)]);
    check($combined->execute(['--from' => $revision, '--only' => ['events'], '--fail-on-warning' => true]) === 2
        && str_contains($combined->getDisplay(), 'handleOrder changed'), 'discovered handler implementation');
    config(['morph_track_config.analyzers.scheduler' => false]);
    rejects(fn () => $combined->execute(['--from' => $revision, '--only' => ['scheduler']]), 'Unknown or disabled analyzer: scheduler');
    config(['morph_track_config.analyzers.scheduler' => SchedulerAnalyzer::class]);
}

function dynamicWorkerTests(CommandTester $combined): void
{
    $config = 'return ["defaults"=>["pool"=>["connection"=>"redis","timeout"=>70,"maxProcesses"=>2]],
        "environments"=>["prod"=>["pool"=>["timeout"=>env("DYNAMIC_TIMEOUT"),"minProcesses"=>1]]],
        "waits"=>[$queue=>3]];';
    $base = runtimeCommit('dynamic overrides', [
        'config/horizon.php' => $config,
        'config/queue.php' => 'return ["connections"=>["redis"=>["retry_after"=>140]]];',
    ]);
    runtimeCommit('change worker defaults', [
        'config/horizon.php' => strtr($config, ['70' => '150', '=>2' => '=>4']),
    ]);
    $combined->execute(['--from' => $base, '--only' => ['queues'], '--json' => true]);
    $report = json_decode($combined->getDisplay(), true, 512, JSON_THROW_ON_ERROR)['results']['queues'];
    runtimeCheck($report, 'warnings', 'dynamic worker settings');
    runtimeCheck($report, 'warnings', 'pool.maxProcesses changed');
    runtimeCheck($report, 'breaking', 'defaults.pool timeout');
    check(! str_contains(implode(' ', $report['breaking']), 'environments.prod.pool timeout'), 'dynamic timeout masks default');
}
