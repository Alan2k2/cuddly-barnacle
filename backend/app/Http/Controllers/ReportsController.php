<?php

namespace App\Http\Controllers;

use App\Services\FinancialReports;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class ReportsController extends Controller
{
    public function finance(string $report, Request $request, FinancialReports $reports): array
    {
        $dates = $request->validate([
            'as_of' => ['sometimes', 'required', 'date_format:Y-m-d', 'before:9999-12-31'],
            'from' => ['sometimes', 'required', 'date_format:Y-m-d'],
        ]);
        $through = $dates['as_of'] ?? now()->toDateString();
        $from = $dates['from'] ?? substr($through, 0, 4).'-01-01';
        abort_if($from > $through, 422, 'The start date must be on or before the end date.');

        return DB::transaction(fn () => match ($report) {
            'profit-loss' => $reports->profitAndLoss($from, $through),
            'balance-sheet' => $reports->balanceSheet($through),
            'cash-activity' => $reports->cashActivity($from, $through),
            'receivables' => $reports->aging(false, $through),
            'payables' => $reports->aging(true, $through),
            default => abort(404),
        });
    }

    public function stockLedger(Request $request): LengthAwarePaginator
    {
        $filters = $request->validate([
            'sku' => ['nullable', 'string', 'max:64'],
            'warehouse' => ['nullable', 'string', 'max:64'],
        ]);

        return DB::table('stock_movements')
            ->join('documents', 'documents.id', '=', 'stock_movements.document_id')
            ->select('stock_movements.*', 'documents.number')
            ->when(isset($filters['sku']), fn ($query) => $query->where('sku', strtoupper($filters['sku'])))
            ->when(isset($filters['warehouse']), fn ($query) => $query->where('warehouse', strtoupper($filters['warehouse'])))
            ->orderByDesc('stock_movements.id')->paginate(25);
    }
}
