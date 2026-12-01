<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinancialReportsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['erp.workspace_key' => str_repeat('t', 32)]);
        $this->withToken(str_repeat('t', 32));
    }

    public function test_reversals_and_tax_are_reported_at_the_correct_dates(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 10)->startOfDay());
        $invoice = $this->postDocument('sales-invoice', [
            'customer' => 'Example Co', 'amount_cents' => 10000, 'tax_bps' => 1800, 'due_on' => '2026-10-15',
        ]);

        $this->travelTo(now()->setDate(2026, 11, 1)->startOfDay());
        $payment = $this->postDocument('customer-payment', [
            'invoice' => $invoice['number'], 'amount_cents' => 5000, 'received_on' => '2026-11-01', 'reference' => 'PART',
        ]);
        $this->getJson('/api/reports/receivables?as_of=2026-10-31')->assertOk()
            ->assertJsonPath('data.0.outstanding_cents', 11800)->assertJsonPath('data.0.days_overdue', 16);
        $this->getJson('/api/reports/receivables?as_of=2026-11-25')->assertOk()
            ->assertJsonPath('data.0.outstanding_cents', 6800)->assertJsonPath('data.0.bucket', '31–60 days')
            ->assertJsonPath('totals.0.amount_cents', 6800);
        $this->getJson('/api/reports/profit-loss?from=2026-10-01&as_of=2026-10-31')
            ->assertOk()->assertJsonPath('totals.2.amount_cents', 10000);
        $this->getJson('/api/reports/balance-sheet?as_of=2026-11-30')
            ->assertOk()->assertJsonPath('totals.0.amount_cents', 11800)->assertJsonPath('totals.3.amount_cents', 11800);
        $this->getJson('/api/reports/cash-activity?from=2026-11-01&as_of=2026-11-30')
            ->assertOk()->assertJsonPath('totals.1.amount_cents', 5000);

        $this->travelTo(now()->setDate(2026, 12, 1)->startOfDay());
        $this->postJson("/api/documents/{$payment['id']}/cancel")->assertOk();
        $this->postJson("/api/documents/{$invoice['id']}/cancel")->assertOk();
        $this->getJson('/api/reports/receivables?as_of=2026-12-01')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/reports/receivables?as_of=2026-11-30')->assertOk()->assertJsonPath('totals.0.amount_cents', 6800);
    }

    public function test_payables_and_stock_ledger_display_linked_transactions(): void
    {
        $order = $this->postDocument('purchase-order', [
            'supplier' => 'Example Supplier', 'sku' => 'TEST', 'warehouse' => 'MAIN', 'quantity' => 9,
        ]);
        $receipt = $this->postDocument('purchase-receipt', ['order_number' => $order['number'], 'quantity' => 9]);
        $invoice = $this->postDocument('supplier-invoice', [
            'receipt' => $receipt['number'], 'invoice_reference' => 'INVOICE-1',
            'invoiced_on' => '2026-11-01', 'amount_cents' => 6500,
        ]);
        $this->postDocument('supplier-payment', [
            'invoice' => $invoice['number'], 'amount_cents' => 1500, 'paid_on' => '2026-12-01', 'reference' => 'PAY-1',
        ]);
        $this->getJson('/api/reports/payables')->assertOk()->assertJsonPath('data.0.party', 'Example Supplier')
            ->assertJsonPath('data.0.outstanding_cents', 5000)->assertJsonPath('totals.0.amount_cents', 5000);
        $this->getJson('/api/stock-ledger?sku=test&warehouse=main')->assertOk()
            ->assertJsonPath('data.0.number', $receipt['number'])->assertJsonPath('data.0.quantity', 9);
        $this->getJson('/api/stock-ledger?sku=UNRELATED')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/reports/profit-loss?from=2026-12-12&as_of=2026-12-01')->assertUnprocessable();
    }

    private function postDocument(string $type, array $fields): array
    {
        $draft = $this->postJson("/api/types/{$type}/documents", ['title' => $type, 'custom_data' => $fields])
            ->assertCreated()->json();

        return $this->postJson("/api/documents/{$draft['id']}/submit")->assertOk()->json();
    }
}
