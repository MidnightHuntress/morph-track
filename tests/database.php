<?php

use OM\MorphTrack\Analysis\AnalysisResult;
use OM\MorphTrack\Analysis\Database\MigrationParser;
use OM\MorphTrack\Analysis\Database\MigrationReview;
use Symfony\Component\Console\Tester\CommandTester;

function migrationSource(string $up, string $down = ''): string
{
    return "<?php\nuse Illuminate\\Support\\Facades\\Schema as BlueprintSchema;\n"
        ."return new class extends Migration {\npublic function down(): void { $down }\n"
        ."public function up(): void {\n$up\n}\n};";
}

function tableCall(string $body, string $method = 'table'): string
{
    return "BlueprintSchema::$method('users', function (Blueprint \$t) { $body });";
}

function migrationCheck(string $up, string $before = '', string $down = ''): AnalysisResult
{
    $parser = new MigrationParser;
    $review = new MigrationReview;
    $result = new AnalysisResult;
    if ($before !== '') {
        $review->inspect('before.php', $parser->operations(migrationSource($before)), null);
    }
    $review->inspect('after.php', $parser->operations(migrationSource($up, $down)), $result);

    return $result;
}

function migrationRisk(string $source, string $level, string $text, string $prior = ''): void
{
    $result = migrationCheck($source, $prior);
    check(str_contains(implode("\n", $result->$level), $text) && ($level === 'breaking' || ! $result->breaking),
        "migration $level $text");
}

$create = tableCall(<<<'CODE'
$t->string('name', 140)->nullable();
$t->bigInteger('number');
$t->decimal('price', 12, 4);
$t->enum('state', ['enabled', 'disabled']);
$t->integer('counter');
CODE, 'create');
migrationRisk($create, 'added', 'create table');
check(! migrationCheck($create)->warnings, 'new tables do not require backfills');
foreach ([
    ['string("name", 32)->nullable()', 'shorter column'],
    ['string("name", 140)->nullable(false)', 'nullable to NOT NULL'],
    ['integer("number")', 'narrower integer'],
    ['unsignedBigInteger("number")', 'signedness changed'],
    ['decimal("price", 12, 2)', 'reduced decimal range or scale'],
    ['decimal("price", 12, 6)', 'reduced decimal range or scale'],
    ['enum("state", ["enabled"])', 'removed enum values'],
    ['string("number")', 'type conversion'],
] as [$call, $reason]) {
    migrationRisk(tableCall('$t->'.$call.'->change();'), 'breaking', $reason, $create);
}
migrationRisk(tableCall('$t->bigInteger("counter")->change();'), 'warnings', 'integer -> bigInteger', $create);
migrationRisk(tableCall('$t->string("name", 200)->nullable()->change();'), 'warnings', 'string(140) -> string(200)', $create);
migrationRisk(tableCall('$t->string("name")->change();'), 'warnings', 'unknown -> string(255)');
migrationRisk(tableCall('$t->integer("age");'), 'warnings', 'NOT NULL');
migrationRisk(tableCall('$t->integer("age")->default(null);'), 'warnings', 'NOT NULL');
foreach (['nullable()', 'default(0)', 'default(false)', 'default("")', 'useCurrent()'] as $modifier) {
    $result = migrationCheck(tableCall('$t->integer("age")->'.$modifier.';'));
    check(count($result->added) === 1 && ! $result->warnings && ! $result->breaking, "safe addition $modifier");
}
migrationRisk(tableCall('$t->string("x")->nullable()->after("name");'), 'warnings', 'positioning');
foreach (['unique', 'index', 'foreign', 'primary', 'fullText', 'spatialIndex'] as $method) {
    migrationRisk(tableCall('$t->'.$method.'("name");'), 'warnings', "$method may scan or lock");
}
migrationRisk(tableCall('$t->foreignId("org_id")->constrained();'), 'warnings', 'constrained may scan');
migrationRisk(tableCall('$t->string("user")->nullable()->unique();'), 'warnings', 'unique may scan');
foreach (['dropIndex', 'dropForeign', 'dropUnique', 'renameIndex'] as $method) {
    migrationRisk(tableCall('$t->'.$method.'("old", "new");'), 'warnings', "$method may affect");
}
migrationRisk('Schema::drop("items");', 'breaking', 'items destructive table drop');
migrationRisk('Schema::dropIfExists("items");', 'breaking', 'items destructive table drop');
migrationRisk('Schema::rename("items", "assets");', 'breaking', 'items rename table to assets');
migrationRisk(tableCall('$t->renameColumn("x", "y");'), 'breaking', 'users.x rename column to y');
migrationRisk(tableCall('$t->dropConstrainedForeignId("owner_id");'), 'breaking', 'users.owner_id destructive');
foreach (['["a", "b"]', '"a", "b"'] as $names) {
    $records = migrationCheck(tableCall('$t->dropColumn('.$names.');'))->breaking;
    check(count($records) === 2 && str_contains($records[1], 'users.b'), 'multi-column drop '.$names);
}
migrationRisk('Schema::connection("audit")->table("logs", fn ($log) => $log->dropColumn("ip"));',
    'breaking', 'logs.ip destructive');
migrationRisk('Schema::table($dynamic, $callback);', 'warnings', 'dynamic migration');
migrationRisk('$this->applySchema();', 'warnings', 'custom migration call');
migrationRisk('DB::table("devices")->delete();', 'breaking', 'devices destructive delete');
migrationRisk('DB::table("devices")->truncate();', 'breaking', 'devices destructive truncate');
migrationRisk('DB::table("devices")->where("active", 0)->delete();', 'warnings', 'DB::delete');
migrationRisk('DB::statement($sql);', 'warnings', 'DB::statement');
foreach (['TRUNCATE TABLE users', 'DELETE FROM events', 'ALTER TABLE users DROP COLUMN name', 'DROP TABLE events'] as $sql) {
    migrationRisk('DB::unprepared("'.$sql.'");', 'breaking', 'destructive SQL');
}
migrationRisk('DB::statement("ALTER TABLE users ADD INDEX hidden");', 'warnings', 'DB::statement');
$notes = migrationCheck('DB::statement("UPDATE users SET name = \'private-value\'");')->messages();
check(! str_contains(implode('', $notes), 'private-value'), 'SQL literals omitted');
$ignored = migrationCheck(<<<'CODE'
// Schema::drop('ignored');
$text = 'DB::table("items")->truncate()';
/* $table->dropColumn('ignored'); */
CODE, '', 'Schema::drop("users");');
check(! $ignored->messages(), 'comments, string literals and down before up ignored');
$renames = $create.'Schema::rename("users", "accounts");'
    .'Schema::table("accounts", fn ($a) => $a->renameColumn("name", "handle"));';
migrationRisk('Schema::table("accounts", fn ($a) => $a->string("handle", 30)->change());',
    'breaking', 'accounts.handle string(140) -> string(30)', $renames);
migrationRisk(tableCall('$t->integer("counter")->change();'), 'warnings', 'unknown -> integer',
    $create.'Schema::drop("users");');

migrationRisk('Schema::dropAllTables();', 'breaking', 'destructive dropAllTables');
migrationRisk('DB::statement("ALTER TABLE users DROP INDEX old");', 'warnings', 'DB::statement');
migrationRisk('DB::statement("DELETE FROM users WHERE id = 2");', 'warnings', 'DB::statement');
migrationRisk('DB::table("users")->delete(2);', 'warnings', 'DB::delete');
migrationRisk('DB::statement("SELECT \';DROP TABLE users\'");', 'warnings', 'DB::statement');
migrationRisk('Schema::connection("audit")->table("users", fn ($t) => $t->string("name", 10)->change());',
    'warnings', 'audit:users.name change unknown', $create);
migrationRisk('Schema::table("users", fn ($t) => $t->string(column: "name", length: 12)->change());',
    'breaking', 'string(140) -> string(12)', $create);
migrationRisk('Schema::table("users", $callback);', 'warnings', 'dynamic schema callback');
migrationRisk(tableCall('$t->customField("value");'), 'warnings', 'review blueprint');
migrationRisk(tableCall('$t->timestamps();'), 'added', 'add timestamps');
migrationRisk(tableCall('$t->string("x")->nullable()->first();'), 'warnings', 'positioning');

function databaseGitTests(CommandTester $combined): void
{
    $dir = 'database/migrations/';
    $create = migrationSource(tableCall('$t->string("label", 190);', 'create'));
    file_put_contents($dir.'001_create.php', $create);
    file_put_contents($dir.'002_remove.php', '<?php Schema::drop("legacy");');
    file_put_contents($dir.'003_edit.php', migrationSource(tableCall('$t->integer("edit")->nullable();')));
    file_put_contents($dir.'004_rename.php', migrationSource(tableCall('$t->integer("rename")->nullable();')));
    gitRun('add', $dir);
    gitRun('commit', '-qm', 'database baseline');
    $base = gitRun('rev-parse', 'HEAD');
    $options = ['--from' => $base, '--only' => ['database'], '--json' => true];

    gitRun('rm', $dir.'002_remove.php');
    gitRun('mv', $dir.'004_rename.php', $dir.'004_moved.php');
    file_put_contents($dir.'003_edit.php', migrationSource(tableCall('$t->integer("edit")->default(2);')));
    file_put_contents($dir.'005_narrow.php', migrationSource(tableCall('$t->string("label", 20)->change();')));
    file_put_contents($dir.'006_bad.php', '<?php function invalid(');
    file_put_contents($dir.'007_ignored.md', 'Schema::drop("ignore");');
    file_put_contents($dir.'008_safe.php', migrationSource('file_put_contents("unexpected-execution", "test");'));
    gitRun('add', $dir);
    gitRun('commit', '-qm', 'database release');
    $target = gitRun('rev-parse', 'HEAD');
    file_put_contents($dir.'005_narrow.php', migrationSource('Schema::drop("uncommitted");'));
    check($combined->execute($options + ['--fail-on-breaking' => true]) === 2, 'database breaking exit code');
    $report = json_decode($combined->getDisplay(), true, 512, JSON_THROW_ON_ERROR)['results']['database'];
    $warning = implode("\n", $report['warnings']);
    check(count($report['breaking']) === 1
        && str_contains($report['breaking'][0], '005_narrow.php:6 users.label string(190) -> string(20)'),
        'history inferred from committed blobs with file and line');
    check(str_contains($warning, 'Deleted migration') && str_contains($warning, 'Renamed migration')
        && str_contains($warning, 'Changed migration'), 'deleted, renamed and edited migrations');
    check(str_contains($warning, '006_bad.php:') && ! str_contains($warning, '007_ignored.md'), 'syntax warning and non-PHP filtering');
    check(! is_file('unexpected-execution'), 'never execute migration source');
    check($combined->execute($options + ['--fail-on-warning' => true]) === 2, 'migration warning policy');
    check($combined->execute(['--from' => $target, '--only' => ['database'], '--fail-on-breaking' => true]) === 0
        && str_contains($combined->getDisplay(), '[database] 0 findings'), 'no stale findings on unchanged revision');

    file_put_contents($dir.'005_narrow.php', migrationSource(tableCall('$t->string("label", 20)->change();')));
    file_put_contents($dir.'009_note.php', migrationSource(tableCall('$t->integer("priority");')));
    gitRun('add', $dir.'009_note.php');
    gitRun('commit', '-qm', 'only a warning');
    $args = ['--from' => $target, '--only' => ['database']];
    check($combined->execute($args + ['--fail-on-breaking' => true]) === 0
        && str_contains($combined->getDisplay(), 'NOT NULL'), 'warnings alone do not trigger breaking policy');
    check($combined->execute($args + ['--fail-on-warning' => true]) === 2, 'warning-only migration exit code');
}

migrationRisk('DB::transaction(function () { Schema::drop("users"); });', 'breaking', 'users destructive table drop');
migrationRisk('Schema::withoutForeignKeyConstraints(fn () => Schema::drop("orders"));',
    'breaking', 'orders destructive table drop');
migrationRisk('DB::transaction($callback);', 'warnings', 'dynamic migration operation');
migrationRisk(tableCall('$t->string("alias")->nullable(value: false);'), 'warnings', 'NOT NULL');
migrationRisk(tableCall('$t->integer("counter")->default(value: 0);'), 'added', 'add integer');
migrationRisk('Schema::drop(...);', 'warnings', 'callable');
