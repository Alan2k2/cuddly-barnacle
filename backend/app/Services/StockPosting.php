<?php

namespace App\Services;

use App\Models\Document;
use Illuminate\Support\Facades\DB;

class StockPosting implements DocumentPosting
{
    public function submit(Document $document, array $definition): void
    {
        $data = $document->custom_data;

        if ($document->type === 'reorder-rule') {
            $registered = DB::table('inventory_reorder_rules')->insertOrIgnore([
                'document_id' => $document->id,
                'sku' => $data['sku'],
                'warehouse' => $data['warehouse'],
                'minimum' => $data['minimum'],
                'target' => $data['target'],
            ]);
            abort_if($registered === 0, 409, 'A reorder rule is already active for this item and warehouse.');

            return;
        }

        if ($document->type === 'stock-transfer') {
            $this->postBatch($document->id, [
                [$data['sku'], $data['from_warehouse'], -$data['quantity']],
                [$data['sku'], $data['to_warehouse'], $data['quantity']],
            ]);

            return;
        }

        if ($document->type === 'production-run' && isset($data['warehouse'])) {
            $order = Document::where('number', $data['work_order'])->firstOrFail();
            $bom = Document::where('number', $order->custom_data['bom'])->firstOrFail()->custom_data;
            abort_if($bom['component_sku'] === $bom['finished_sku'], 409, 'The finished item and component must be different.');
            abort_if($bom['component_qty'] > intdiv(100000000000, $data['quantity']), 409, 'Component consumption exceeds the supported transaction quantity.');

            $this->postBatch($document->id, [
                [$bom['component_sku'], $data['warehouse'], -($bom['component_qty'] * $data['quantity'])],
                [$bom['finished_sku'], $data['warehouse'], $data['quantity']],
            ]);

            return;
        }

        if ($document->type === 'stock-issue') {
            $this->post($document->id, $data['sku'], $data['warehouse'], -$data['quantity']);

            return;
        }

        if ($document->type !== 'purchase-receipt') {
            return;
        }

        $order = Document::where('number', $data['order_number'])
            ->where('type', 'purchase-order')->lockForUpdate()->first();
        abort_unless($order?->docstatus === 1 && isset($order->custom_data['quantity']), 409, 'Choose a submitted purchase order with an item and quantity.');

        $received = (int) DB::table('stock_movements')->where('order_id', $order->id)->sum('quantity');
        abort_if($received + $data['quantity'] > $order->custom_data['quantity'], 409, 'The receipt exceeds the remaining order quantity.');

        $this->post(
            $document->id,
            $order->custom_data['sku'],
            $order->custom_data['warehouse'],
            $data['quantity'],
            $order->id,
        );
    }

    public function cancel(Document $document): void
    {
        if ($document->type === 'reorder-rule') {
            DB::table('inventory_reorder_rules')->where('document_id', $document->id)->delete();

            return;
        }

        $movements = DB::table('stock_movements');

        if ($document->type === 'purchase-order') {
            abort_if($movements->where('order_id', $document->id)->sum('quantity') > 0, 409, 'Cancel the outstanding receipts before cancelling this purchase order.');

            return;
        }

        $originals = $movements->where('document_id', $document->id)->whereNull('reverses_id')->get()
            ->sort(fn ($first, $second) => $this->compareBins([$first->sku, $first->warehouse], [$second->sku, $second->warehouse]));
        foreach ($originals as $movement) {
            if ($movement->order_id !== null) {
                Document::lockForUpdate()->findOrFail($movement->order_id);
            }

            $this->post(
                $document->id,
                $movement->sku,
                $movement->warehouse,
                -$movement->quantity,
                $movement->order_id,
                $movement->id,
            );
        }
    }

    private function postBatch(int $documentId, array $movements): void
    {
        usort($movements, $this->compareBins(...));
        foreach ($movements as [$sku, $warehouse, $quantity]) {
            $this->post($documentId, $sku, $warehouse, $quantity);
        }
    }

    private function compareBins(array $first, array $second): int
    {
        return strcmp($first[0], $second[0]) ?: strcmp($first[1], $second[1]);
    }

    private function post(int $documentId, string $sku, string $warehouse, int $quantity, ?int $orderId = null, ?int $reversesId = null): void
    {
        $bin = ['sku' => $sku, 'warehouse' => $warehouse];
        DB::table('stock_balances')->insertOrIgnore($bin + ['quantity' => 0]);
        $balance = DB::table('stock_balances')->where($bin);
        $quantityAfter = $balance->lockForUpdate()->first()->quantity + $quantity;
        abort_if($quantityAfter < 0, 409, 'This action would leave the warehouse with insufficient stock.');

        $balance->update(['quantity' => $quantityAfter]);
        DB::table('stock_movements')->insert($bin + [
            'document_id' => $documentId,
            'quantity' => $quantity,
            'order_id' => $orderId,
            'reverses_id' => $reversesId,
            'created_at' => now(),
        ]);
    }
}
