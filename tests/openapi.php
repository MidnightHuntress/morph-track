<?php

use OM\MorphTrack\Endpoints\Services\OpenApiDiff;

function apiDocument(array $operation, array $schemas = [], array $security = [], array $parameters = []): string
{
    return json_encode([
        'openapi' => '3.1.0',
        'paths' => ['/orders' => ['post' => $operation, 'parameters' => $parameters]],
        'components' => ['schemas' => $schemas],
        'security' => $security,
    ], JSON_THROW_ON_ERROR);
}

function apiSchema(array $schema, bool $response = false, array $schemas = []): string
{
    $content = ['content' => ['application/json' => ['schema' => $schema]]];

    return apiDocument($response ? ['responses' => [200 => $content]] : ['requestBody' => $content], $schemas);
}

function expectRisk(string $before, string $after, string $level, string $fragment): void
{
    $report = (new OpenApiDiff)->compare($before, $after);
    check(str_contains(implode("\n", $report[$level]), $fragment)
        && ($level !== 'warnings' || ! $report['breaking']), "$level $fragment");
}

function checkDirection(string $label, array $broad, array $narrow): void
{
    foreach ([false, true] as $response) {
        $old = apiSchema($response ? $narrow : $broad, $response);
        $new = apiSchema($response ? $broad : $narrow, $response);
        $diff = new OpenApiDiff;
        $risk = $diff->compare($old, $new);
        $safe = $diff->compare($new, $old);
        check(count($risk['breaking']) === 1 && ! $safe['breaking'] && ! $safe['warnings'],
            ($response ? 'response ' : 'request ').$label.' in both directions');
    }
}

foreach (['minimum', 'minLength', 'minProperties', 'minItems'] as $key) {
    checkDirection($key, [$key => 1], [$key => 2]);
}
foreach (['maximum', 'maxLength', 'maxProperties', 'maxItems'] as $key) {
    checkDirection($key, [$key => 10], [$key => 9]);
}
checkDirection('exclusive numeric limit', ['minimum' => 0], ['exclusiveMinimum' => 0]);
checkDirection('exclusive boolean limit', ['maximum' => 5], ['maximum' => 5, 'exclusiveMaximum' => true]);
checkDirection('maxItems zero', [], ['maxItems' => 0]);
checkDirection('nullable 3.0', ['type' => 'string', 'nullable' => true], ['type' => 'string']);
checkDirection('nullable 3.1', ['type' => ['null', 'string']], ['type' => 'string']);
checkDirection('union', ['type' => ['integer', 'string']], ['type' => 'integer']);
checkDirection('integer subset', ['type' => 'number'], ['type' => 'integer']);
checkDirection('enum', ['enum' => ['open', 'closed']], ['enum' => ['open']]);
checkDirection('typed enum', ['enum' => [1, '1']], ['enum' => [1]]);
checkDirection('pattern', [], ['pattern' => '^A']);
checkDirection('uniqueItems', [], ['uniqueItems' => true]);
checkDirection('closed objects', [], ['additionalProperties' => false]);
checkDirection('required fields', ['properties' => ['id' => []]], ['properties' => ['id' => []], 'required' => ['id']]);
expectRisk(apiSchema(['pattern' => '^A']), apiSchema(['pattern' => '^B']), 'warnings', 'changed pattern');
expectRisk(apiSchema(['format' => 'email']), apiSchema(['format' => 'uuid']), 'warnings', 'changed format');

$nested = ['properties' => ['lines' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Line']]]];
$line = ['properties' => ['sku' => ['type' => 'string'], 'child' => ['$ref' => '#/components/schemas/Line']]];
$required = $line + ['required' => ['sku']];
expectRisk(apiSchema($nested, false, ['Line' => $line]), apiSchema($nested, false, ['Line' => $required]),
    'breaking', 'body.lines[].sku is now required');
expectRisk(apiSchema($nested, true, ['Line' => $required]), apiSchema($nested, true, ['Line' => $line]),
    'breaking', 'response.200.lines[].sku is no longer guaranteed');
expectRisk(apiSchema($nested, true, ['Line' => $line]), apiSchema($nested, true, ['Line' => []]),
    'breaking', 'response.200.lines[].sku removed');
expectRisk(apiSchema(['items' => ['type' => 'integer']]), apiSchema(['items' => ['type' => 'string']]),
    'breaking', 'body[] changed type');
expectRisk(apiSchema(['allOf' => [['properties' => ['id' => []]]]]),
    apiSchema(['allOf' => [['properties' => ['id' => []]], ['required' => ['id']]]]), 'breaking', 'body.id is now required');
foreach (['oneOf', 'anyOf', 'allOf'] as $keyword) {
    $variants = [['type' => 'string'], ['type' => 'integer']];
    $a = apiSchema([$keyword => $variants]);
    $b = apiSchema([$keyword => array_reverse($variants)]);
    check(! (new OpenApiDiff)->compare($a, $b)['warnings'], "$keyword reordering");
    expectRisk($a, apiSchema([$keyword => [['type' => 'string']]]), 'warnings', "changed $keyword");
}

$diff = new OpenApiDiff;
foreach (['readOnly' => false, 'writeOnly' => true] as $flag => $response) {
    $schema = ['properties' => ['ignored' => [$flag => true]]];
    $strict = $schema + ['required' => ['ignored']];
    check(! $diff->compare(apiSchema($response ? $strict : $schema, $response),
        apiSchema($response ? $schema : $strict, $response))['breaking'], "ignore $flag");
}
check(! $diff->compare(apiSchema(['type' => ['string', 'null']]), apiSchema(['type' => 'string', 'nullable' => true]))['breaking'],
    'equivalent nullable spelling');
expectRisk(apiSchema(['properties' => ['x' => []]]), apiSchema([]), 'warnings', 'body.x removed');
expectRisk(apiSchema([]), apiDocument([]), 'breaking', 'removed JSON request body');
expectRisk(apiDocument([]), apiDocument(['requestBody' => ['required' => true]]), 'breaking', 'requires request body');
expectRisk(apiDocument(['responses' => [204 => []]]), apiDocument([]), 'breaking', 'removed HTTP 204');
expectRisk(apiDocument(['responses' => [404 => []]]), apiDocument([]), 'warnings', 'removed HTTP 404');
expectRisk(apiDocument([]), apiDocument(['responses' => [429 => []]]), 'warnings', 'added HTTP 429');
expectRisk(apiSchema([], true), apiDocument(['responses' => [200 => []]]), 'breaking', 'removed JSON response 200');
expectRisk(apiDocument(['responses' => [200 => []]]), apiSchema([], true), 'warnings', 'added JSON response 200');
expectRisk(apiDocument([]), apiDocument([], [], [['bearer' => []]]), 'breaking', 'requires authentication');
expectRisk(apiDocument([], [], [['oauth' => ['read']]]), apiDocument([], [], [['oauth' => ['write']]]),
    'warnings', 'changed security');
expectRisk(apiDocument([]), apiDocument(['x-middleware' => ['auth']]), 'warnings', 'changed x-middleware');
check(! $diff->compare(apiDocument([]), apiDocument(['security' => []], [], [['auth' => []]]))['breaking'],
    'operation overrides root security');
$param = ['in' => 'query', 'name' => 'limit'];
expectRisk(apiDocument([]), apiDocument(['parameters' => [$param + ['required' => true]]]), 'breaking', 'requires query.limit');
expectRisk(apiDocument(['parameters' => [$param]]), apiDocument([]), 'warnings', 'removed parameter query.limit');
expectRisk(apiDocument([], [], [], [$param]), apiDocument(['parameters' => [$param + ['schema' => ['maximum' => 5]]]]),
    'breaking', 'query.limit incompatible maximum');
check(! $diff->compare(apiDocument([]), apiDocument(['parameters' => [$param]], [], [], [$param + ['required' => true]]))['breaking'],
    'operation overrides path parameter');

$closed = ['type' => 'object', 'additionalProperties' => false];
expectRisk(apiSchema($closed, true), apiSchema($closed + ['properties' => ['name' => []]], true),
    'breaking', 'name added to a closed response object');
expectRisk(apiSchema($closed + ['properties' => ['name' => []]]), apiSchema($closed),
    'breaking', 'body.name removed');
expectRisk(apiSchema(['minimum' => 1]), apiSchema(['minimum' => 3]), 'breaking', 'minimum (1 -> 3)');
expectRisk(apiSchema(['maxLength' => 10], true), apiSchema(['maxLength' => 30], true),
    'breaking', 'maxLength (10 -> 30)');
expectRisk(apiSchema([]), apiSchema(['exclusiveMinimum' => 0]), 'breaking', 'unbounded -> exclusive 0');
$auth = [['oauth' => ['read', 'write']], ['key' => []]];
$reordered = [['key' => []], ['oauth' => ['write', 'read']]];
check(! $diff->compare(apiDocument([], [], $auth), apiDocument([], [], $reordered))['warnings'],
    'security alternatives and scope ordering');
check(! $diff->compare(apiDocument([]), apiDocument([], [], [[], ['key' => []]]))['breaking'],
    'optional authentication');
check(! $diff->compare(apiSchema(['enum' => [1, '1']]), apiSchema(['enum' => ['1', 1]]))['breaking'],
    'mixed enum reordering');
check(! $diff->compare(apiSchema(['minLength' => 0]), apiSchema([]))['breaking'], 'zero default minimum');
$yamlBefore = <<<'YAML'
openapi: 3.0.3
paths:
  /items:
    get:
      responses:
        '200':
          content:
            application/json:
              schema:
                type: array
                items:
                  type: string
                  nullable: false
YAML;
expectRisk($yamlBefore, str_replace('nullable: false', 'nullable: true', $yamlBefore),
    'breaking', 'GET /items response.200[] incompatible nullable');
