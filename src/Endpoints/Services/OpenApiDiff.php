<?php

namespace OM\MorphTrack\Endpoints\Services;

final class OpenApiDiff
{
    public function compare(string $before, string $after): array
    {
        $old = (new OpenApiDocument($before))->operations();
        $new = (new OpenApiDocument($after))->operations();
        $diff = new SchemaDiff;
        foreach ($old as $name => $operation) {
            if (! isset($new[$name])) {
                $diff->breaking[] = "$name removed";

                continue;
            }
            $target = $new[$name];
            if ($target['required'] && ! $operation['required']) {
                $diff->breaking[] = "$name requires request body";
            }
            if ($operation['body'] !== null && $target['body'] === null) {
                $diff->breaking[] = "$name removed JSON request body";
            } elseif ($operation['body'] !== null) {
                $diff->compare($operation['body'], $target['body'], "$name body", false);
            }
            foreach ($target['parameters'] as $key => $parameter) {
                $prior = $operation['parameters'][$key] ?? null;
                if ($parameter['required'] && ! ($prior['required'] ?? false)) {
                    $diff->breaking[] = "$name requires $key";
                }
                if ($prior !== null) {
                    $diff->compare($prior['schema'], $parameter['schema'], "$name $key", false);
                }
            }
            foreach (array_diff_key($operation['parameters'], $target['parameters']) as $key => $_) {
                $diff->warnings[] = "$name removed parameter $key";
            }
            foreach ($operation['responses'] as $code => $schema) {
                if (! array_key_exists($code, $target['responses'])) {
                    if (str_starts_with((string) $code, '2')) {
                        $diff->breaking[] = "$name removed HTTP $code";
                    } else {
                        $diff->warnings[] = "$name removed HTTP $code";
                    }

                    continue;
                }
                $next = $target['responses'][$code];
                if ($schema !== null && $next === null) {
                    $diff->breaking[] = "$name removed JSON response $code";
                } elseif ($schema !== null) {
                    $diff->compare($schema, $next, "$name response.$code", true);
                } elseif ($next !== null) {
                    $diff->warnings[] = "$name added JSON response $code";
                }
            }
            foreach (array_diff_key($target['responses'], $operation['responses']) as $code => $_) {
                $diff->warnings[] = "$name added HTTP $code";
            }
            $security = $operation['security'];
            $next = $target['security'];
            if ((! $security || in_array([], $security, true)) && $next && ! in_array([], $next, true)) {
                $diff->breaking[] = "$name now requires authentication";
            } elseif ($security != $next) {
                $diff->warnings[] = "$name changed security requirements";
            }
            if ($operation['middleware'] !== $target['middleware']) {
                $diff->warnings[] = "$name changed x-middleware";
            }
        }

        return [
            'breaking' => $diff->breaking,
            'added' => array_keys(array_diff_key($new, $old)),
            'warnings' => $diff->warnings,
        ];
    }
}
