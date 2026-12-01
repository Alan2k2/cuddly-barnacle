<?php

namespace App\Services;

use App\Models\Document;
use Illuminate\Support\Facades\DB;

final class CommercialPosting implements DocumentPosting
{
    public function submit(Document $document, array $definition): void
    {
        $data = $document->custom_data;

        $document->posting_data = match ($document->type) {
            'construction-bid' => $this->estimate($data['materials_cents'] + $data['labor_cents'] + $data['equipment_cents'], $data['markup_bps']),
            'design-selection' => $this->estimate($data['trade_cost_cents'], $data['markup_bps']),
            'fixture-sourcing' => $this->checkApproval($data['approval'], 'An approved client selection is required for sourcing.'),
            'sales-invoice' => isset($data['milestone']) ? $this->milestoneInvoice($data) : null,
            'print-estimate' => $this->printEstimate($data),
            'supplier-quote' => $this->supplierQuote($data),
            'purchase-order' => isset($data['supplier_quote']) ? $this->awardedQuote($document, $data) : null,
            'print-run' => $this->checkApproval($data['proof'], 'A client-approved proof is required for a print run.'),
            default => $document->posting_data,
        };
    }

    public function cancel(Document $document): void
    {
        if ($document->type === 'purchase-order' && isset($document->custom_data['supplier_quote'])) {
            DB::table('purchase_awards')->where('purchase_order_id', $document->id)->delete();
        }
    }

    private function estimate(int $cost, int $markupBasisPoints): array
    {
        $markup = intdiv($cost * $markupBasisPoints + 5000, 10000);

        return ['estimated_cost_cents' => $cost, 'markup_cents' => $markup, 'quote_total_cents' => $cost + $markup];
    }

    private function printEstimate(array $data): array
    {
        $sheets = $this->ceilDiv($data['run_quantity'], $data['sheet_yield']);
        $sheets += $this->ceilDiv($sheets * $data['spoilage_bps'], 10000);
        // GSM × square centimetres ÷ 10,000,000 converts one sheet to kilograms.
        $sheetMass = $sheets * $data['paper_gsm'] * $data['sheet_area_cm2'];
        $paperRate = $data['paper_cents_per_kg'];
        $paper = intdiv($sheetMass, 10000000) * $paperRate
            + $this->ceilDiv(($sheetMass % 10000000) * $paperRate, 10000000);
        $ink = $this->ceilDiv($sheets * $data['ink_coverage_bps'] * $data['ink_cents_full_sheet'], 10000);
        $total = $paper + $ink + $data['plates_cents'] + $data['die_cut_cents'];

        return ['required_sheets' => $sheets, 'paper_cost_cents' => $paper, 'ink_cost_cents' => $ink]
            + $this->estimate($total, $data['markup_bps']);
    }

    private function supplierQuote(array $data): array
    {
        $rfq = $this->document($data['rfq']);
        abort_if(now()->toDateString() > $rfq->custom_data['closes_on'], 409, 'The RFQ response deadline has passed.');
        abort_if(now()->toDateString() > $data['valid_until'], 409, 'The supplier quote has expired.');
        $requisition = $this->document($rfq->custom_data['requisition']);
        $quantity = $requisition->custom_data['quantity'];
        abort_if($data['unit_price_cents'] > intdiv(100000000000, $quantity), 409, 'The supplier quote total exceeds the supported amount.');

        return ['quote_total_cents' => $quantity * $data['unit_price_cents']];
    }

    private function awardedQuote(Document $document, array $data): array
    {
        $quote = $this->document($data['supplier_quote']);
        abort_if(now()->toDateString() > $quote->custom_data['valid_until'], 409, 'The selected quote has expired.');
        $rfq = $this->document($quote->custom_data['rfq']);
        $requisition = $this->document($rfq->custom_data['requisition']);
        $request = $requisition->custom_data;
        abort_unless(
            $data['supplier'] === $quote->custom_data['supplier']
            && $data['sku'] === $request['sku']
            && $data['warehouse'] === $request['warehouse']
            && $data['quantity'] === $request['quantity'],
            409,
            'The supplier, item, warehouse, and quantity must match the selected quote and requisition.',
        );

        $awarded = DB::table('purchase_awards')->insertOrIgnore([
            'requisition_id' => $requisition->id,
            'purchase_order_id' => $document->id,
        ]);
        abort_if($awarded === 0, 409, 'This requisition already has a submitted purchase order.');

        return ['quote_total_cents' => $quote->posting_data['quote_total_cents']];
    }

    private function milestoneInvoice(array $data): ?array
    {
        $approval = $this->document($data['milestone']);
        $milestone = $this->document($approval->custom_data['milestone'])->custom_data;
        abort_unless(
            $data['customer'] === $milestone['customer'] && $data['amount_cents'] === $milestone['amount_cents'],
            409,
            'The invoice customer and subtotal must match the signed-off milestone.',
        );

        return null;
    }

    private function checkApproval(string $number, string $message): ?array
    {
        abort_unless($this->document($number)->custom_data['decision'] === 'Approved', 409, $message);

        return null;
    }

    private function document(string $number): Document
    {
        return Document::where('number', $number)->firstOrFail();
    }

    private function ceilDiv(int $value, int $divisor): int
    {
        return intdiv($value + $divisor - 1, $divisor);
    }
}
