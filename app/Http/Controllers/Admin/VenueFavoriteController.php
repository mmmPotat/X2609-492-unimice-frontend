<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\UniMice\Endpoints\SuppliersEndpoint;
use App\Services\UniMice\UniMiceApiException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use MoonShine\Support\Enums\ToastType;

/**
 * Переключение избранного у площадки (POST/DELETE /suppliers/favorites).
 * Форма шлёт supplierId и action (add|remove) — текущее состояние
 * известно на момент рендера (isFavorite в DTO). Возврат на страницу,
 * откуда переключали (фильтры каталога сохраняются).
 */
final class VenueFavoriteController extends Controller
{
    public function __construct(
        private readonly SuppliersEndpoint $suppliers,
    ) {}

    public function __invoke(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'supplierId' => ['required', 'integer', 'min:1'],
            'action' => ['required', 'in:add,remove'],
        ], [
            'supplierId.required' => 'Не указана площадка.',
            'action.required' => 'Не указано действие.',
            'action.in' => 'Неизвестное действие.',
        ]);

        $ids = [(int) $validated['supplierId']];

        try {
            if ($validated['action'] === 'add') {
                $this->suppliers->addToFavorites($ids);
            } else {
                $this->suppliers->removeFromFavorites($ids);
            }
        } catch (UniMiceApiException $exception) {
            toast('Не удалось обновить избранное: '.$exception->getMessage(), ToastType::ERROR);

            return back();
        }

        toast(
            $validated['action'] === 'add' ? 'Площадка добавлена в избранное' : 'Площадка убрана из избранного',
            ToastType::SUCCESS,
        );

        return back();
    }
}
