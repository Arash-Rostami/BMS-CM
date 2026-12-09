<?php

namespace App\Filament\Resources\Operational\ProformaInvoiceResource\Traits;

use App\Filament\Resources\General\FilterComponents;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Illuminate\Database\Eloquent\Builder;

trait Filters
{
    public static function getBuyerCompanyFilter(): SelectFilter
    {
        return SelectFilter::make('buyer_id')
            ->label(__('resources/proformaInvoice/strings.filters.buyer_company'))
            ->relationship('buyerCompany', 'name')
            ->searchable()
            ->preload();
    }

    public static function getCreatorFilter(): SelectFilter
    {
        return SelectFilter::make('user_id')
            ->label(__('resources/proformaInvoice/strings.filters.creator'))
            ->relationship('creator', 'name')
            ->searchable()
            ->preload();
    }

    public static function getDeliveryTermsFilter(): SelectFilter
    {
        return SelectFilter::make('delivery_terms')
            ->label(__('resources/proformaInvoice/strings.filters.delivery_terms'))
            ->options(__('resources/proformaInvoice/strings.general.delivery_terms'));
    }

    public static function getHasPurchaseOrdersFilter(): Filter
    {
        return Filter::make('has_purchase_orders')
            ->label(__('resources/proformaInvoice/strings.filters.has_purchase_orders'))
            ->query(fn (Builder $query): Builder => $query->has('purchaseOrders'))
            ->toggle();
    }

    public static function getHasPurchaseRequestsFilter(): Filter
    {
        return Filter::make('has_purchase_requests')
            ->label(__('resources/proformaInvoice/strings.filters.has_purchase_requests'))
            ->query(fn (Builder $query): Builder => $query->has('purchaseRequests'))
            ->toggle();
    }

    public static function getInvoiceDateFilter(): Filter
    {
        return FilterComponents::dateRangeFilter(
            'invoice_date',
            'invoice_date',
            'invoice_date_from',
            'invoice_date_until',
            __('resources/proformaInvoice/strings.filters.invoice_date_from'),
            __('resources/proformaInvoice/strings.filters.invoice_date_until'),
        )
            ->indicateUsing(function (array $data): array {
                $indicators = [];

                if ($data['invoice_date_from'] ?? null) {
                    $indicators[] = __('resources/proformaInvoice/strings.filters.invoice_date_from').': '.adaptiveDate($data['invoice_date_from']);
                }

                if ($data['invoice_date_until'] ?? null) {
                    $indicators[] = __('resources/proformaInvoice/strings.filters.invoice_date_until').': '.adaptiveDate($data['invoice_date_until']);
                }

                return $indicators;
            });
    }

    public static function getNeedsConversionFilter(): Filter
    {
        return Filter::make('needs_conversion')
            ->label(__('resources/proformaInvoice/strings.filters.needs_conversion'))
            ->query(fn (Builder $query): Builder => $query->doesntHave('registeredOrders'))
            ->toggle();
    }

    public static function getMainCurrencyFilter(): SelectFilter
    {
        return SelectFilter::make('main_currency_id')
            ->label(__('resources/proformaInvoice/strings.filters.main_currency'))
            ->relationship('mainCurrency', 'name');
    }

    public static function getSellerCompanyFilter(): SelectFilter
    {
        return SelectFilter::make('seller_id')
            ->label(__('resources/proformaInvoice/strings.filters.seller_company'))
            ->relationship('sellerCompany', 'name')
            ->searchable()
            ->preload();
    }

    public static function getTransportModeFilter(): SelectFilter
    {
        return SelectFilter::make('transport_mode')
            ->label(__('resources/proformaInvoice/strings.filters.transport_mode'))
            ->options(__('resources/proformaInvoice/strings.general.transport_modes'));
    }

    public static function getItemProductFilter(): SelectFilter
    {
        return FilterComponents::itemProductFilter('items');
    }

    public static function getRoContractFilter(): SelectFilter
    {
        return FilterComponents::roContractFilter('registeredOrders');
    }

    public static function getWithoutRegisteredOrderFilter(): Filter
    {
        return FilterComponents::withoutRegisteredOrderFilter('registeredOrders');
    }

    public static function getTrashedFilter(): TrashedFilter
    {
        return TrashedFilter::make();
    }

    public static function getUpdaterFilter(): SelectFilter
    {
        return SelectFilter::make('updated_by_id')
            ->label(__('resources/proformaInvoice/strings.filters.updater'))
            ->relationship('updater', 'name')
            ->searchable()
            ->preload();
    }
}
