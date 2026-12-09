<?php

namespace App\Filament\Resources\Operational\PaymentResource\Traits;

use App\Filament\Resources\General\FilterComponents;
use App\Filament\Resources\General\TableComponents;
use App\Models\BankProfile;
use App\Models\PurchaseOrder;
use App\Models\RegisteredOrder;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Illuminate\Database\Eloquent\Builder;

trait Filters
{
    public static function getCreationDateFilter(): Filter
    {
        return FilterComponents::dateRangeFilter(
            'created_at',
            'created_at',
            'created_from',
            'created_until',
            __('resources/payment/strings.filters.created_from'),
            __('resources/payment/strings.filters.created_until'),
        );
    }

    public static function getCreatorFilter(): SelectFilter
    {
        return SelectFilter::make('user_id')
            ->label(__('resources/payment/strings.filters.creator'))
            ->relationship('creator', 'name')
            ->searchable()
            ->preload();
    }

    public static function getCurrencyFilter(): SelectFilter
    {
        return SelectFilter::make('currency_id')
            ->label(__('resources/payment/strings.filters.currency'))
            ->relationship('currency', app()->getLocale() === 'fa' ? 'name' : 'english_name')
            ->searchable()
            ->preload();
    }

    public static function getPayeeFilter(): SelectFilter
    {
        return SelectFilter::make('payee_id')
            ->label(__('resources/payment/strings.filters.payee'))
            ->relationship('payee', app()->getLocale() === 'fa' ? 'name' : 'english_name')
            ->searchable()
            ->preload();
    }

    public static function getPayorFilter(): SelectFilter
    {
        return SelectFilter::make('payor_id')
            ->label(__('resources/payment/strings.filters.payor'))
            ->relationship('payor', app()->getLocale() === 'fa' ? 'name' : 'english_name')
            ->searchable()
            ->preload();
    }

    public static function getStatusFilter(): SelectFilter
    {
        return SelectFilter::make('status_id')
            ->label(__('resources/payment/strings.filters.status'))
            ->relationship('status', app()->getLocale() === 'fa' ? 'name' : 'english_name')
            ->searchable()
            ->preload();
    }

    public static function getTargetableFilter(): SelectFilter
    {
        return SelectFilter::make('targetable_type')
            ->label(__('resources/payment/strings.filters.targetable'))
            ->options([
                PurchaseOrder::class => __('resources/payment/strings.form.targetable_purchase_order'),
                RegisteredOrder::class => __('resources/payment/strings.form.targetable_registered_order'),
            ]);
    }

    public static function getItemProductFilter(): SelectFilter
    {
        return FilterComponents::itemProductFilter(apply: fn (Builder $query, array $ids): Builder => $query->whereHasMorph(
            'targetable',
            [RegisteredOrder::class, PurchaseOrder::class, BankProfile::class],
            fn (Builder $target, string $type): Builder => $type === BankProfile::class
                ? TableComponents::targetedBankProfileLines($target, FilterComponents::productLines($ids))
                : $target->whereHas('items', FilterComponents::productLines($ids))
        ));
    }

    public static function getRoContractFilter(): SelectFilter
    {
        return FilterComponents::roContractFilter(apply: fn (Builder $query, array $contracts): Builder => $query->whereHasMorph(
            'targetable',
            [RegisteredOrder::class, PurchaseOrder::class, BankProfile::class],
            fn (Builder $target, string $type): Builder => match ($type) {
                RegisteredOrder::class => $target->whereIn('registered_orders.contract_no', $contracts),
                PurchaseOrder::class => $target->whereHas('registeredOrders', fn (Builder $ro): Builder => $ro->whereIn('contract_no', $contracts)),
                default => $target->whereHas('registeredOrder', fn (Builder $ro): Builder => $ro->whereIn('contract_no', $contracts)),
            }
        ));
    }

    public static function getWithoutRegisteredOrderFilter(): Filter
    {
        $types = [RegisteredOrder::class, PurchaseOrder::class, BankProfile::class];

        return FilterComponents::withoutRegisteredOrderFilter(apply: fn (Builder $query): Builder => $query->where(
            fn (Builder $none): Builder => $none
                ->whereNot(fn (Builder $has): Builder => $has->whereHasMorph(
                    'targetable',
                    $types,
                    fn (Builder $target, string $type): Builder => match ($type) {
                        RegisteredOrder::class => $target,
                        PurchaseOrder::class => $target->has('registeredOrders'),
                        default => $target->has('registeredOrder'),
                    }
                ))
                ->orWhereNull('payments.targetable_type')
                ->orWhereNotIn('payments.targetable_type', $types)
        ));
    }

    public static function getTrashedFilter(): TrashedFilter
    {
        return TrashedFilter::make();
    }
}
