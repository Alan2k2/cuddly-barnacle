<?php

namespace App\Services;

use App\Models\Document;
use Illuminate\Support\Facades\DB;

class DocumentLinks implements DocumentPosting
{
    public function submit(Document $document, array $definition): void
    {
        $data = $document->custom_data;
        $fields = array_filter(
            $definition['fields'],
            fn ($field, $key) => isset($field['target'], $data[$key]),
            ARRAY_FILTER_USE_BOTH,
        );
        if ($fields === []) {
            return;
        }

        // Lock upstream documents in a consistent order before checking or posting links.
        $numbers = array_map(fn ($key) => $data[$key], array_keys($fields));
        $parents = Document::whereIn('number', $numbers)->orderBy('id')->lockForUpdate()->get()->keyBy('number');
        $links = [];
        foreach ($fields as $key => $field) {
            $parent = $parents->get($data[$key]);
            abort_unless(
                $parent?->docstatus === 1 && $parent->type === $field['target'],
                409,
                $field['label'].' must identify a submitted document of the correct type.',
            );
            $links[$key] = [
                'source_id' => $document->id,
                'target_id' => $parent->id,
                'field' => $key,
                'starts_on' => null,
                'ends_on' => null,
            ];
        }

        if (isset($definition['capacity'])) {
            [$parentKey, $quantityKey, $limitKey] = $definition['capacity'];
            $capacity = $parents[$data[$parentKey]]->custom_data[$limitKey] ?? 0;
            abort_if($data[$quantityKey] > $capacity, 409, 'The entered quantity exceeds the linked resource capacity.');
        }

        if (isset($definition['quantity_limit'])) {
            [$parentKey, $quantityKey, $limitKey] = $definition['quantity_limit'];
            $parent = $parents[$data[$parentKey]];
            $limit = $parent->custom_data[$limitKey] ?? 0;
            if (isset($definition['limit_account'])) {
                $limit = abs((int) DB::table('ledger_entries')->where('document_id', $parent->id)
                    ->where('account', $definition['limit_account'])->sum('amount_cents'));
            }
            if (isset($definition['limit_less_field'])) {
                $limit -= $parent->custom_data[$definition['limit_less_field']];
            }
            $posted = Document::where('type', $document->type)->where('docstatus', 1)
                ->whereIn('id', DB::table('document_links')
                    ->select('source_id')->where('target_id', $links[$parentKey]['target_id'])->where('field', $parentKey))
                ->sum("custom_data->{$quantityKey}");
            abort_if($posted + $data[$quantityKey] > $limit, 409, 'The posted quantity would exceed the linked plan.');
        }

        if (isset($definition['unique_links']) && array_intersect($definition['unique_links'], array_keys($links)) !== []) {
            $duplicate = Document::where('type', $document->type)->where('docstatus', 1);
            foreach ($definition['unique_links'] as $key) {
                if (! isset($links[$key])) {
                    continue;
                }

                $duplicate->whereIn('id', DB::table('document_links')
                    ->select('source_id')->where('target_id', $links[$key]['target_id'])->where('field', $key));
            }
            foreach ($definition['unique_fields'] ?? [] as $key) {
                $duplicate->where("custom_data->{$key}", $data[$key]);
            }
            abort_if($duplicate->exists(), 409, 'A submitted document already links this combination.');
        }

        if (isset($definition['exclusive_by'])) {
            $key = $definition['exclusive_by'];
            [$start, $end] = $definition['date_range'];
            $exclusiveEnd = $definition['end_exclusive'] ?? false;
            $overlap = DB::table('document_links')
                ->join('documents', 'documents.id', '=', 'document_links.source_id')
                ->where('documents.type', $document->type)->where('documents.docstatus', 1)
                ->where('target_id', $links[$key]['target_id'])->where('field', $key)
                ->where('starts_on', $exclusiveEnd ? '<' : '<=', $data[$end])
                ->where('ends_on', $exclusiveEnd ? '>' : '>=', $data[$start]);
            abort_if($overlap->exists(), 409, 'A submitted document already reserves this resource for those dates.');
            $links[$key]['starts_on'] = $data[$start];
            $links[$key]['ends_on'] = $data[$end];
        }

        DB::table('document_links')->insert(array_values($links));
    }

    public function cancel(Document $document): void
    {
        $dependent = DB::table('document_links')
            ->join('documents', 'documents.id', '=', 'document_links.source_id')
            ->where('target_id', $document->id)->where('documents.docstatus', 1)
            ->orderBy('documents.id')->value('documents.number');

        abort_if($dependent !== null, 409, "Cancel dependent document {$dependent} first.");
    }
}
