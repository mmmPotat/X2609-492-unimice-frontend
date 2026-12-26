<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\MoonShine\Pages\ProfilePage;
use App\Services\UniMice\Endpoints\UsersEndpoint;
use App\Services\UniMice\UniMiceApiException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Смена пароля текущего пользователя (POST /users/{me}/change-password).
 * При успехе — редирект в профиль; 422 от API — под поля формы,
 * остальное — общая ошибка. Повторный ввод нового пароля — через
 * правило confirmed (поле newPassword_confirmation).
 */
final class ProfilePasswordController extends Controller
{
    /** Сообщения валидации — на русском (см. AGENTS.md). */
    private const VALIDATION_MESSAGES = [
        'oldPassword.required' => 'Укажите текущий пароль.',
        'newPassword.required' => 'Укажите новый пароль.',
        'newPassword.min' => 'Новый пароль должен быть не короче 8 символов.',
        'newPassword.confirmed' => 'Повтор нового пароля не совпадает.',
    ];

    public function __construct(
        private readonly UsersEndpoint $users,
    ) {}

    public function __invoke(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'oldPassword' => ['required', 'string'],
            'newPassword' => ['required', 'string', 'min:8', 'confirmed'],
        ], self::VALIDATION_MESSAGES);

        try {
            $me = $this->users->me();

            $this->users->changePassword(
                $me->id,
                $validated['oldPassword'],
                $validated['newPassword'],
            );
        } catch (UniMiceApiException $exception) {
            if ($exception->httpStatus === 422 && $exception->errors !== null) {
                throw ValidationException::withMessages($exception->errors);
            }

            return back()
                ->withInput($request->only('oldPassword'))
                ->with('apiError', 'Не удалось сменить пароль: '.$exception->getMessage());
        }

        return redirect('/admin/page/'.ProfilePage::URI)
            ->with('successMessage', 'Пароль изменён');
    }
}
