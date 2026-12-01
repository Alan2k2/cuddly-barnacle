<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Services\StockPosting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DocumentController extends Controller
{
    public function __construct(private readonly StockPosting $stock) {}

    public function types(): array
    {
        return config('erp.types');
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['type' => ['nullable', 'string', 'max:40'], 'q' => ['nullable', 'string', 'max:160']]);

        return response()->json(Document::query()
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when($filters['q'] ?? null, fn ($query, $term) => $query->where(function ($match) use ($term) {
                $match->whereLike('title', "%{$term}%")->orWhereLike('number', "%{$term}%");
            }))
            ->latest('id')->paginate(25));
    }

    public function store(Request $request, string $type): JsonResponse
    {
        $definition = $this->definition($type);
        $data = $this->validateDocument($request, $definition);
        $document = DB::transaction(fn () => $this->createDraft($type, $definition, $data), 3);

        return response()->json($document, 201);
    }

    public function update(Request $request, int $id): Document
    {
        return DB::transaction(function () use ($request, $id) {
            $document = $this->lock($id, 0);
            $document->update($this->validateDocument($request, $this->definition($document->type)));

            return $document;
        }, 3);
    }

    public function submit(int $id): Document
    {
        return DB::transaction(function () use ($id) {
            $document = $this->lock($id, 0);
            $this->stock->submit($document);
            $accounts = $this->definition($document->type)['accounts'] ?? [];

            if ($accounts !== []) {
                $amount = $document->custom_data['amount_cents'];
                $this->post($document, $accounts[0], $amount);
                $this->post($document, $accounts[1], -$amount);
            }

            $document->update(['docstatus' => 1]);

            return $document;
        }, 3);
    }

    public function cancel(int $id): Document
    {
        return DB::transaction(function () use ($id) {
            $document = $this->lock($id, 1);
            $this->stock->cancel($document);
            $entries = DB::table('ledger_entries')->where('document_id', $id)->get();

            foreach ($entries as $entry) {
                $this->post($document, $entry->account, -$entry->amount_cents, $entry->id);
            }

            $document->update(['docstatus' => 2]);

            return $document;
        }, 3);
    }

    public function amend(int $id): JsonResponse
    {
        $amendment = DB::transaction(function () use ($id) {
            $document = $this->lock($id, 2);
            abort_if(Document::where('amends_id', $id)->exists(), 409, 'This document already has an amendment.');

            return $this->createDraft($document->type, $this->definition($document->type), [
                'title' => $document->title,
                'custom_data' => $document->custom_data,
                'amends_id' => $id,
            ]);
        }, 3);

        return response()->json($amendment, 201);
    }

    public function ledger(): JsonResponse
    {
        return response()->json(DB::table('ledger_entries')
            ->join('documents', 'documents.id', '=', 'ledger_entries.document_id')
            ->select('ledger_entries.*', 'documents.number')
            ->orderByDesc('ledger_entries.id')->paginate(25));
    }

    public function stockBalances(): JsonResponse
    {
        return response()->json(DB::table('stock_balances')
            ->orderBy('sku')->orderBy('warehouse')->paginate(25));
    }

    private function createDraft(string $type, array $definition, array $data): Document
    {
        $series = $definition['prefix'].'-'.now()->year;
        DB::table('naming_series')->insertOrIgnore(['series' => $series]);
        $sequence = DB::table('naming_series')->where('series', $series);
        $next = $sequence->lockForUpdate()->first()->last_number + 1;
        $sequence->update(['last_number' => $next]);

        return Document::create($data + [
            'type' => $type,
            'number' => sprintf('%s-%05d', $series, $next),
            'docstatus' => 0,
        ]);
    }

    private function definition(string $type): array
    {
        $definition = $this->types()[$type] ?? null;
        abort_if($definition === null, 404, 'Unknown document type.');

        return $definition;
    }

    private function validateDocument(Request $request, array $definition): array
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
                    'code' => ['string', 'max:64', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/'],
                    default => ['string', 'max:160'],
                },
            ];
        }

        $data = $request->validate($rules);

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

    private function lock(int $id, int $status): Document
    {
        $document = Document::lockForUpdate()->findOrFail($id);
        abort_unless($document->docstatus === $status, 409, 'This action is unavailable in the current document status.');

        return $document;
    }

    private function post(Document $document, string $account, int $amount, ?int $reverses = null): void
    {
        DB::table('ledger_entries')->insert([
            'document_id' => $document->id,
            'account' => $account,
            'amount_cents' => $amount,
            'reverses_id' => $reverses,
            'created_at' => now(),
        ]);
    }
}
