<?php

namespace Tests\Feature;

use App\Models\JournalEntry;
use App\Models\Sale;
use App\Models\SaleReturn;
use Tests\Support\CreatesSellixWorld;
use Tests\TestCase;

class SaleUndoTest extends TestCase
{
    use CreatesSellixWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSellixWorld();
    }

    public function test_admin_can_undo_a_cancelled_sale(): void
    {
        $sale = $this->makePaidSale(2);
        $this->assertEquals(98.0, $this->stockQty());

        $this->actingAsAdmin()->post(route('sales.void', $sale), [
            'invoice_date' => now()->toDateString(),
            'receipt_ref' => $sale->documentNumber(),
            'want_refund' => '1',
            'void_reason' => 'Cancelled by mistake',
            'flagged' => 0,
        ])->assertRedirect(route('sales.voids'));

        $sale->refresh();
        $this->assertSame(Sale::STATUS_VOIDED, $sale->status);
        $this->assertEquals(100.0, $this->stockQty());
        $this->assertEquals(0.0, (float) $sale->paid_amount);
        $this->assertNotNull(JournalEntry::query()->where('source_event', 'sale_void')->where('source_id', $sale->id)->first());

        $this->actingAsAdmin()
            ->post(route('sales.void.undo', $sale))
            ->assertRedirect(route('sales.index'))
            ->assertSessionHas('success');

        $sale->refresh();
        $this->assertSame(Sale::STATUS_COMPLETED, $sale->status);
        $this->assertEquals(98.0, $this->stockQty());
        $this->assertEquals(200.0, (float) $sale->paid_amount);
        $this->assertNull(JournalEntry::query()->where('source_event', 'sale_void')->where('source_id', $sale->id)->first());
        $this->assertSame(Sale::PAYMENT_PAID, $sale->payment_status);
    }

    public function test_admin_can_undo_a_sale_return(): void
    {
        $sale = $this->makePaidSale(2);
        $item = $sale->items->first();

        $this->actingAsAdmin()->post(route('sales.returns.store', $sale), [
            'receipt_ref' => $sale->documentNumber(),
            'want_refund' => '1',
            'notes' => 'Returned by mistake',
            'items' => [[
                'sale_item_id' => $item->id,
                'quantity' => 2,
                'condition' => 'yes',
            ]],
        ])->assertRedirect(route('sales.returns'));

        $return = SaleReturn::query()->latest('id')->first();
        $this->assertSame(Sale::STATUS_RETURNED, $sale->fresh()->status);
        $this->assertEquals(100.0, $this->stockQty());
        $this->assertEquals(0.0, (float) $sale->fresh()->paid_amount);

        $this->actingAsAdmin()
            ->post(route('sales.returns.undo', $return))
            ->assertRedirect(route('sales.returns'))
            ->assertSessionHas('success');

        $sale->refresh();
        $return->refresh();
        $this->assertSame(SaleReturn::STATUS_CANCELLED, $return->status);
        $this->assertSame(Sale::STATUS_COMPLETED, $sale->status);
        $this->assertEquals(98.0, $this->stockQty());
        $this->assertEquals(200.0, (float) $sale->paid_amount);
        $this->assertNull(JournalEntry::query()->where('source_event', 'sale_return')->where('source_id', $return->id)->first());
    }

    public function test_cashier_cannot_undo_cancel_or_return(): void
    {
        $sale = $this->makePaidSale(1);

        $this->actingAsAdmin()->post(route('sales.void', $sale), [
            'invoice_date' => now()->toDateString(),
            'receipt_ref' => $sale->documentNumber(),
            'want_refund' => '0',
            'void_reason' => 'Wrong till',
            'flagged' => 0,
        ])->assertRedirect();

        $this->actingAsCashier()
            ->post(route('sales.void.undo', $sale))
            ->assertForbidden();

        $sale2 = $this->makePaidSale(1);
        $this->actingAsAdmin()->post(route('sales.returns.store', $sale2), [
            'receipt_ref' => $sale2->documentNumber(),
            'want_refund' => '0',
            'notes' => 'Return',
            'items' => [[
                'sale_item_id' => $sale2->items->first()->id,
                'quantity' => 1,
                'condition' => 'yes',
            ]],
        ])->assertRedirect();

        $return = SaleReturn::query()->latest('id')->first();
        $this->actingAsCashier()
            ->post(route('sales.returns.undo', $return))
            ->assertForbidden();
    }

    private function makePaidSale(int $quantity): Sale
    {
        $response = $this->actingAsAdmin()->postJson(route('pos.order'), [
            'customer_id' => $this->customer->id,
            'sale_date' => now()->toDateString(),
            'document_type' => 'pos',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => $quantity],
            ],
            'payment_amount' => round((float) $this->product->selling_price * $quantity, 2),
            'payment_method' => 'cash',
        ]);
        $response->assertOk();

        return Sale::query()->with('items')->findOrFail($response->json('id'));
    }
}
