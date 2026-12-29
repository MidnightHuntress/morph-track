<?php

namespace OM\MorphTrack\Endpoints\Services;

use RuntimeException;
use Symfony\Component\Yaml\Yaml;

final class OpenApiDocument
{
    private const METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    private array $doc;

    public function __construct(string $source)
    {
        $doc = str_starts_with(ltrim($source), '{')
            ? json_decode($source, true, 512, JSON_THROW_ON_ERROR)
            : Yaml::parse($source);
        if (! str_starts_with($doc['openapi'] ?? '', '3.') || ! is_array($doc['paths'] ?? null)) {
            throw new RuntimeException('Expected OpenAPI 3 with a paths object.');
        }
        $this->doc = $doc;
    }

    public function operations(): array
    {
        $operations = [];
        foreach ($this->doc['paths'] as $path => $item) {
            $item = $this->resolve($item);
            foreach (array_intersect_key($item, array_flip(self::METHODS)) as $method => $operation) {
                $body = $this->resolve($operation['requestBody'] ?? []);
                $parameters = [];
                foreach (array_merge($item['parameters'] ?? [], $operation['parameters'] ?? []) as $parameter) {
                    $param = $this->resolve($parameter);
                    $key = $param['in'].'.'.$param['name'];
                    $parameters[$key] = [
                        'required' => $param['required'] ?? false,
                        'schema' => $this->schema($param['schema'] ?? []),
                    ];
                }
                $responses = [];
                foreach ($operation['responses'] ?? [] as $code => $response) {
                    if (! str_starts_with((string) $code, 'x-')) {
                        $responses[$code] = $this->jsonSchema($this->resolve($response));
                    }
                }
                $operations[strtoupper($method).' '.$path] = [
                    'required' => $body['required'] ?? false,
                    'body' => $this->jsonSchema($body),
                    'parameters' => $parameters,
                    'responses' => $responses,
                    'security' => $this->security($operation['security'] ?? $this->doc['security'] ?? []),
                    'middleware' => $operation['x-middleware'] ?? $item['x-middleware'] ?? [],
                ];
            }
        }

        return $operations;
    }

    private function security(array $requirements): array
    {
        foreach ($requirements as $index => $schemes) {
            foreach ($schemes as $scheme => $scopes) {
                sort($scopes);
                $schemes[$scheme] = $scopes;
            }
            ksort($schemes);
            $requirements[$index] = $schemes;
        }
        usort($requirements, fn ($a, $b) => strcmp(serialize($a), serialize($b)));

        return $requirements;
    }

    private function jsonSchema(array $content): ?array
    {
        $json = $content['content']['application/json'] ?? null;

        return $json === null ? null : $this->schema($json['schema'] ?? []);
    }

    private function resolve(array $node, array &$seen = []): array
    {
        while (isset($node['$ref'])) {
            $ref = $node['$ref'];
            if (! str_starts_with($ref, '#/') || isset($seen[$ref])) {
                throw new RuntimeException("External or circular reference: $ref");
            }
            $seen[$ref] = true;
            $node = $this->doc;
            foreach (explode('/', substr($ref, 2)) as $token) {
                $key = str_replace(['~1', '~0'], ['/', '~'], rawurldecode($token));
                $node = $node[$key] ?? throw new RuntimeException("Missing reference: $ref");
            }
        }

        return $node;
    }

    private function schema(array $schema, array $ancestors = []): array
    {
        if (isset($schema['$ref'], $ancestors[$schema['$ref']])) {
            return ['recursive' => $schema['$ref']];
        }
        $schema = $this->resolve($schema, $ancestors);
        foreach ($schema['properties'] ?? [] as $name => $property) {
            $schema['properties'][$name] = $this->schema($property, $ancestors);
        }
        if (isset($schema['items'])) {
            $schema['items'] = $this->schema($schema['items'], $ancestors);
        }
        foreach (['oneOf', 'anyOf', 'allOf'] as $keyword) {
            if (! isset($schema[$keyword])) {
                continue;
            }
            $parts = [];
            foreach ($schema[$keyword] as $branch) {
                $part = $this->schema($branch, $ancestors);
                if ($keyword === 'allOf' && $this->mergeObject($schema, $part)) {
                    continue;
                }
                $parts[] = $part;
            }
            unset($schema[$keyword]);
            if ($parts) {
                usort($parts, fn ($a, $b) => strcmp(serialize($a), serialize($b)));
                $schema[$keyword] = $parts;
            }
        }
        foreach (['description', 'example', 'examples', 'title'] as $annotation) {
            unset($schema[$annotation]);
        }
        if (isset($schema['properties'])) {
            ksort($schema['properties']);
        }
        foreach (['enum', 'type', 'required'] as $key) {
            if (is_array($schema[$key] ?? null)) {
                usort($schema[$key], fn ($a, $b) => strcmp(serialize($a), serialize($b)));
            }
        }
        ksort($schema);

        return $schema;
    }

    // Flatten only object fragments whose constraints can be combined without overwriting a field.
    private function mergeObject(array &$schema, array $part): bool
    {
        if (($part['type'] ?? 'object') !== 'object' || ($schema['type'] ?? 'object') !== 'object'
            || array_diff(array_keys($part), ['type', 'properties', 'required'])
            || array_intersect_key($schema['properties'] ?? [], $part['properties'] ?? [])) {
            return false;
        }
        $schema['properties'] = ($schema['properties'] ?? []) + ($part['properties'] ?? []);
        $schema['required'] = array_values(array_unique(array_merge($schema['required'] ?? [], $part['required'] ?? [])));
        if (isset($part['type'])) {
            $schema['type'] = 'object';
        }

        return true;
    }
}
