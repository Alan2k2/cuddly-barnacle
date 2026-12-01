<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkspaceSetupTest extends TestCase
{
    use RefreshDatabase;

    public function test_industry_preset_exposes_priorities_and_preserves_the_catalog(): void
    {
        config([
            'erp.workspace_key' => str_repeat('t', 32),
            'erp.profile' => 'hospitality',
            'erp.workspace_name' => 'Example Hotel',
        ]);
        $this->getJson('/api/workspace')->assertUnauthorized();
        $this->withToken(str_repeat('t', 32))->getJson('/api/workspace')
            ->assertOk()->assertExactJson([
                'name' => 'Example Hotel',
                'profile' => [
                    'id' => 'hospitality',
                    'label' => 'Hospitality',
                    'modules' => ['Hospitality', 'Point of Sale', 'Inventory', 'Support'],
                ],
            ]);

        $this->getJson('/api/types')->assertJsonPath('meter-reading.module', 'Utilities');
    }

    public function test_journal_voucher_requires_distinct_accounts_and_posts_both_sides(): void
    {
        config(['erp.workspace_key' => str_repeat('t', 32)]);
        $this->withToken(str_repeat('t', 32));
        $data = ['debit_account' => '1000 Cash', 'credit_account' => '1000 Cash', 'amount_cents' => 4000, 'reason' => 'Owner contribution'];
        $url = '/api/types/journal-voucher/documents';

        $this->postJson($url, ['title' => 'Opening cash', 'custom_data' => $data])->assertUnprocessable();
        $data['credit_account'] = '3000 Owner Equity';
        $journal = $this->postJson($url, ['title' => 'Opening cash', 'custom_data' => $data])->assertCreated()->json();
        $this->postJson("/api/documents/{$journal['id']}/submit")->assertOk();
        $this->assertDatabaseHas('ledger_entries', [
            'document_id' => $journal['id'], 'account' => '1000 Cash', 'amount_cents' => 4000,
        ]);
        $this->assertDatabaseHas('ledger_entries', [
            'document_id' => $journal['id'], 'account' => '3000 Owner Equity', 'amount_cents' => -4000,
        ]);
    }

    public function test_trial_balance_includes_live_postings_and_cancellation_reversals(): void
    {
        config(['erp.workspace_key' => str_repeat('t', 32)]);
        $this->withToken(str_repeat('t', 32));

        $invoice = $this->postJson('/api/types/sales-invoice/documents', [
            'title' => 'Invoice',
            'custom_data' => ['customer' => 'Example', 'amount_cents' => 6300],
        ])->assertCreated()->json();

        $this->getJson('/api/trial-balance')->assertExactJson([
            'data' => [], 'debit_cents' => 0, 'credit_cents' => 0,
        ]);
        $this->postJson("/api/documents/{$invoice['id']}/submit")->assertOk();
        $this->getJson('/api/trial-balance')->assertExactJson([
            'data' => [
                ['account' => '1100 Accounts Receivable', 'debit_cents' => 6300, 'credit_cents' => 0],
                ['account' => '4000 Sales Revenue', 'debit_cents' => 0, 'credit_cents' => 6300],
            ],
            'debit_cents' => 6300,
            'credit_cents' => 6300,
        ]);

        $this->postJson("/api/documents/{$invoice['id']}/cancel")->assertOk();
        $this->getJson('/api/trial-balance')->assertJsonPath('debit_cents', 0)->assertJsonPath('credit_cents', 0);
    }
}
