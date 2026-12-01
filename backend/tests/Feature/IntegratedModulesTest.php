<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class IntegratedModulesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['erp.workspace_key' => str_repeat('t', 32)]);
        $this->withToken(str_repeat('t', 32));
    }

    public function test_taxable_sales_allow_gross_settlement_and_reverse_tax(): void
    {
        $invoice = $this->posted('sales-invoice', ['customer' => 'Example', 'amount_cents' => 10003, 'tax_bps' => 1800]);
        $this->ledger($invoice, [
            '1100 Accounts Receivable' => 11804,
            '4000 Sales Revenue' => -10003,
            '2100 Sales Tax Payable' => -1801,
        ]);

        $payment = $this->posted('customer-payment', [
            'invoice' => $invoice['number'], 'amount_cents' => 11804, 'received_on' => '2026-12-01', 'reference' => 'Receipt',
        ]);
        $extra = $this->draft('customer-payment', [
            'invoice' => $invoice['number'], 'amount_cents' => 1, 'received_on' => '2026-12-02', 'reference' => 'Extra',
        ]);
        $this->transition($extra, 'submit')->assertConflict();
        $this->transition($payment, 'cancel')->assertOk();
        $this->transition($invoice, 'cancel')->assertOk();
        $this->getJson('/api/trial-balance')->assertJsonPath('debit_cents', 0)->assertJsonPath('credit_cents', 0);
    }

    public function test_supplier_settlement_preserves_receipt_and_payable_dependencies(): void
    {
        $receipt = $this->receipt('COMP', 20);
        $billData = [
            'receipt' => $receipt['number'], 'invoice_reference' => 'BILL-1', 'invoiced_on' => '2026-12-01', 'amount_cents' => 8000,
        ];
        $bill = $this->posted('supplier-invoice', $billData);
        $duplicate = $this->draft('supplier-invoice', $billData);
        $this->transition($duplicate, 'submit')->assertConflict();
        $this->ledger($bill, ['6000 Operating Expenses' => 8000, '2000 Accounts Payable' => -8000]);

        $payment = $this->posted('supplier-payment', [
            'invoice' => $bill['number'], 'paid_on' => '2026-12-02', 'reference' => 'P-01', 'amount_cents' => 4500,
        ]);
        $this->ledger($payment, ['2000 Accounts Payable' => 4500, '1000 Cash' => -4500]);
        $overage = $this->draft('supplier-payment', [
            'invoice' => $bill['number'], 'paid_on' => '2026-12-02', 'reference' => 'P-02', 'amount_cents' => 3501,
        ]);
        $this->transition($overage, 'submit')->assertConflict();
        $this->transition($receipt, 'cancel')->assertConflict();
        $this->transition($bill, 'cancel')->assertConflict();
        $this->transition($payment, 'cancel')->assertOk();
        $this->transition($bill, 'cancel')->assertOk();
        $this->transition($receipt, 'cancel')->assertOk();
    }

    public function test_payroll_prevents_overlap_and_pays_only_net_take_home(): void
    {
        $employee = $this->posted('employee', ['department' => 'Operations', 'position' => 'Operator', 'hired_on' => '2026-10-01']);
        $data = [
            'employee' => $employee['number'], 'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
            'amount_cents' => 150000, 'withholding_cents' => 25000,
        ];
        $payroll = $this->posted('payroll-entry', $data);
        $duplicate = $this->draft('payroll-entry', $data);
        $this->transition($duplicate, 'submit')->assertConflict();
        $this->ledger($payroll, [
            '6100 Payroll Expense' => 150000, '2200 Payroll Payable' => -125000, '2210 Payroll Withholdings Payable' => -25000,
        ]);
        $paymentData = ['payroll' => $payroll['number'], 'paid_on' => '2026-12-01', 'reference' => 'NET'];
        $extra = $this->draft('payroll-payment', $paymentData + ['amount_cents' => 125001]);
        $this->transition($extra, 'submit')->assertConflict();
        $payment = $this->posted('payroll-payment', $paymentData + ['amount_cents' => 125000]);
        $this->ledger($payment, ['2200 Payroll Payable' => 125000, '1000 Cash' => -125000]);
    }

    public function test_asset_depreciation_respects_residual_value_and_posting_periods(): void
    {
        $asset = $this->posted('asset', ['asset_tag' => 'A-01', 'location' => 'Warehouse', 'acquired_on' => '2026-10-01']);
        $capital = $this->posted('asset-capitalization', [
            'asset' => $asset['number'], 'capitalized_on' => '2026-10-01', 'amount_cents' => 10000, 'salvage_cents' => 2000,
        ]);
        $first = $this->posted('asset-depreciation', [
            'capitalization' => $capital['number'], 'amount_cents' => 6000, 'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
        ]);
        $this->ledger($first, ['6200 Depreciation Expense' => 6000, '1590 Accumulated Depreciation' => -6000]);
        $over = $this->draft('asset-depreciation', [
            'capitalization' => $capital['number'], 'amount_cents' => 2001, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
        ]);
        $this->transition($over, 'submit')->assertConflict();
        $this->transition($capital, 'cancel')->assertConflict();
        $this->transition($first, 'cancel')->assertOk();
        $this->transition($over, 'submit')->assertOk();
    }

    public function test_stock_transfer_and_production_post_and_reverse_both_bins(): void
    {
        $this->receipt('COMP', 20);
        $transfer = $this->posted('stock-transfer', [
            'sku' => 'COMP', 'from_warehouse' => 'MAIN', 'to_warehouse' => 'FLOOR', 'quantity' => 10,
        ]);
        $bom = $this->posted('bill-of-materials', ['finished_sku' => 'FIN', 'component_sku' => 'COMP', 'component_qty' => 2]);
        $order = $this->posted('work-order', ['bom' => $bom['number'], 'quantity' => 10, 'due_on' => '2026-12-04']);
        $fields = ['work_order' => $order['number'], 'completed_on' => '2026-12-02', 'warehouse' => 'FLOOR'];
        $tooMany = $this->draft('production-run', $fields + ['quantity' => 6]);
        $this->transition($tooMany, 'submit')->assertConflict();
        $this->assertDatabaseMissing('stock_movements', ['document_id' => $tooMany['id']]);
        $this->assertDatabaseMissing('document_links', ['source_id' => $tooMany['id']]);

        $run = $this->posted('production-run', $fields + ['quantity' => 5]);
        $this->assertDatabaseHas('stock_balances', ['sku' => 'FIN', 'warehouse' => 'FLOOR', 'quantity' => 5]);
        $this->transition($transfer, 'cancel')->assertConflict();
        $this->transition($run, 'cancel')->assertOk();
        $this->transition($transfer, 'cancel')->assertOk();
        $this->assertDatabaseHas('stock_balances', ['sku' => 'FIN', 'warehouse' => 'FLOOR', 'quantity' => 0]);
        $this->assertDatabaseHas('stock_balances', ['sku' => 'COMP', 'warehouse' => 'MAIN', 'quantity' => 20]);
        $this->assertDatabaseHas('stock_balances', ['sku' => 'COMP', 'warehouse' => 'FLOOR', 'quantity' => 0]);
    }

    public function test_pos_closing_posts_variance_and_freezes_shift_sales(): void
    {
        $shift = $this->posted('pos-shift', [
            'register' => 'REG-1', 'operator' => 'Example', 'shift_date' => '2026-12-01', 'opening_cash_cents' => 2000,
        ]);
        $saleData = ['shift' => $shift['number'], 'item' => 'Item', 'amount_cents' => 10000];
        $sale = $this->posted('pos-sale', $saleData);
        $closing = $this->posted('pos-closing', ['shift' => $shift['number'], 'counted_cash_cents' => 11900]);
        $this->assertSame(['expected_cash_cents' => 12000, 'counted_cash_cents' => 11900, 'variance_cents' => -100], $closing['posting_data']);
        $this->ledger($closing, ['1000 Cash' => -100, '6900 Cash Over and Short' => 100]);

        $extra = $this->draft('pos-sale', $saleData);
        $this->transition($extra, 'submit')->assertConflict();
        $this->transition($sale, 'cancel')->assertConflict();
        $this->transition($closing, 'cancel')->assertOk();
        $this->ledger($closing, ['1000 Cash' => 100, '6900 Cash Over and Short' => -100]);
        $this->transition($extra, 'submit')->assertOk();
    }

    private function ledger(array $document, array $balances): void
    {
        foreach ($balances as $account => $amount) {
            $this->assertDatabaseHas('ledger_entries', [
                'document_id' => $document['id'], 'account' => $account, 'amount_cents' => $amount,
            ]);
        }
    }

    private function receipt(string $sku, int $quantity): array
    {
        $order = $this->posted('purchase-order', [
            'supplier' => 'Example', 'sku' => $sku, 'warehouse' => 'MAIN', 'quantity' => $quantity,
        ]);

        return $this->posted('purchase-receipt', ['order_number' => $order['number'], 'quantity' => $quantity]);
    }

    private function posted(string $type, array $fields): array
    {
        $document = $this->draft($type, $fields);

        return $this->transition($document, 'submit')->assertOk()->json();
    }

    private function draft(string $type, array $fields): array
    {
        return $this->postJson("/api/types/{$type}/documents", [
            'title' => $type, 'custom_data' => $fields,
        ])->assertCreated()->json();
    }

    private function transition(array $document, string $action): TestResponse
    {
        return $this->postJson("/api/documents/{$document['id']}/{$action}");
    }
}
