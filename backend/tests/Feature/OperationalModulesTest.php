<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class OperationalModulesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['erp.workspace_key' => str_repeat('t', 32)]);
        $this->withToken(str_repeat('t', 32));
    }

    public function test_procurement_award_requires_matching_quote_and_one_order_per_request(): void
    {
        $bin = ['sku' => 'PAPER', 'warehouse' => 'MAIN', 'quantity' => 10];
        $request = $this->posted('purchase-requisition', $bin + ['needed_on' => '2099-12-25', 'purpose' => 'Print run']);
        $rfq = $this->posted('request-for-quotation', ['requisition' => $request['number'], 'closes_on' => '2099-12-10']);
        $quoteFields = ['rfq' => $rfq['number'], 'unit_price_cents' => 100, 'valid_until' => '2099-12-20', 'lead_days' => 0];
        $quoteA = $this->posted('supplier-quote', $quoteFields + ['supplier' => 'Vendor A']);
        $quoteB = $this->posted('supplier-quote', $quoteFields + ['supplier' => 'Vendor B']);
        $this->assertSame(1000, $quoteA['posting_data']['quote_total_cents']);

        $wrong = $this->draft('purchase-order', $bin + ['supplier' => 'Vendor B', 'supplier_quote' => $quoteA['number']]);
        $this->transition($wrong, 'submit')->assertConflict();
        $order = $this->posted('purchase-order', $bin + ['supplier' => 'Vendor A', 'supplier_quote' => $quoteA['number']]);
        $second = $this->draft('purchase-order', $bin + ['supplier' => 'Vendor B', 'supplier_quote' => $quoteB['number']]);
        $this->transition($second, 'submit')->assertConflict();
        $this->transition($quoteA, 'cancel')->assertConflict();
        $this->transition($order, 'cancel')->assertOk();
        $this->transition($second, 'submit')->assertOk();
    }

    public function test_reorder_alert_uses_live_quantities_and_reopens_after_reversal(): void
    {
        $bin = ['sku' => 'PAPER', 'warehouse' => 'MAIN'];
        $rule = $this->posted('reorder-rule', $bin + ['minimum' => 2, 'target' => 10]);
        $duplicate = $this->draft('reorder-rule', $bin + ['minimum' => 3, 'target' => 9]);
        $this->transition($duplicate, 'submit')->assertConflict();
        $this->getJson('/api/reorder-alerts')->assertOk()->assertJsonPath('data.0.suggested_quantity', 10);

        $order = $this->posted('purchase-order', $bin + ['supplier' => 'Vendor', 'quantity' => 4]);
        $receipt = $this->posted('purchase-receipt', ['order_number' => $order['number'], 'quantity' => 4]);
        $this->getJson('/api/reorder-alerts')->assertJsonCount(0, 'data');

        $this->transition($receipt, 'cancel')->assertOk();
        $this->getJson('/api/reorder-alerts')->assertJsonPath('data.0.on_hand', 0);
        $this->transition($rule, 'cancel')->assertOk();
        $this->transition($duplicate, 'submit')->assertOk();
        $this->getJson('/api/reorder-alerts')->assertJsonPath('data.0.suggested_quantity', 9);
    }

    public function test_estimates_snapshot_costs_and_print_requires_approved_revision(): void
    {
        $estimate = $this->posted('print-estimate', [
            'run_quantity' => 999, 'sheet_yield' => 2, 'spoilage_bps' => 1000, 'paper_gsm' => 100,
            'paper_cents_per_kg' => 200, 'sheet_area_cm2' => 1000, 'ink_coverage_bps' => 5000,
            'ink_cents_full_sheet' => 10, 'plates_cents' => 500, 'die_cut_cents' => 0, 'markup_bps' => 2000,
        ]);
        $this->assertSame(550, $estimate['posting_data']['required_sheets']);
        $this->assertSame(5220, $estimate['posting_data']['quote_total_cents']);
        $proof = ['estimate' => $estimate['number'], 'proof_reference' => 'PROOF', 'decided_on' => '2026-12-01'];
        $rejected = $this->posted('print-proof', $proof + ['revision' => 'V1', 'decision' => 'Changes requested']);
        $approved = $this->posted('print-proof', $proof + ['revision' => 'V2', 'decision' => 'Approved']);
        $job = ['press' => 'PRESS', 'starts_on' => '2026-12-03', 'good_copies' => 999, 'scrap_sheets' => 10];
        $blocked = $this->draft('print-run', $job + ['proof' => $rejected['number']]);
        $this->transition($blocked, 'submit')->assertConflict();
        $this->posted('print-run', $job + ['proof' => $approved['number']]);
    }

    public function test_milestone_billing_and_design_approval_use_submitted_records(): void
    {
        $project = $this->posted('project', ['owner' => 'Example', 'starts_on' => '2026-12-01', 'ends_on' => '2027-01-01']);
        $bid = $this->posted('construction-bid', [
            'project' => $project['number'], 'materials_cents' => 10000, 'labor_cents' => 5000,
            'equipment_cents' => 5000, 'markup_bps' => 1000,
        ]);
        $this->assertSame(22000, $bid['posting_data']['quote_total_cents']);

        $milestone = $this->posted('project-milestone', [
            'project' => $project['number'], 'customer' => 'Client', 'due_on' => '2026-12-10', 'amount_cents' => 9000,
        ]);
        $signoff = $this->posted('milestone-signoff', [
            'milestone' => $milestone['number'], 'accepted_by' => 'Client', 'accepted_on' => '2026-12-10', 'reference' => 'SIGN',
        ]);
        $data = ['customer' => 'Client', 'milestone' => $signoff['number']];
        $wrong = $this->draft('sales-invoice', $data + ['amount_cents' => 8000]);
        $this->transition($wrong, 'submit')->assertConflict();
        $this->posted('sales-invoice', $data + ['amount_cents' => 9000]);
        $duplicate = $this->draft('sales-invoice', $data + ['amount_cents' => 9000]);
        $this->transition($duplicate, 'submit')->assertConflict();

        $selection = $this->posted('design-selection', [
            'project' => $project['number'], 'category' => 'Furniture', 'design_reference' => 'BOARD',
            'specification' => 'Desk', 'trade_cost_cents' => 20000, 'markup_bps' => 1500,
        ]);
        $this->assertSame(23000, $selection['posting_data']['quote_total_cents']);
        $approval = $this->posted('selection-decision', [
            'selection' => $selection['number'], 'decided_on' => '2026-12-02', 'client' => 'Client',
            'decision' => 'Approved', 'comment' => 'Approved design',
        ]);
        $this->posted('fixture-sourcing', [
            'approval' => $approval['number'], 'supplier' => 'Studio', 'supplier_reference' => 'SO-1', 'delivery_on' => '2026-12-20',
        ]);
    }

    public function test_attendance_is_unique_per_employee_and_date(): void
    {
        $employee = $this->posted('employee', ['department' => 'Print', 'position' => 'Operator', 'hired_on' => '2026-12-01']);
        $fields = ['employee' => $employee['number'], 'status' => 'Present', 'minutes' => 480];
        $this->posted('attendance', $fields + ['work_date' => '2026-12-03']);
        $duplicate = $this->draft('attendance', $fields + ['work_date' => '2026-12-03']);
        $this->transition($duplicate, 'submit')->assertConflict();
        $this->posted('attendance', $fields + ['work_date' => '2026-12-04']);
    }

    private function posted(string $type, array $fields): array
    {
        return $this->transition($this->draft($type, $fields), 'submit')->assertOk()->json();
    }

    private function draft(string $type, array $fields): array
    {
        return $this->postJson("/api/types/{$type}/documents", ['title' => $type, 'custom_data' => $fields])
            ->assertCreated()->json();
    }

    private function transition(array $document, string $action): TestResponse
    {
        return $this->postJson("/api/documents/{$document['id']}/{$action}");
    }
}
