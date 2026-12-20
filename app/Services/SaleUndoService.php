<?php

namespace App\Services;

use App\Exceptions\NegativeStockException;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\SaleReturnItem;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

class SaleUndoService
{
    public function __construct(
        private InventoryService $inventory,
        private LoyaltyService $loyalty,
        private AuditLogger $audit
    ) {
    }

    public function undoVoid(Sale $sale): void
    {
        if ($sale->status !== Sale::STATUS_VOIDED) {
            throw new \InvalidArgumentException('Only a cancelled sale can be undone.');
        }

        DB::transaction(function () use ($sale) {
            $sale->load(['items.product', 'payments']);
            $before = $sale->only(['status', 'paid_amount', 'balance', 'payment_status']);

            $this->reverseMovements(
                StockMovement::query()
                    ->withoutGlobalScope('company')
                    ->withoutGlobalScope('branch')
                    ->where('reference_type', Sale::class)
                    ->where('reference_id', $sale->id)
                    ->where('type', StockMovement::SALE_VOID)
                    ->get()
            );

            $this->forgetJournals($sale, ['sale_void', 'sale_void_undo']);
            $this->loyalty->restoreForVoidedSale($sale);

            $paid = round((float) $sale->payments->sum('amount'), 2);
            $total = round((float) $sale->total, 2);
            if ($sale->void_refund) {
                $balance = round(max(0, $total - $paid), 2);
                $sale->update([
                    'status' => Sale::STATUS_COMPLETED,
                    'paid_amount' => $paid,
                    'balance' => $balance,
                    'payment_status' => $paid <= 0
                        ? Sale::PAYMENT_UNPAID
                        : ($balance <= 0.009 ? Sale::PAYMENT_PAID : Sale::PAYMENT_PARTIAL),
                    'voided_at' => null,
                    'voided_by' => null,
                    'void_reason' => null,
                    'void_refund' => false,
                    'void_flagged' => false,
                ]);
            } else {
                $sale->update([
                    'status' => Sale::STATUS_COMPLETED,
                    'voided_at' => null,
                    'voided_by' => null,
                    'void_reason' => null,
                    'void_refund' => false,
                    'void_flagged' => false,
                ]);
            }

            $this->audit->record(
                'undo_void',
                'sales',
                $sale,
                $before,
                $sale->fresh()->only(['status', 'paid_amount', 'balance', 'payment_status'])
            );
        });
    }

    public function undoReturn(SaleReturn $return): void
    {
        if (($return->status ?? SaleReturn::STATUS_COMPLETED) === SaleReturn::STATUS_CANCELLED) {
            throw new \InvalidArgumentException('This sale return has already been undone.');
        }

        DB::transaction(function () use ($return) {
            $return->load(['items', 'sale.payments', 'sale.items']);
            $sale = $return->sale;
            if (! $sale) {
                throw new \InvalidArgumentException('The original sale for this return is missing.');
            }

            $before = $sale->only(['status', 'paid_amount', 'balance', 'total', 'payment_status']);

            $this->reverseMovements(
                StockMovement::query()
                    ->withoutGlobalScope('company')
                    ->withoutGlobalScope('branch')
                    ->where('reference_type', SaleReturn::class)
                    ->where('reference_id', $return->id)
                    ->where('type', StockMovement::SALE_RETURN)
                    ->get()
            );

            $this->forgetJournals($return, ['sale_return', 'sale_return_undo']);
            $this->loyalty->restoreForReturnUndo($return);

            $refund = round((float) $return->refund_amount, 2);
            if ($refund > 0) {
                $paid = round((float) $sale->paid_amount + $refund, 2);
                $total = round((float) $sale->total + $refund, 2);
                $balance = round(max(0, $total - $paid), 2);
                $sale->update([
                    'paid_amount' => $paid,
                    'total' => $total,
                    'balance' => $balance,
                    'payment_status' => $paid <= 0
                        ? Sale::PAYMENT_UNPAID
                        : ($balance <= 0.009 ? Sale::PAYMENT_PAID : Sale::PAYMENT_PARTIAL),
                ]);
            }

            $return->update(['status' => SaleReturn::STATUS_CANCELLED]);

            $sale->load('items');
            $returned = SaleReturnItem::query()
                ->selectRaw('sale_item_id, SUM(quantity) as qty')
                ->whereHas('saleReturn', function ($query) use ($sale) {
                    $query->where('sale_id', $sale->id)->active();
                })
                ->groupBy('sale_item_id')
                ->pluck('qty', 'sale_item_id');

            $fullyReturned = $sale->items->isNotEmpty() && $sale->items->every(function (SaleItem $item) use ($returned) {
                return ((float) $item->quantity) - (float) ($returned[$item->id] ?? 0) <= 0.0001;
            });

            $sale->update([
                'status' => $fullyReturned ? Sale::STATUS_RETURNED : Sale::STATUS_COMPLETED,
            ]);

            $this->audit->record(
                'undo_return',
                'sales',
                $return,
                $before,
                $sale->fresh()->only(['status', 'paid_amount', 'balance', 'total', 'payment_status'])
            );
        });
    }

    /**
     * @param  \Illuminate\Support\Collection<int, StockMovement>  $movements
     */
    private function reverseMovements($movements): void
    {
        foreach ($movements as $movement) {
            $needed = round((float) $movement->quantity_in - (float) $movement->quantity_out, 6);
            if ($needed <= 0) {
                $this->inventory->reverse($movement);
                continue;
            }

            $product = Product::query()->withoutGlobalScope('company')->with('unit')->find($movement->product_id);
            $allowNegative = $product && $product->allow_negative_stock;
            if ($product && $product->manage_stock && ! $allowNegative) {
                $onHand = $this->inventory->quantityOnHand(
                    (int) $movement->company_id,
                    (int) $movement->branch_id,
                    (int) $movement->product_id,
                    (int) ($movement->product_variant_id ?? 0)
                );
                if ($onHand + 0.0001 < $needed) {
                    $unitLabel = optional($product->unit)->short_name ?: optional($product->unit)->name ?: 'unit';
                    $available = rtrim(rtrim(number_format(round(max(0, $onHand), 4), 4, '.', ''), '0'), '.');
                    throw NegativeStockException::available($available . ' ' . $unitLabel);
                }
            }

            $this->inventory->reverse($movement);
        }
    }

    /**
     * @param  array<int, string>  $events
     */
    private function forgetJournals($source, array $events): void
    {
        $entries = JournalEntry::withTrashed()
            ->where('source_type', get_class($source))
            ->where('source_id', $source->getKey())
            ->whereIn('source_event', $events)
            ->get();

        foreach ($entries as $entry) {
            JournalLine::query()->where('journal_entry_id', $entry->id)->delete();
            $entry->forceDelete();
        }
    }
}
