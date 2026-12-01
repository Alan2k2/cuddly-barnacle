<?php

namespace App\Services;

use App\Models\Document;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class FinancialReports
{
    public function profitAndLoss(string $from, string $through): array
    {
        $lines = [];
        $revenue = $expenses = 0;

        foreach ($this->balances($through, $from)->get() as $row) {
            $class = $row->account[0];
            if ($class === '4') {
                $amount = -(int) $row->net;
                $revenue += $amount;
                $lines[] = $this->line($row->account, 'Revenue', $amount);
            } elseif (in_array($class, ['5', '6'], true)) {
                $amount = (int) $row->net;
                $expenses += $amount;
                $lines[] = $this->line($row->account, 'Expenses', $amount);
            }
        }

        return [
            'data' => $lines,
            'from' => $from,
            'as_of' => $through,
            'totals' => [
                $this->total('Revenue', $revenue),
                $this->total('Expenses', $expenses),
                $this->total('Net income', $revenue - $expenses),
            ],
        ];
    }

    public function balanceSheet(string $through): array
    {
        $lines = [];
        $assets = $liabilities = $equity = $earnings = 0;

        foreach ($this->balances($through)->get() as $row) {
            $amount = (int) $row->net;
            switch ($row->account[0]) {
                case '1':
                    $assets += $amount;
                    $lines[] = $this->line($row->account, 'Assets', $amount);
                    break;
                case '2':
                    $liabilities -= $amount;
                    $lines[] = $this->line($row->account, 'Liabilities', -$amount);
                    break;
                case '3':
                    $equity -= $amount;
                    $lines[] = $this->line($row->account, 'Equity', -$amount);
                    break;
                default:
                    $earnings -= $amount;
            }
        }
        $lines[] = $this->line('Accumulated earnings', 'Equity', $earnings);

        return [
            'data' => $lines,
            'as_of' => $through,
            'totals' => [
                $this->total('Assets', $assets),
                $this->total('Liabilities', $liabilities),
                $this->total('Equity including earnings', $equity + $earnings),
                $this->total('Liabilities and equity', $liabilities + $equity + $earnings),
            ],
        ];
    }

    public function cashActivity(string $from, string $through): array
    {
        $activity = DB::table('ledger_entries')
            ->join('documents', 'documents.id', '=', 'ledger_entries.document_id')
            ->where('ledger_entries.account', '1000 Cash')
            ->where('ledger_entries.created_at', '>=', $from)
            ->where('ledger_entries.created_at', '<', $this->end($through))
            ->select('documents.type')
            ->selectRaw('SUM(CASE WHEN amount_cents > 0 THEN amount_cents ELSE 0 END) AS received')
            ->selectRaw('SUM(CASE WHEN amount_cents < 0 THEN -amount_cents ELSE 0 END) AS paid')
            ->groupBy('documents.type')->orderBy('documents.type')->get();
        $received = (int) $activity->sum('received');
        $paid = (int) $activity->sum('paid');
        $opening = (int) DB::table('ledger_entries')->where('account', '1000 Cash')
            ->where('created_at', '<', $from)->sum('amount_cents');

        return [
            'data' => $activity->map(fn ($row) => [
                'label' => config("erp.types.{$row->type}.label", $row->type),
                'received_cents' => (int) $row->received,
                'paid_cents' => (int) $row->paid,
            ])->all(),
            'from' => $from,
            'as_of' => $through,
            'totals' => [
                $this->total('Opening cash', $opening),
                $this->total('Cash received', $received),
                $this->total('Cash paid', $paid),
                $this->total('Closing cash', $opening + $received - $paid),
            ],
        ];
    }

    public function aging(bool $payables, string $through): array
    {
        $account = $payables ? '2000 Accounts Payable' : '1100 Accounts Receivable';
        $invoiceType = $payables ? 'supplier-invoice' : 'sales-invoice';
        $paymentType = $payables ? 'supplier-payment' : 'customer-payment';
        $cutoff = $this->end($through);
        $direction = $payables ? -1 : 1;

        $payments = DB::table('document_links')
            ->join('documents as payments', 'payments.id', '=', 'document_links.source_id')
            ->join('ledger_entries', 'ledger_entries.document_id', '=', 'payments.id')
            ->where('payments.type', $paymentType)->where('document_links.field', 'invoice')
            ->where('ledger_entries.account', $account)->where('ledger_entries.created_at', '<', $cutoff)
            ->select('document_links.target_id')->selectRaw('SUM(ledger_entries.amount_cents) AS net')
            ->groupBy('document_links.target_id');
        $invoices = DB::table('ledger_entries')
            ->join('documents', 'documents.id', '=', 'ledger_entries.document_id')
            ->where('documents.type', $invoiceType)->where('ledger_entries.account', $account)
            ->where('ledger_entries.created_at', '<', $cutoff)
            ->select('documents.id')->selectRaw('SUM(ledger_entries.amount_cents) AS net')
            ->selectRaw('MIN(ledger_entries.created_at) AS first_posted')
            ->groupBy('documents.id');

        $open = DB::query()->fromSub($invoices, 'invoice_amounts')
            ->leftJoinSub($payments, 'payment_amounts', 'payment_amounts.target_id', '=', 'invoice_amounts.id')
            ->whereRaw('((invoice_amounts.net + COALESCE(payment_amounts.net, 0)) * ?) > 0', [$direction]);
        $total = (int) (clone $open)->selectRaw(
            'COALESCE(SUM((invoice_amounts.net + COALESCE(payment_amounts.net, 0)) * ?), 0) AS total',
            [$direction],
        )->value('total');
        $page = $open->join('documents', 'documents.id', '=', 'invoice_amounts.id')
            ->select('documents.id', 'documents.number', 'documents.title', 'documents.custom_data', 'invoice_amounts.first_posted')
            ->selectRaw('((invoice_amounts.net + COALESCE(payment_amounts.net, 0)) * ?) AS outstanding', [$direction])
            ->orderBy('invoice_amounts.first_posted')->orderBy('documents.id')->paginate(25);
        $data = $page->getCollection();
        $fields = $data->mapWithKeys(fn ($row) => [
            $row->id => json_decode($row->custom_data, true, flags: JSON_THROW_ON_ERROR),
        ]);
        $suppliers = $payables ? $this->suppliersForReceipts($fields->pluck('receipt')->all()) : [];
        $data = $data->map(function ($row) use ($through, $payables, $fields, $suppliers) {
            $fields = $fields[$row->id];
            $due = $fields['due_on'] ?? $fields['invoiced_on'] ?? substr($row->first_posted, 0, 10);
            $days = max(0, (int) CarbonImmutable::parse($due)->diffInDays(CarbonImmutable::parse($through), false));

            return [
                'number' => $row->number,
                'party' => $payables ? ($suppliers[$fields['receipt']] ?? $fields['invoice_reference']) : $fields['customer'],
                'title' => $row->title,
                'due_on' => $due,
                'days_overdue' => $days,
                'bucket' => match (true) {
                    $days === 0 => 'Current',
                    $days <= 30 => '1–30 days',
                    $days <= 60 => '31–60 days',
                    $days <= 90 => '61–90 days',
                    default => 'Over 90 days',
                },
                'outstanding_cents' => (int) $row->outstanding,
            ];
        });

        return [
            'data' => $data->all(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'as_of' => $through,
            'totals' => [$this->total('Outstanding', $total)],
        ];
    }

    private function suppliersForReceipts(array $numbers): array
    {
        $receipts = Document::where('type', 'purchase-receipt')->whereIn('number', $numbers)->get();
        $orderNumbers = $receipts->map(fn (Document $document) => $document->custom_data['order_number']);
        $orders = Document::where('type', 'purchase-order')->whereIn('number', $orderNumbers)
            ->get()->keyBy('number');

        return $receipts->mapWithKeys(fn (Document $document) => [
            $document->number => $orders->get($document->custom_data['order_number'])?->custom_data['supplier'],
        ])->all();
    }

    private function balances(string $through, ?string $from = null): Builder
    {
        return DB::table('ledger_entries')
            ->where('created_at', '<', $this->end($through))
            ->when($from !== null, fn ($query) => $query->where('created_at', '>=', $from))
            ->select('account')->selectRaw('SUM(amount_cents) AS net')
            ->groupBy('account')->orderBy('account');
    }

    private function end(string $date): string
    {
        return CarbonImmutable::parse($date)->addDay()->toDateString();
    }

    private function line(string $label, string $group, int $amount): array
    {
        return ['label' => $label, 'group' => $group, 'amount_cents' => $amount];
    }

    private function total(string $label, int $amount): array
    {
        return ['label' => $label, 'amount_cents' => $amount];
    }
}
