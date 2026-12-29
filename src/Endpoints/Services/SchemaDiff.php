<?php

namespace OM\MorphTrack\Endpoints\Services;

final class SchemaDiff
{
    public array $breaking = [];

    public array $warnings = [];

    public function compare(array $old, array $new, string $path, bool $response): void
    {
        if ($old === $new) {
            return;
        }

        // Requests must still accept old input. Old clients must accept every new response.
        [$values, $accepted] = $response ? [$new, $old] : [$old, $new];
        $this->constraints($values, $accepted, $path, $response);

        foreach (['oneOf', 'anyOf', 'allOf', 'recursive', 'format'] as $key) {
            if (($old[$key] ?? null) !== ($new[$key] ?? null)) {
                $this->warnings[] = "$path changed $key";
            }
        }
        $from = $old['properties'] ?? [];
        $to = $new['properties'] ?? [];
        $excluded = $response ? 'writeOnly' : 'readOnly';
        foreach (array_diff($accepted['required'] ?? [], $values['required'] ?? []) as $field) {
            if (($accepted['properties'][$field][$excluded] ?? false)
                || ($response && isset($from[$field]) && ! isset($to[$field]))) {
                continue;
            }
            $this->breaking[] = $response
                ? "$path.$field is no longer guaranteed"
                : "$path.$field is now required";
        }
        foreach ($from as $field => $property) {
            if ($property[$excluded] ?? false) {
                continue;
            }
            if (! isset($to[$field]) || ($to[$field][$excluded] ?? false)) {
                if ($response || ($new['additionalProperties'] ?? true) === false || isset($to[$field])) {
                    $this->breaking[] = "$path.$field removed";
                } else {
                    $this->warnings[] = "$path.$field removed from request schema";
                }

                continue;
            }
            $this->compare($property, $to[$field], "$path.$field", $response);
        }
        if ($response && ($old['additionalProperties'] ?? true) === false) {
            foreach (array_diff_key($to, $from) as $field => $property) {
                if (! ($property['writeOnly'] ?? false)) {
                    $this->breaking[] = "$path.$field added to a closed response object";
                }
            }
        }
        if (isset($old['items']) || isset($new['items'])) {
            $this->compare($old['items'] ?? [], $new['items'] ?? [], $path.'[]', $response);
        }
    }

    private function constraints(array $values, array $accepted, string $path, bool $response): void
    {
        $types = (array) ($values['type'] ?? []);
        $allowed = (array) ($accepted['type'] ?? []);
        if ($allowed) {
            $unsupported = array_diff($types, $allowed, ['null']);
            if (in_array('number', $allowed, true)) {
                $unsupported = array_diff($unsupported, ['integer']);
            }
            if ($unsupported || ! $types) {
                $this->breaking[] = "$path changed type (".(implode('|', $types) ?: 'unspecified').' outside '.implode('|', $allowed).')';
            }
            if ((($values['nullable'] ?? false) || in_array('null', $types, true))
                && ! (($accepted['nullable'] ?? false) || in_array('null', $allowed, true))) {
                $this->breaking[] = "$path incompatible nullable change";
            }
        }
        if (isset($accepted['enum'])) {
            $outside = ! isset($values['enum']);
            foreach ($values['enum'] ?? [] as $value) {
                if (! in_array($value, $accepted['enum'], true)) {
                    $outside = true;
                    break;
                }
            }
            if ($outside) {
                $this->breaking[] = "$path incompatible enum change";
            }
        }

        foreach (['minLength', 'maxLength', 'minItems', 'maxItems', 'minProperties', 'maxProperties'] as $key) {
            $minimum = str_starts_with($key, 'min');
            $value = $values[$key] ?? ($minimum ? 0 : INF);
            if (isset($accepted[$key]) && ($minimum ? $value < $accepted[$key] : $value > $accepted[$key])) {
                $change = $this->change($values[$key] ?? null, $accepted[$key], $response);
                $this->breaking[] = "$path incompatible $key ($change)";
            }
        }
        foreach (['minimum', 'maximum'] as $key) {
            [$bound, $exclusive] = $this->bound($accepted, $key);
            [$value, $strict] = $this->bound($values, $key);
            if ($bound !== null && ($value === null || ($key === 'minimum' ? $value < $bound : $value > $bound)
                || ($value == $bound && $exclusive && ! $strict))) {
                $change = $this->change(
                    $strict ? "exclusive $value" : $value,
                    $exclusive ? "exclusive $bound" : $bound,
                    $response,
                );
                $this->breaking[] = "$path incompatible $key ($change)";
            }
        }
        if (isset($accepted['pattern']) && ! isset($values['pattern'])) {
            $this->breaking[] = "$path incompatible pattern";
        } elseif (isset($accepted['pattern'], $values['pattern']) && $accepted['pattern'] !== $values['pattern']) {
            $this->warnings[] = "$path changed pattern";
        }
        if (($accepted['uniqueItems'] ?? false) && ! ($values['uniqueItems'] ?? false)) {
            $this->breaking[] = "$path incompatible uniqueItems";
        }
        if (($accepted['additionalProperties'] ?? true) === false && ($values['additionalProperties'] ?? true) !== false) {
            $this->breaking[] = "$path incompatible additionalProperties";
        }
    }

    private function change(int|float|string|null $values, int|float|string $accepted, bool $response): string
    {
        $values ??= 'unbounded';

        return $response ? "$accepted -> $values" : "$values -> $accepted";
    }

    private function bound(array $schema, string $key): array
    {
        $value = $schema[$key] ?? null;
        $exclusive = $schema['exclusive'.ucfirst($key)] ?? false;
        if (is_bool($exclusive)) {
            return [$value, $exclusive];
        }

        return $value === null || ($key === 'minimum' ? $exclusive >= $value : $exclusive <= $value)
            ? [$exclusive, true] : [$value, false];
    }
}
