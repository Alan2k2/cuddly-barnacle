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
                    'integer' => ['integer', 'min:1', 'max:100000000000'],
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

        if (isset($definition['account_fields'])) {
            [$debit, $credit] = $definition['account_fields'];
            $rules["custom_data.{$credit}"][] = "different:custom_data.{$debit}";
        }

        $data = Validator::make($input, $rules)->validate();

        foreach ($definition['fields'] as $key => $field) {
            if ($field['type'] === 'integer' && isset($data['custom_data'][$key])) {
                $data['custom_data'][$key] = (int) $data['custom_data'][$key];
            }

            if ($field['type'] === 'code' && isset($data['custom_data'][$key])) {
                $data['custom_data'][$key] = strtoupper($data['custom_data'][$key]);
            }
        }

        return $data;
    }
}
