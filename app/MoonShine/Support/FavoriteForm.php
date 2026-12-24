<?php

declare(strict_types=1);

namespace App\MoonShine\Support;

use App\Services\UniMice\Dto\SupplierDto;
use MoonShine\Support\Enums\FormMethod;
use MoonShine\UI\Components\FormBuilder;
use MoonShine\UI\Fields\Hidden;

/**
 * Кнопка-переключатель избранного у площадки: POST-форма без JS
 * (сервер решает add/remove по полю action, возврат — назад).
 * Используется в каталоге и на странице площадки.
 */
final class FavoriteForm
{
    public static function make(SupplierDto $venue): FormBuilder
    {
        $isFavorite = (bool) $venue->isFavorite;

        return FormBuilder::make()
            ->action(route('admin.venues.favorite'))
            ->method(FormMethod::POST)
            ->fields([
                Hidden::make('supplierId', 'supplierId')->fill($venue->id),
                Hidden::make('action', 'action')->fill($isFavorite ? 'remove' : 'add'),
            ])
            ->submit($isFavorite ? '♥ В избранном' : '♡ В избранное')
            ->customAttributes(['class' => 'venue-fav-form']);
    }
}
