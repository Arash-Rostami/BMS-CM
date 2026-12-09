<?php

namespace App\Filament\Traits;

use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;

trait HasItemsView
{
    public static function itemsTableView(): bool
    {
        return request()->cookie('table_stacking') === 'classic';
    }

    /**
     * @return array<int, Section>
     */
    public static function itemsInline(): array
    {
        return static::itemsTableView() ? [] : [static::getItemsSection()];
    }

    /**
     * @return array<int, Section>
     */
    public static function itemsFullWidth(): array
    {
        return static::itemsTableView() ? [static::getItemsSection()->columnSpanFull()] : [];
    }

    /**
     * @param  array<int, Field>  $fields
     */
    protected static function itemsView(Repeater $repeater, array $fields, int $cardColumns, bool $boxed = false): Repeater
    {
        if (! static::itemsTableView()) {
            return $repeater->schema($boxed ? [Section::make()->schema($fields)->columns($cardColumns)] : $fields)
                ->when(! $boxed, fn (Repeater $card) => $card->columns($cardColumns));
        }

        $fields = array_values(array_filter($fields, fn ($field) => ! $field instanceof Toggle));
        $columns = array_values(array_filter($fields, fn ($field) => ! $field instanceof Hidden));

        return $repeater
            ->table(array_map(
                fn (Field $field) => TableColumn::make($field->getLabel())->markAsRequired(fn () => $field->isRequired()),
                $columns
            ))
            ->compact()
            ->extraAttributes(['class' => 'fi-fixed-positioning-context', 'style' => 'max-height:65vh;overflow:auto'])
            ->schema(array_map(
                fn (Field $field) => $field->hiddenLabel()->hint(null)->helperText(null)
                    ->when($field instanceof Textarea, fn (Textarea $notes) => $notes->rows(1)->autosize()->extraAttributes([], merge: false)),
                $fields
            ));
    }
}
