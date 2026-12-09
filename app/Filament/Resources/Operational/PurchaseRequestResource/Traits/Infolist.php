<?php

namespace App\Filament\Resources\Operational\PurchaseRequestResource\Traits;

use App\Filament\Actions\RevertAttachmentAction;
use App\Filament\Actions\SupersedeAttachmentAction;
use App\Filament\Resources\Operational\PurchaseRequestResource\Enums\Status;
use App\Models\Attachment;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Illuminate\Support\Facades\Storage;

trait Infolist
{
    public static function viewApprovalDate(): TextEntry
    {
        return TextEntry::make('approval_date')
            ->label(__('resources/purchaseRequest/strings.form.approval_date'))
            ->adaptiveDateTime()
            ->icon('heroicon-m-clock');
    }

    public static function viewApprover(): TextEntry
    {
        return TextEntry::make('approver.name')
            ->label(__('resources/purchaseRequest/strings.form.approver'))
            ->icon('heroicon-m-check-badge');
    }

    public static function viewAttachments(): RepeatableEntry
    {
        return RepeatableEntry::make('attachments')
            ->label(__('resources/purchaseRequest/strings.infolist.attachments'))
            ->schema([
                TextEntry::make('path')
                    ->hiddenLabel()
                    ->formatStateUsing(fn (?string $state): string => basename((string) $state))
                    ->tooltip(fn ($record) => $record->name ?? '')
                    ->icon('heroicon-m-paper-clip')
                    ->color('primary')
                    ->url(fn ($record): string => Storage::disk('public')->url($record->path), shouldOpenInNewTab: true)
                    ->columnSpan(3),
                TextEntry::make('status.name')
                    ->hiddenLabel()
                    ->badge()
                    ->formatStateUsing(fn (Attachment $record) => $record->status?->getLocalizedNameAttribute())
                    ->color(fn (Attachment $record): string => match (true) {
                        $record->isArchived() => 'gray',
                        $record->isSuperseded() => 'warning',
                        default => 'success',
                    })
                    ->icon(fn (Attachment $record): ?string => $record->isArchived() ? 'heroicon-m-lock-closed' : null)
                    ->suffixActions([
                        SupersedeAttachmentAction::make(),
                        RevertAttachmentAction::make(),
                    ])
                    ->columnSpan(2),
            ])
            ->columns(5);
    }

    public static function viewCostCenter(): TextEntry
    {
        return TextEntry::make('costCenter.localized_name')
            ->label(__('resources/purchaseRequest/strings.form.cost_center'))
            ->icon('heroicon-m-banknotes');
    }

    public static function viewCreatedAt(): TextEntry
    {
        return TextEntry::make('created_at')
            ->label(__('resources/purchaseRequest/strings.table.created_at'))
            ->adaptiveDateTime('M Y | D: H:i:s')
            ->color('gray');
    }

    public static function viewCreator(): TextEntry
    {
        return TextEntry::make('creator.name')
            ->label(__('resources/purchaseRequest/strings.table.creator'))
            ->icon('heroicon-m-user-circle');
    }

    public static function viewDepartment(): TextEntry
    {
        return TextEntry::make('department.localized_name')
            ->label(__('resources/purchaseRequest/strings.form.department'))
            ->icon('heroicon-m-building-office');
    }

    public static function viewNotes(): TextEntry
    {
        return TextEntry::make('notes')
            ->columnSpanFull()
            ->label(__('resources/purchaseRequest/strings.form.notes'))
            ->markdown()
            ->prose();
    }

    public static function viewPrNumber(): TextEntry
    {
        return TextEntry::make('pr_number')
            ->copyable()
            ->label(__('resources/purchaseRequest/strings.form.pr_number'))
            ->icon('heroicon-m-hashtag');
    }

    public static function viewPurchaseItems(): RepeatableEntry
    {
        return RepeatableEntry::make('items')
            ->label(__('resources/purchaseRequest/strings.infolist.purchase_items'))
            ->schema([
                TextEntry::make('product.name')
                    ->label(__('resources/purchaseRequest/strings.infolist.item_product'))
                    ->formatStateUsing(fn ($record) => $record->product?->getLocalizedNameAttribute())
                    ->columnSpan(2),
                TextEntry::make('quantity')
                    ->label(__('resources/purchaseRequest/strings.infolist.item_quantity'))
                    ->formatStateUsing(fn ($state) => $state !== null ? preciseNumber($state) : '-'),
                TextEntry::make('unit')
                    ->label(__('resources/purchaseRequest/strings.infolist.item_unit'))
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn ($state) => __('resources/general/strings.metrics.'.$state) ?? $state),
                TextEntry::make('estimated_cost')
                    ->label(__('resources/purchaseRequest/strings.infolist.item_estimated_cost'))
                    ->formatStateUsing(fn ($state) => $state ? preciseNumber($state) : '-')
                    ->color('success'),
                TextEntry::make('status.name')
                    ->label(__('resources/purchaseRequest/strings.infolist.item_status'))
                    ->badge()
                    ->formatStateUsing(fn ($record) => $record->status?->getLocalizedNameAttribute()),
            ])->columns(6);
    }

    public static function viewRejectionReason(): TextEntry
    {
        return TextEntry::make('rejection_reason')
            ->columnSpanFull()
            ->label(__('resources/purchaseRequest/strings.form.rejection_reason'))
            ->color('danger')
            ->icon('heroicon-m-x-circle');
    }

    public static function viewRequester(): TextEntry
    {
        return TextEntry::make('requester.name')
            ->label(__('resources/purchaseRequest/strings.form.requester'))
            ->icon('heroicon-m-user');
    }

    public static function viewRequiredByDate(): TextEntry
    {
        return TextEntry::make('required_by_date')
            ->label(__('resources/purchaseRequest/strings.form.required_by_date'))
            ->adaptiveDate()
            ->icon('heroicon-m-calendar-days');
    }

    public static function viewStatus(): TextEntry
    {
        return TextEntry::make('status.english_name')
            ->label(__('resources/purchaseRequest/strings.form.status'))
            ->badge()
            ->icon('heroicon-m-check-circle')
            ->formatStateUsing(fn (?string $state): ?string => Status::tryFrom($state)?->getLabel() ?? $state)
            ->color(fn (?string $state): ?string => Status::tryFrom($state)?->getColor() ?? 'info');
    }

    public static function viewTotalCost(): TextEntry
    {
        return TextEntry::make('total_estimated_cost')
            ->label(__('resources/purchaseRequest/strings.form.total_estimated_cost'))
            ->formatStateUsing(
                fn ($state, $record): string => isset($record->total_estimated_cost)
                    ? preciseNumber($record->total_estimated_cost)
                    : ''
            );
    }

    public static function viewUpdatedAt(): TextEntry
    {
        return TextEntry::make('updated_at')
            ->label(__('resources/purchaseRequest/strings.table.updated_at'))
            ->adaptiveDateTime('M Y | D: H:i:s')
            ->color('gray');
    }

    public static function viewUpdater(): TextEntry
    {
        return TextEntry::make('updater.name')
            ->label(__('resources/purchaseRequest/strings.table.updater'))
            ->icon('heroicon-m-pencil-square');
    }

    public static function viewUrgency(): TextEntry
    {
        return TextEntry::make('urgency_level')
            ->label(__('resources/purchaseRequest/strings.form.urgency_level'))
            ->badge()
            ->icon('heroicon-m-exclamation-triangle')
            ->formatStateUsing(fn (?string $state): string => __('resources/purchaseRequest/strings.general.urgency.'.strtolower((string) $state)) ?? (string) $state)
            ->color(fn (?string $state): string => match (strtolower((string) $state)) {
                'critical', 'high' => 'danger',
                'medium' => 'warning',
                default => 'success',
            });
    }
}
