<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DocumentLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['erp.workspace_key' => str_repeat('t', 32)]);
    }

    public function test_a_workspace_key_is_required(): void
    {
        $this->getJson('/api/types')->assertUnauthorized();
        $this->withToken(str_repeat('x', 32))->getJson('/api/ledger')->assertUnauthorized();
    }

    public function test_invoice_postings_are_balanced_and_cancelled_with_reversals(): void
    {
        $this->withToken(str_repeat('t', 32))->getJson('/api/types')->assertOk()->assertJsonPath('sales-invoice.label', 'Sales Invoice');
        $path = '/api/types/sales-invoice/documents';
        $invoice = ['title' => 'Order 24', 'custom_data' => ['customer' => 'Example Co', 'amount_cents' => 12550]];
        $draft = $this->postJson($path, $invoice)->assertCreated()->assertJsonPath('docstatus', 0)->json();
        $id = $draft['id'];
        $document = "/api/documents/{$id}";

        $this->assertDatabaseCount('ledger_entries', 0);
        $this->postJson($path, ['title' => 'Invalid', 'custom_data' => ['customer' => 'Example Co', 'amount_cents' => -5]])->assertUnprocessable();
        $this->getJson('/api/documents?type=sales-invoice&q=Order')->assertJsonPath('total', 1);
        $this->postJson("{$document}/submit")->assertOk()->assertJsonPath('docstatus', 1);
        $this->postJson("{$document}/submit")->assertConflict();
        $this->putJson($document, $invoice)->assertConflict();
        $this->assertDatabaseHas('ledger_entries', ['document_id' => $id, 'account' => '1100 Accounts Receivable', 'amount_cents' => 12550]);
        $this->assertDatabaseHas('ledger_entries', ['document_id' => $id, 'account' => '4000 Sales Revenue', 'amount_cents' => -12550]);

        $this->postJson("{$document}/cancel")->assertOk()->assertJsonPath('docstatus', 2);
        $this->postJson("{$document}/cancel")->assertConflict();
        $this->getJson('/api/ledger')->assertOk()->assertJsonPath('total', 4);
        $entries = DB::table('ledger_entries')->where('document_id', $id)->get()->keyBy('id');
        foreach ($entries->whereNotNull('reverses_id') as $reversal) {
            $original = $entries[$reversal->reverses_id];
            $this->assertSame($original->account, $reversal->account);
            $this->assertSame(-(int) $original->amount_cents, (int) $reversal->amount_cents);
        }
        $this->assertCount(2, $entries->whereNotNull('reverses_id'));

        $amendment = $this->postJson("{$document}/amend")->assertCreated()->assertJsonPath('amends_id', $id)->assertJsonPath('docstatus', 0)->json();
        $this->assertNotSame($draft['number'], $amendment['number']);
        $this->postJson("{$document}/amend")->assertConflict();
    }
}
