<?php

namespace App\Filament\Resources\Master\ProductResource\Pages;

use App\Filament\Pages\ManageRecords;
use App\Filament\Resources\ProductResource;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;

class ManageProducts extends ManageRecords
{
    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ProductResource::getImportAction(),
            CreateAction::make()
                ->icon('heroicon-o-sparkles')
                ->mutateDataUsing(function (array $data, CreateAction $action): array {
                    if (blank($data['code'] ?? null)) {
                        Notification::make()->warning()->title(__('resources/product/strings.form.validation_code_required'))->send();
                        $action->halt();
                    }

                    return self::setSlugAndCategory($data);
                }),
        ];

    }

    public static function setSlugAndCategory(array $data): array
    {
        $deepest = null;
        if (! empty($data['categories']) && is_array($data['categories'])) {
            foreach ($data['categories'] as $catId) {
                if (! empty($catId)) {
                    $deepest = $catId;
                }
            }
        }

        $data['category_id'] = $deepest;
        unset($data['categories']);

        return $data;
    }
}
