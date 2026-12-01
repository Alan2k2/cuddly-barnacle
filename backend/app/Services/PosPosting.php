<?php

namespace App\Services;

use App\Models\Document;
use Illuminate\Database\Eloquent\Builder;

final class PosPosting implements DocumentPosting
{
    public function __construct(private readonly GeneralLedger $ledger) {}

    public function submit(Document $document, array $definition): void
    {
        if (! in_array($document->type, ['pos-sale', 'pos-closing'], true)) {
            return;
        }

        $shift = $this->lockShift($document);
        if ($document->type === 'pos-sale') {
            $this->guardOpenShift($shift);

            return;
        }

        $sales = (int) $this->documentsForShift($shift, 'pos-sale')->sum('documents.custom_data->amount_cents');
        $expected = ($shift->custom_data['opening_cash_cents'] ?? 0) + $sales;
        $counted = $document->custom_data['counted_cash_cents'];
        $variance = $counted - $expected;
        $document->posting_data = [
            'expected_cash_cents' => $expected,
            'counted_cash_cents' => $counted,
            'variance_cents' => $variance,
        ];
        $this->ledger->postPair($document, '1000 Cash', '6900 Cash Over and Short', $variance);
    }

    public function cancel(Document $document): void
    {
        if ($document->type === 'pos-sale') {
            $this->guardOpenShift($this->lockShift($document));
        }

        if ($document->type === 'pos-closing') {
            $this->lockShift($document);
        }
    }

    private function lockShift(Document $document): Document
    {
        return Document::where('number', $document->custom_data['shift'])->lockForUpdate()->firstOrFail();
    }

    private function documentsForShift(Document $shift, string $type): Builder
    {
        return Document::join('document_links', 'document_links.source_id', '=', 'documents.id')
            ->where('documents.type', $type)->where('documents.docstatus', 1)
            ->where('document_links.target_id', $shift->id)->where('document_links.field', 'shift');
    }

    private function guardOpenShift(Document $shift): void
    {
        $closing = $this->documentsForShift($shift, 'pos-closing')->lockForUpdate()->first(['documents.id']);
        abort_if($closing !== null, 409, 'Cancel the shift closing before changing its sales.');
    }
}
