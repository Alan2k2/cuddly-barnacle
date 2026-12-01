<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class DocumentInput
{
    public function validate(array $input, array $definition): array
    {
        $rules = [
            'title' => ['required', 'string', 'max:160'],
            'custom_data' => ['required', 'array:'.implode(',', array_keys($definition['fields']))],
        ];

        foreach ($definition['fields'] as $key => $field) {
            $rules["custom_data.{$key}"] = [
                $field['required'] ? 'required' : 'nullable',
                ...match ($field['type']) {
                    'integer' => ['integer', 'min:'.($field['min'] ?? 1), 'max:'.($field['max'] ?? 100000000000)],
                    'date' => ['date_format:Y-m-d'],
                    'choice' => ['string', Rule::in($field['options'])],
                    'code' => ['string', 'max:64', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/'],
                    default => ['string', 'max:160'],
                },
            ];
        }

        if (isset($definition['date_range'])) {
            [$start, $end] = $definition['date_range'];
            $comparison = ($definition['end_exclusive'] ?? false) ? 'after' : 'after_or_equal';
            $rules["custom_data.{$end}"][] = "{$comparison}:custom_data.{$start}";
        }

        foreach ($definition['at_most_fields'] ?? [] as $field => $limit) {
            $rules["custom_data.{$field}"][] = "lte:custom_data.{$limit}";
        }

        // Normalize identifiers before comparing code fields, including case-only variants.
        foreach ($definition['fields'] as $key => $field) {
            if ($field['type'] === 'code' && is_string($input['custom_data'][$key] ?? null)) {
                $input['custom_data'][$key] = strtoupper($input['custom_data'][$key]);
            }
        }

        $distinct = $definition['distinct_fields'] ?? $definition['account_fields'] ?? null;
        if ($distinct !== null) {
            [$first, $second] = $distinct;
            $rules["custom_data.{$second}"][] = "different:custom_data.{$first}";
        }

        $data = Validator::make($input, $rules)->validate();

        foreach ($definition['fields'] as $key => $field) {
            if ($field['type'] === 'integer' && isset($data['custom_data'][$key])) {
                $data['custom_data'][$key] = (int) $data['custom_data'][$key];
            }

        }

        return $data;
    }
}
