# MorphTrack

Track and document changes in your Laravel project with ease.  
This package detects updates in:
- API endpoints (Request/Resource)
- Migrations, seeders, and Artisan commands

## 🛠️ Installation
- Install Package
```bash
composer require om/morph-track
```
- Vendor Publish
```bash 
php artisan vendor:publish --tag=morph_track_config
```
- Commands
```bash 
php artisan analyze:endpoints
php artisan generate:instructions
```
- Dev Commands
```bash
php artisan worktree:list
php artisan worktree:drop
```

---
## Common Usages
### 🌐 Language Support - field_change_locale
This option sets the language used to describe endpoint changes in the diff output.
Supported languages out of the box: ```en, de, es, fr, uk, pt```

---
## Usage API endpoints detect
### 🖨️ Built-in Output Formats
You can switch or extend output styles in the pretty_print.types config:
- group_by_prefix
- flat_verbose
- table_markdown

### 🧯 Post-processing Pipelines
Use route_pipelines.post_filtered. to apply custom filters or transformations after the diff is calculated.

### 🔍 Scramble Dedoc Support
- Supports generating OpenAPI specifications using [Scramble](https://github.com/dedoc/scramble).
- Simply enable it wherever you define your morph_track_config.php (e.g., in `docs_support.scramble.use`).
You can configure server-specific OpenAPI documentation using `docs_support.scramble.server`. The key you pass must match one of the server keys defined in your `scramble.php` config under the servers array.

## Run analyzers together

```bash
php artisan morph:analyze --from=origin/main --to=HEAD
php artisan morph:analyze --only=environment --only=database --fail-on-warning
php artisan morph:analyze --spec=docs/openapi.yaml --json --fail-on-breaking
```

Run from the repository root. The JSON report includes the merge base, target commit
and results keyed by analyzer name. Each result contains warnings, breaking and added
message lists. Exit code 2 means that a requested policy matched. Invalid configuration,
unknown or disabled selections and Git errors fail the command.

| Name | Checks |
| --- | --- |
| files | Renames and deletions |
| environment | Template changes, missing variables, fallbacks and lookups outside config |
| configuration | Laravel config namespaces, nested keys, types, defaults and environment bindings |
| dependencies | Composer and npm requirements, resolved packages and platform compatibility |
| queues | Job payloads, dispatch, retry policies and Horizon settings |
| events | Event payloads, broadcasting, listeners and subscriptions |
| scheduler | Scheduled commands, jobs, callbacks and execution constraints |
| database | Migration history, column conversions, data loss and possible locks |
| api | OpenAPI compatibility, when a spec path is supplied |

### Reading the console report

Both `morph:analyze` and `morph:check` show the compared commits and counts.
Breaking changes come first (red), followed by warnings (yellow) and additions
(green). Each affected analyzer gets one recommendation. Use `--no-ansi` for
plain text or `--ansi` to force colors.

Risk reflects the most severe finding among the selected checks. HIGH means a
breaking change, MEDIUM means warnings without breaking changes, LOW means only
additions, and NONE DETECTED means no findings. Only the configured failure
policies trigger exit code 2. JSON output keeps its existing schema.

### Configuration

Publish the config with the installation command above. New installs use
`config/morph_track_config.php`. The previous `config/endpoints.php` is recognized
when it contains both pretty_print and route_pipelines. The new file takes precedence.
Refresh Laravel's config cache after changing settings.

Override individual entries in the published array. Other analyzers keep their defaults.
Use a class name to enable a check and false to disable it.

```php
'analyzers' => [
    'queues' => false,
    'project' => App\Analysis\ProjectAnalyzer::class,
],
'openapi_spec' => 'docs/openapi.yaml',
'report' => ['format' => 'json'],
'checks' => ['fail_on_breaking' => true, 'fail_on_warning' => false],
```

By default the combined command prints text and both policies are off.
The JSON and failure flags enable their respective options for one run.
The API analyzer needs a tracked spec in both commits. Without a configured path
or --spec it is skipped unless explicitly selected, in which case the command fails.

generate:instructions uses the non-API analyzers for its review section. Migration,
seeder and command instructions remain independent. morph:check selects only api
and honors fail_on_breaking. Both commands retain their original output shapes.
The existing analyze:endpoints route pipeline remains separately configured.

### Add a project check

Laravel resolves each enabled class through its container, so constructors can request
application services. Register the following class as project in the example above.

```php
<?php

namespace App\Analysis;

use OM\MorphTrack\Analysis\AnalysisContext;
use OM\MorphTrack\Analysis\AnalysisResult;
use OM\MorphTrack\Analysis\Analyzer;

final class ProjectAnalyzer implements Analyzer
{
    public function analyze(AnalysisContext $context): AnalysisResult
    {
        $paths = array_column($context->changes(), 'path');

        return new AnalysisResult(warnings: in_array('config/auth.php', $paths, true)
            ? ['Review authentication configuration.']
            : []);
    }
}
```

The context shares one cached list of changed paths per run. Use
`$context->comparison->read($path)` for target contents and pass true as the
second argument to read the merge-base version. Avoid printing sensitive values.

## Compare committed releases

Run from the Laravel project root with both Git refs available locally.

~~~bash
php artisan generate:instructions --from=origin/main --to=HEAD
php artisan generate:instructions --from=v1.0.0 --to=v1.1.0 --json
php artisan morph:check docs/openapi.yaml --from=origin/main --to=HEAD --fail-on-breaking --json
~~~

Both commands compare the merge base with the target commit. They ignore uncommitted changes.
An empty comparison succeeds. Missing refs, missing specs and Git failures are errors.
The existing analyze:endpoints command still uses the checked-out Laravel application for class discovery.

The release report contains base and target hashes, changed paths, instructions and review notes.
Renames include both paths. Deleted files never produce runnable commands. Review notes cover
environment variables, Laravel configuration, dependency manifests, queue changes and migration risks.
Environment values are omitted. Review generated commands before running them.

### Queues, events and schedules

```bash
php artisan morph:analyze --only=queues --only=events --only=scheduler --from=origin/main --to=HEAD --json --fail-on-breaking
```

**Queues** compares job contracts, dispatch modes, routing, retries, middleware and
uniqueness. Review incompatible payload changes before deploying workers that
will consume pending jobs. The analyzer compares literal Horizon timeouts with
the connection's retry_after and checks process limits, including environment
overrides. Dynamic overrides mask defaults.

**Events** tracks event contracts, listener signatures, provider mappings,
subscriptions, dispatch and broadcast behavior. Review removed bindings and
changed event types for consumers that may stop receiving events.

**Scheduler** compares commands, jobs, callbacks and shell tasks, including
frequency, timezone, filters, groups and locking. Removing an overlap guard
or single-server constraint can allow duplicate execution.

Analysis reads committed PHP syntax without booting the application or resolving
live environment values. Dynamic registrations and computed settings may require
manual review. The report does not inspect running workers or predict execution times.

### Environment and Laravel configuration

```bash
php artisan morph:analyze --only=environment --only=configuration --from=origin/main --to=HEAD
php artisan morph:analyze --only=configuration --json --fail-on-breaking
php artisan morph:analyze --only=environment --fail-on-warning
```

Both analyzers run by default. Set either analyzer to false in the published config
to disable it. They share a per-run scan of Git blobs. The scanner never evaluates PHP
files from the compared revisions, loads the working .env file or substitutes process
variables into template values. Laravel itself still boots normally when running Artisan.

**Environment.** The root .env.example is parsed with phpdotenv. Quotes, export syntax,
comments, multiline assignments and variable interpolation markers are recognized.
Reports contain key names and file locations, without raw assignment values, hashes
or dotenv parser messages. Treat key names and paths as visible report metadata.

The analyzer recognizes env(), Env::get(), getenv() and literal $_ENV lookups in
config/, app/, routes/ and bootstrap/ (excluding bootstrap/cache/). Removed keys and
newly empty examples trigger a search through unchanged callers too. A non-null
default such as false, zero or an empty string counts as a fallback. An absent
template entry is evidence of a deployment risk, not proof of missing runtime data.

**Configuration.** A returned PHP array in config/sub/client.php is addressed as
sub.client. Map order, PHP comments and formatting are ignored. Lists are compared
as ordered values. Paths are relative to the repository root.

| Category | Examples |
| --- | --- |
| breaking | Removed namespace or key, incompatible literal type, renamed environment binding, lost default, missing template key used without a fallback |
| warnings | Changed values, duplicated keys, dynamic expressions that cannot be resolved, new lookups outside config, removed variables with a fallback |
| added | New template keys, configuration namespaces and nested settings |

Lookups outside config should be checked with Laravel configuration caching enabled.
The comparison is static. It does not evaluate custom helpers, follow assignments,
expand dynamic array keys or determine which conditional branches execute.
Unresolved spreads suppress removal claims for that file. Invalid input generates
a warning instead of a list of purported removals. Use --fail-on-warning when an
incomplete scan should block a release.

### Dependency compatibility

```bash
php artisan morph:analyze --only=dependencies --from=origin/main --to=HEAD --json
php artisan morph:analyze --only=dependencies --fail-on-breaking
```

MorphTrack reads the committed root composer.json, composer.lock, package.json and
package-lock.json at both revisions. It does not install packages, run scripts or
contact registries. A lock-only change still uses the manifest to distinguish direct
dependencies from transitive ones. Nested npm installations keep their paths.

| Category | Examples |
| --- | --- |
| breaking | Removed runtime requirement, runtime moved to dev, incompatible runtime ranges, direct runtime major upgrade or downgrade, incompatible production PHP platform |
| warnings | Transitive updates, minor or patch changes, dev changes, changed references or integrity, missing lock entries and files that cannot be parsed |
| added | New requirements, new locked packages and newly tracked lock files |

A major update signals potential incompatibility. It does not establish that application
code actually breaks. A new lock file is summarized rather than listing the entire tree.
An incomplete comparison emits a warning. Use --fail-on-warning to stop on that condition.
The report omits repository URLs, raw integrity hashes and nonnumeric source constraints.

**Composer** checks require, require-dev, PHP and extension requirements, config.platform,
packages and packages-dev. Numeric constraints use composer/semver. Provided or replaced
package names suppress missing-entry warnings without validating provider versions.
The platform check compares declared versions, not the PHP runtime on a deployment host.

**npm** checks dependencies, devDependencies, peerDependencies, optionalDependencies,
engines and package-lock versions 1–3. Stable numeric versions support simple npm
ranges including partial versions, caret, tilde and single comparisons. Complex npm
expressions, prereleases, aliases and local paths do not get a version satisfaction
verdict. Workspace links are recognized, but nested workspace manifests, yarn and pnpm
locks are outside this check. Dependency analysis does not query vulnerability databases.

### Database migrations

```bash
php artisan morph:analyze --only=database --from=origin/main --to=HEAD --json
php artisan morph:analyze --only=database --fail-on-breaking
```

MorphTrack reads committed PHP files under `database/migrations/` from Git. It parses
the first migration class with an up method using nikic/php-parser. It does not load
migration files, execute SQL or connect to a database. The analyzer follows inline
Schema callbacks, arrow functions, DB transactions and foreign key constraint wrappers.
It ignores down methods, PHP comments and strings containing example code.

The analyzer reconstructs column definitions in migration filename order, keeping
explicit Schema connections separate. Earlier files supply context. A changed migration
is reviewed as a whole, including an edited migration that may have already run.
For example, reducing a nullable string to a shorter, mandatory column can produce

```text
BREAKING database/migrations/002_adjust.php:12 users.name string(140) -> string(32) (nullable to NOT NULL, shorter column)
WARNINGS database/migrations/002_adjust.php:12 users.name change string(140) -> string(32) may rewrite or lock the table
```

| Category | What to review |
| --- | --- |
| breaking | Table and column drops or renames, truncation, unfiltered deletes, type conversions, reduced integer width, decimal precision loss, removed enum values and stricter nullability |
| warnings | Edits, deletions or renames of migration files, unknown prior types, mandatory columns without a known default, indexes and constraints, possible table rewrites, dynamic calls and parse errors |
| added | Table creation and ordinary additions such as nullable columns or columns with literal defaults |

A single operation can trigger multiple categories. A new mandatory column on an
existing table needs a backfill plan. The same declaration inside Schema::create
does not trigger that warning. Use --fail-on-warning to require manual review.

The reconstructed schema is an estimate. Actual locks and conversion behavior depend
on the database engine, version, data and deployment procedure. Conditional branches
are inspected statically. Schema dumps, application helpers, macros and dynamic names
can leave gaps. Literal SQL receives heuristic checks and does not update the inferred
schema. SQL contents and default values are omitted from findings.

### API compatibility

Commit an OpenAPI 3 JSON or YAML document at the same path in both revisions.
Run both checks to stop on breaking changes or on cases that need review.

```bash
php artisan morph:check docs/openapi.yaml --from=origin/main --to=HEAD --fail-on-breaking --fail-on-warning
php artisan morph:analyze --only=api --spec=docs/openapi.yaml --json
```

The checker compares the inputs that existing clients may send and the outputs
that existing clients must accept. For example, removing an allowed request enum
value can reject old input. Adding an allowed response enum value can surprise old clients.

| JSON key | Examples |
| --- | --- |
| breaking | Removed operations or 2xx statuses, new mandatory authentication, incompatible fields or constraints |
| warnings | Added statuses, removed non-2xx statuses, changed security scopes, x-middleware, formats or regex replacements |
| added | New operations |

The checker follows local references and nested objects and arrays in application/json
bodies, response schemas (including errors) and parameter schemas. Paths such as
`POST /orders response.200.lines[].sku` identify a field without printing data values.
Supported checks include required fields, readOnly/writeOnly, type unions, nullable,
enum, numeric limits, length and count limits, patterns, uniqueItems and closed objects.
Operation parameters override path parameters. Security inherits from the document
unless overridden by the operation. Middleware is only visible through x-middleware.

Simple allOf object fragments with disjoint properties are combined. Changes to
other allOf fragments, oneOf and anyOf require review. The checker does not prove
schema equivalence, infer middleware from Laravel code or evaluate arbitrary JSON Schema
keywords. Recursive property references stop at the first repeated reference.
External references are unsupported. Bundle specs before comparison.

Report mode exits with 0 on success. Both commands return 2 if an enabled failure
policy matches. The checks.fail_on_breaking and checks.fail_on_warning config keys
provide the same policies as the flags. Treat other nonzero exits as errors.

### Local checks

Install the locked dependencies with Composer, then run `php tests/run.php`.
The tests create and clean up a temporary Git repository.
