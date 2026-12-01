<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Services\DocumentCatalog;
use App\Services\DocumentLifecycle;
use App\Services\GeneralLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DocumentController extends Controller
{
    public function __construct(
        private readonly DocumentCatalog $catalog,
        private readonly DocumentLifecycle $lifecycle,
        private readonly GeneralLedger $financials,
    ) {}

    public function types(): array
    {
        return $this->catalog->types();
    }

    public function workspace(): array
    {
        return $this->catalog->workspace();
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'type' => ['nullable', 'string', 'max:40'],
            'q' => ['nullable', 'string', 'max:160'],
            'status' => ['nullable', 'integer', 'between:0,2'],
        ]);

        return response()->json(Document::query()
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when(isset($filters['status']), fn ($query) => $query->where('docstatus', $filters['status']))
            ->when($filters['q'] ?? null, fn ($query, $term) => $query->where(function ($match) use ($term) {
                $match->whereLike('title', "%{$term}%")->orWhereLike('number', "%{$term}%");
            }))
            ->latest('id')->paginate(25));
    }

    public function store(Request $request, string $type): JsonResponse
    {
        return response()->json($this->lifecycle->create($type, $request->all()), 201);
    }

    public function update(Request $request, int $id): Document
    {
        return $this->lifecycle->update($id, $request->all());
    }

    public function submit(int $id): Document
    {
        return $this->lifecycle->submit($id);
    }

    public function cancel(int $id): Document
    {
        return $this->lifecycle->cancel($id);
    }

    public function amend(int $id): JsonResponse
    {
        return response()->json($this->lifecycle->amend($id), 201);
    }

    public function ledger(): JsonResponse
    {
        return response()->json($this->financials->entries());
    }

    public function trialBalance(): JsonResponse
    {
        return response()->json($this->financials->trialBalance());
    }

    public function stockBalances(): JsonResponse
    {
        return response()->json(DB::table('stock_balances')
            ->orderBy('sku')->orderBy('warehouse')->paginate(25));
    }
}
