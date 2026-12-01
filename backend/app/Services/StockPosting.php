<?php

namespace App\Services;

use App\Models\Document;
use Illuminate\Support\Facades\DB;

class StockPosting
{
    public function submit(Document $document): void
    {
        $data = $document->custom_data;

        if ($document->type === 'purchase-order') {
            abort_unless(isset($data['supplier'], $data['sku'], $data['warehouse'], $data['quantity']), 409, 'Edit this draft to supply the purchase order fields.');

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
        $movements = DB::table('stock_movements');

        if ($document->type === 'purchase-order') {
            abort_if($movements->where('order_id', $document->id)->sum('quantity') > 0, 409, 'Cancel the outstanding receipts before cancelling this purchase order.');

            return;
        }

        $movement = $movements->where('document_id', $document->id)->whereNull('reverses_id')->first();
        if ($movement === null) {
            return;
        }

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
