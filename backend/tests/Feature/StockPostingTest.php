<?php

namespace Tests\Feature;

use App\Models\Document;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockPostingTest extends TestCase
{
    use RefreshDatabase;

    public function test_partial_purchase_receipts_stock_issues_and_reversals(): void
    {
        config(['erp.workspace_key' => str_repeat('t', 32)]);
        $this->withToken(str_repeat('t', 32));

        $item = ['sku' => 'part-a', 'warehouse' => 'wh-01'];
        $order = $this->draft('purchase-order', $item + ['supplier' => 'Example', 'quantity' => 10]);
        $receipt = $this->draft('purchase-receipt', ['order_number' => strtolower($order['number']), 'quantity' => 7]);
        $issue = $this->draft('stock-issue', $item + ['quantity' => 5]);

        $this->postJson("/api/documents/{$receipt['id']}/submit")->assertConflict();
        $this->postJson("/api/documents/{$issue['id']}/submit")->assertConflict();
        $this->assertDatabaseCount('stock_movements', 0);
        $this->postJson("/api/documents/{$order['id']}/submit")->assertOk();
        $this->postJson("/api/documents/{$receipt['id']}/submit")->assertOk();

        $overage = $this->draft('purchase-receipt', ['order_number' => $order['number'], 'quantity' => 4]);
        $this->postJson("/api/documents/{$overage['id']}/submit")->assertConflict();
        $this->postJson("/api/documents/{$issue['id']}/submit")->assertOk();
        $this->getJson('/api/stock-balances')->assertOk()
            ->assertJsonPath('data.0.sku', 'PART-A')->assertJsonPath('data.0.quantity', 2);

        $this->postJson("/api/documents/{$order['id']}/cancel")->assertConflict();
        $this->postJson("/api/documents/{$receipt['id']}/cancel")->assertConflict();
        $this->postJson("/api/documents/{$issue['id']}/cancel")->assertOk();
        $this->postJson("/api/documents/{$receipt['id']}/cancel")->assertOk();
        $this->postJson("/api/documents/{$order['id']}/cancel")->assertOk();

        $this->assertDatabaseCount('stock_movements', 4);
        $this->getJson('/api/stock-balances')->assertJsonPath('data.0.quantity', 0);
    }

    public function test_legacy_purchase_order_drafts_can_be_completed_before_submission(): void
    {
        config(['erp.workspace_key' => str_repeat('t', 32)]);
        $this->withToken(str_repeat('t', 32));
        $order = Document::create([
            'type' => 'purchase-order',
            'number' => 'PO-LEGACY',
            'title' => 'Existing draft',
            'custom_data' => ['reference' => 'PO-OLD'],
            'docstatus' => 0,
        ]);
        $submit = "/api/documents/{$order->id}/submit";

        $this->postJson($submit)->assertUnprocessable();
        $this->putJson("/api/documents/{$order->id}", [
            'title' => $order->title,
            'custom_data' => ['sku' => 'ITEM', 'warehouse' => 'MAIN', 'quantity' => 2, 'supplier' => 'Example'],
        ])->assertOk();
        $this->postJson($submit)->assertOk();
    }

    private function draft(string $type, array $fields): array
    {
        return $this->postJson("/api/types/{$type}/documents", [
            'title' => 'Test '.$type,
            'custom_data' => $fields,
        ])->assertCreated()->json();
    }
}
