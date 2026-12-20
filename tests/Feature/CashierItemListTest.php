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

    public function test_cashier_item_list_shows_the_full_item_table(): void
    {
        $this->actingAsCashier()
            ->get(route('products.index'))
            ->assertOk()
            ->assertSee('View/Search Items')
            ->assertSee('Item Code')
            ->assertSee('Item Name')
            ->assertSee('Brand')
            ->assertSee('Category')
            ->assertSee('Sold')
            ->assertSee('Remaining')
            ->assertSee('Reorder')
            ->assertSee('Action')
            ->assertDontSee('Retail P')
            ->assertDontSee('Quantity on Stock');
    }

    public function test_cashier_can_open_item_profile(): void
    {
        $this->actingAsCashier()
            ->get(route('products.show', $this->product))
            ->assertOk()
            ->assertSee('Test Widget');
    }
}
