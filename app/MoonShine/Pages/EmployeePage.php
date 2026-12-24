<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Services\UniMice\Dto\ClientDto;
use App\Services\UniMice\Dto\UserDto;
use App\Services\UniMice\Endpoints\UsersEndpoint;
use App\Services\UniMice\UniMiceApiException;
use Carbon\Carbon;
use MoonShine\Contracts\UI\ComponentContract;
use MoonShine\Laravel\Pages\Page;
use MoonShine\UI\Components\ActionButton;
use MoonShine\UI\Components\Alert;
use MoonShine\UI\Components\Card;
use MoonShine\UI\Components\Heading;
use MoonShine\UI\Components\Layout\Column;
use MoonShine\UI\Components\Layout\Grid;
use MoonShine\UI\Components\Table\TableBuilder;
use MoonShine\UI\Fields\Text;
use Spatie\LaravelData\DataCollection;

/**
 * Карточка сотрудника. Открывается из списка по ?id=N (slug маршрута
 * страницы MoonShine параметров не поддерживает). В меню не listed —
 * вход только из таблицы «Сотрудники».
 *
 * Данные: GET /users/{id} (карточка) + GET /users/{id}/clients
 * (закреплённые клиенты). Ошибка клиентов не роняет карточку.
 */
final class EmployeePage extends Page
{
    public const URI = 'employee';

    private const LIST_URL = '/admin/page/employees';

    private ?UserDto $employee = null;

    public function getUriKey(): string
    {
        return self::URI;
    }

    public function getTitle(): string
    {
        return $this->employee()?->fullName ?? 'Сотрудник';
    }

    /**
     * @return list<ComponentContract>
     */
    protected function components(): iterable
    {
        $id = filter_var(request()->query('id'), FILTER_VALIDATE_INT);

        if ($id === false || $id <= 0) {
            return [
                Alert::make(type: 'warning')->content('Откройте сотрудника из списка сотрудников'),
            ];
        }

        try {
            $employee = $this->employee = app(UsersEndpoint::class)->get($id);
        } catch (UniMiceApiException $exception) {
            if ($exception->httpStatus === 404) {
                abort(404);
            }

            return [
                Alert::make(type: 'error')->content($exception->getMessage()),
            ];
        }

        return [
            ActionButton::make('← К списку сотрудников', url(self::LIST_URL))->secondary(),

            Grid::make([
                Column::make([
                    Card::make('Контакты', values: [
                        'Телефон' => $employee->phone ?: '—',
                        'Email' => $employee->email,
                    ]),
                    Card::make('Работа', values: [
                        'Должность' => $employee->post ?: '—',
                        'Роль' => $employee->role?->name ?? '—',
                        'Отдел' => $employee->group?->name ?? '—',
                        'Руководитель' => $employee->chiefName ?? '—',
                        'Создан' => $this->formatDate($employee->createdAt),
                    ]),
                ])->columnSpan(6),

                Column::make([
                    Card::make('Клиент', values: [
                        'Название' => $employee->client?->name ?? '—',
                    ]),
                    $employee->legalEntity !== null
                        ? Card::make('Юридическое лицо', values: [
                            'Название' => $employee->legalEntity->name ?? '—',
                            'ИНН' => $employee->legalEntity->inn ?? '—',
                            'КПП' => $employee->legalEntity->kpp ?? '—',
                        ])
                        : null,
                ])->columnSpan(6),
            ]),

            ...$this->clientsSection($id),
        ];
    }

    /**
     * Ленивая загрузка для заголовка страницы (запросит API один раз).
     */
    private function employee(): ?UserDto
    {
        if ($this->employee !== null) {
            return $this->employee;
        }

        $id = filter_var(request()->query('id'), FILTER_VALIDATE_INT);

        if ($id === false || $id <= 0) {
            return null;
        }

        try {
            return $this->employee = app(UsersEndpoint::class)->get($id);
        } catch (UniMiceApiException) {
            return null;
        }
    }

    /**
     * @return list<ComponentContract>
     */
    private function clientsSection(int $userId): array
    {
        try {
            /** @var DataCollection<int, ClientDto> $clients */
            $clients = app(UsersEndpoint::class)->clients($userId);
        } catch (UniMiceApiException $exception) {
            return [
                Heading::make('Закреплённые клиенты'),
                Alert::make(type: 'error')->content('Не удалось загрузить клиентов: '.$exception->getMessage()),
            ];
        }

        $components = [Heading::make('Закреплённые клиенты ('.$clients->count().')')];

        if ($clients->count() === 0) {
            $components[] = Alert::make(type: 'info')->content('Клиенты не закреплены.');

            return $components;
        }

        $rows = [];

        foreach ($clients as $client) {
            $rows[] = [
                'name' => $client->name,
                'type' => $client->typeLabel ?? $client->type ?? '—',
            ];
        }

        $components[] = TableBuilder::make()
            ->items($rows)
            ->fields([
                Text::make('Название', 'name'),
                Text::make('Тип', 'type'),
            ]);

        return $components;
    }

    private function formatDate(?string $date): string
    {
        if ($date === null || $date === '') {
            return '—';
        }

        try {
            return Carbon::parse($date)->format('d.m.Y');
        } catch (\Throwable) {
            return $date;
        }
    }
}
