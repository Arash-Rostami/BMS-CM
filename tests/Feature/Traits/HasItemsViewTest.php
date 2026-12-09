<?php

namespace Tests\Feature\Traits;

use App\Filament\Resources\ProformaInvoiceResource;
use App\Filament\Resources\PurchaseOrderResource;
use App\Filament\Resources\PurchaseRequestResource;
use App\Filament\Resources\RegisteredOrderResource;
use App\Filament\Resources\ShipmentResource;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Toggle;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HasItemsViewTest extends TestCase
{
    public static function resources(): array
    {
        return [
            'purchase request' => [PurchaseRequestResource::class],
            'proforma invoice' => [ProformaInvoiceResource::class],
            'registered order' => [RegisteredOrderResource::class],
            'purchase order' => [PurchaseOrderResource::class],
            'shipment invoice' => [ShipmentResource::class],
        ];
    }

    #[DataProvider('resources')]
    public function test_stacked_cookie_keeps_the_items_section_inline_as_cards(string $resource): void
    {
        request()->cookies->set('table_stacking', 'stacked');

        $this->assertCount(1, $resource::itemsInline());
        $this->assertSame([], $resource::itemsFullWidth());
        $this->assertFalse($this->repeater($resource::itemsInline()[0])->isTable());
    }

    #[DataProvider('resources')]
    public function test_classic_cookie_moves_the_items_section_full_width_as_a_table(string $resource): void
    {
        request()->cookies->set('table_stacking', 'classic');

        $this->assertSame([], $resource::itemsInline());
        $this->assertCount(1, $resource::itemsFullWidth());

        $repeater = $this->repeater($resource::itemsFullWidth()[0]);
        $this->assertTrue($repeater->isTable());
        $this->assertCount(
            count(array_filter($repeater->getDefaultChildComponents(), fn ($field) => ! $field instanceof Hidden)),
            $repeater->getTableColumns()
        );
        $this->assertEmpty(array_filter($repeater->getDefaultChildComponents(), fn ($field) => $field instanceof Toggle));
    }

    public function test_missing_cookie_defaults_to_cards(): void
    {
        request()->cookies->remove('table_stacking');

        $this->assertCount(1, PurchaseRequestResource::itemsInline());
    }

    private function repeater($section): Repeater
    {
        return $section->getDefaultChildComponents()[0];
    }
}
