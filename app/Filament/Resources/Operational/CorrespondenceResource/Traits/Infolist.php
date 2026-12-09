<?php

namespace App\Filament\Resources\Operational\CorrespondenceResource\Traits;

use App\Filament\Actions\RevertAttachmentAction;
use App\Filament\Actions\SupersedeAttachmentAction;
use App\Filament\Resources\Operational\CorrespondenceResource\Enums\Priority;
use App\Filament\Resources\Operational\CorrespondenceResource\Enums\Type;
use App\Models\Attachment;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Illuminate\Support\Facades\Storage;

trait Infolist
{
    public static function viewAttachments(): RepeatableEntry
    {
        return RepeatableEntry::make('attachments')
            ->label(__('resources/general/strings.attachments.attachments'))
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

    public static function viewBody(): TextEntry
    {
        return TextEntry::make('body')
            ->label(__('resources/correspondence/strings.form.body'))
            ->html()
            ->columnSpanFull()
            ->markdown()
            ->prose()
            ->placeholder('-');
    }

    public static function viewCreatedAt(): TextEntry
    {
        return TextEntry::make('created_at')
            ->label(__('resources/correspondence/strings.infolist.created_at'))
            ->adaptiveDateTime('M Y | D: H:i:s')
            ->color('gray')
            ->placeholder('-');
    }

    public static function viewCreator(): TextEntry
    {
        return TextEntry::make('creator.name')
            ->label(__('resources/correspondence/strings.infolist.creator'))
            ->icon('heroicon-m-user-circle')
            ->placeholder('-');
    }

    public static function viewPriority(): TextEntry
    {
        return TextEntry::make('priority')
            ->label(__('resources/correspondence/strings.form.priority'))
            ->formatStateUsing(fn (?string $state): string => Priority::tryFrom((string) $state)?->getLabel() ?? (string) $state)
            ->badge()
            ->color(fn (?string $state): string => Priority::tryFrom((string) $state)?->getColor() ?? 'gray')
            ->icon('heroicon-m-flag')
            ->placeholder('-');
    }

    public static function viewRecipients(): RepeatableEntry
    {
        return RepeatableEntry::make('recipients')
            ->label(__('resources/correspondence/strings.form.recipients'))
            ->schema([
                TextEntry::make('name')
                    ->hiddenLabel()
                    ->badge()
                    ->icon(fn ($record) => $record?->pivot->type === 'to' ? 'heroicon-m-user' : 'heroicon-m-users')
                    ->formatStateUsing(function ($state, $record) {
                        $to = __('resources/correspondence/strings.infolist.recipient_to');
                        $cc = __('resources/correspondence/strings.infolist.recipient_cc');
                        $label = $record?->pivot->type === 'to' ? $to : $cc;

                        return $state.' ('.$label.')';
                    })
                    ->color(fn ($record) => $record?->pivot->type === 'to' ? 'primary' : 'gray'),
                TextEntry::make('read_status')
                    ->hiddenLabel()
                    ->badge()
                    ->state(fn ($record) => $record?->pivot?->read_at
                        ? __('resources/correspondence/strings.infolist.read_label', ['date' => adaptiveDate($record->pivot->read_at, true)])
                        : __('resources/correspondence/strings.infolist.unread_label'))
                    ->icon(fn ($record) => $record?->pivot?->read_at ? 'heroicon-m-check-circle' : 'heroicon-m-clock')
                    ->color(fn ($record) => $record?->pivot?->read_at ? 'success' : 'gray'),
            ])
            ->grid(3)
            ->columnSpanFull()
            ->placeholder('-');
    }

    public static function viewStatus(): TextEntry
    {
        return TextEntry::make('status.name')
            ->label(__('resources/correspondence/strings.form.status'))
            ->formatStateUsing(fn ($record) => $record->status?->getLocalizedNameAttribute())
            ->badge()
            ->color('info')
            ->placeholder('-');
    }

    public static function viewSubject(): TextEntry
    {
        return TextEntry::make('subject')
            ->label(__('resources/correspondence/strings.form.subject'))
            ->icon('heroicon-m-envelope')
            ->columnSpanFull()
            ->placeholder('-');
    }

    public static function viewType(): TextEntry
    {
        return TextEntry::make('type')
            ->label(__('resources/correspondence/strings.form.type'))
            ->formatStateUsing(fn (?string $state): string => Type::tryFrom((string) $state)?->getLabel() ?? (string) $state)
            ->badge()
            ->color(fn (?string $state): string => Type::tryFrom((string) $state)?->getColor() ?? 'gray')
            ->icon('heroicon-m-tag')
            ->placeholder('-');
    }

    public static function viewUpdatedAt(): TextEntry
    {
        return TextEntry::make('updated_at')
            ->label(__('resources/correspondence/strings.infolist.updated_at'))
            ->adaptiveDateTime('M Y | D: H:i:s')
            ->color('gray')
            ->placeholder('-');
    }

    public static function viewUpdater(): TextEntry
    {
        return TextEntry::make('updater.name')
            ->label(__('resources/correspondence/strings.infolist.updater'))
            ->icon('heroicon-m-pencil-square')
            ->placeholder('-');
    }

    public static function viewVisibility(): IconEntry
    {
        return IconEntry::make('is_internal')
            ->label(__('resources/correspondence/strings.infolist.visibility'))
            ->boolean()
            ->trueIcon('heroicon-m-lock-closed')
            ->falseIcon('heroicon-m-globe-alt')
            ->trueColor('warning')
            ->falseColor('success');
    }
}
