<?php

namespace Tests\Feature;

use Tests\Support\CreatesSellixWorld;
use Tests\TestCase;

class CashierItemListTest extends TestCase
{
    use CreatesSellixWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSellixWorld();
    }

    public function test_cashier_item_list_shows_name_selling_price_and_stock_only(): void
    {
        $this->actingAsCashier()
            ->get(route('products.index'))
            ->assertOk()
            ->assertSee('Test Widget')
            ->assertSee('Retail P')
            ->assertSee('Wholesale P')
            ->assertSee('Promotion P')
            ->assertSee('Quantity on Stock')
            ->assertSee('100.00')
            ->assertDontSee('Selling Price')
            ->assertDontSee('PCS:')
            ->assertDontSee('Item Code')
            ->assertDontSee('>Sold<', false)
            ->assertDontSee('Reorder')
            ->assertDontSee('Order Item')
            ->assertDontSee('Edit Item Details')
            ->assertDontSee('Item Profile')
            ->assertDontSee('50.00');
    }

    public function test_admin_item_list_still_shows_full_columns(): void
    {
        $this->actingAsAdmin()
            ->get(route('products.index'))
            ->assertOk()
            ->assertSee('Item Code')
            ->assertSee('Sold')
            ->assertSee('Remaining')
            ->assertSee('Reorder')
            ->assertSee('Action');
    }

    public function test_user_without_item_edit_permission_sees_the_short_list(): void
    {
        $this->actingAs($this->cashier->fresh(['role.permissions']))
            ->withSession(['current_branch_id' => $this->branch->id])
            ->get(route('products.index'))
            ->assertOk()
            ->assertSee('Quantity on Stock')
            ->assertDontSee('Item Code');
    }

    public function test_cashier_cannot_open_item_profile(): void
    {
        $this->actingAsCashier()
            ->get(route('products.show', $this->product))
            ->assertRedirect(route('products.index'));
    }
}
