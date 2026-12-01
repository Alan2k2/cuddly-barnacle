<?php

namespace App\Services;

use App\Models\Document;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class GeneralLedger implements DocumentPosting
{
    public function submit(Document $document, array $definition): void
    {
        $accounts = $definition['accounts'] ?? [];
        if (isset($definition['account_fields'])) {
            [$debit, $credit] = $definition['account_fields'];
            $accounts = [$document->custom_data[$debit], $document->custom_data[$credit]];
        }

        if ($accounts === []) {
            return;
        }

        $amount = $document->custom_data['amount_cents'];
        $tax = intdiv($amount * ($document->custom_data['tax_bps'] ?? 0) + 5000, 10000);
        $withholding = $document->custom_data['withholding_cents'] ?? 0;
        $this->post($document, $accounts[0], $amount + $tax);
        if ($amount > $withholding) {
            $this->post($document, $accounts[1], $withholding - $amount);
        }
        if ($tax > 0) {
            $this->post($document, $definition['sales_tax_account'], -$tax);
        }
        if ($withholding > 0) {
            $this->post($document, $definition['withholding_account'], -$withholding);
        }
    }

    public function cancel(Document $document): void
    {
        $entries = DB::table('ledger_entries')->where('document_id', $document->id)->get();

        foreach ($entries as $entry) {
            $this->post($document, $entry->account, -$entry->amount_cents, $entry->id);
        }
    }

    public function postPair(Document $document, string $debit, string $credit, int $amount): void
    {
        if ($amount === 0) {
            return;
        }

        $this->post($document, $debit, $amount);
        $this->post($document, $credit, -$amount);
    }

    public function entries(): LengthAwarePaginator
    {
        return DB::table('ledger_entries')
            ->join('documents', 'documents.id', '=', 'ledger_entries.document_id')
            ->select('ledger_entries.*', 'documents.number')
            ->orderByDesc('ledger_entries.id')->paginate(25);
    }

    public function trialBalance(): array
    {
        $accounts = DB::table('ledger_entries')
            ->select('account')
            ->selectRaw('SUM(amount_cents) AS net_cents')
            ->groupBy('account')->orderBy('account')->get()
            ->map(function ($row) {
                $net = (int) $row->net_cents;

                return [
                    'account' => $row->account,
                    'debit_cents' => max($net, 0),
                    'credit_cents' => max(-$net, 0),
                ];
            });

        return [
            'data' => $accounts->all(),
            'debit_cents' => $accounts->sum('debit_cents'),
            'credit_cents' => $accounts->sum('credit_cents'),
        ];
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
