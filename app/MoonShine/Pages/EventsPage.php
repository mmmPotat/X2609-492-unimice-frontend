<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\MoonShine\Fields\SafeDate;
use App\MoonShine\Support\EventFilters;
use App\MoonShine\Support\EventStatusColor;
use App\MoonShine\Support\PagePaginator;
use App\Services\UniMice\Dto\CityDto;
use App\Services\UniMice\Dto\ClientDto;
use App\Services\UniMice\Dto\EventCategoryDto;
use App\Services\UniMice\Dto\EventStatusDto;
use App\Services\UniMice\Dto\UserDto;
use App\Services\UniMice\Endpoints\EventsEndpoint;
use App\Services\UniMice\Endpoints\UsersEndpoint;
use App\Services\UniMice\UniMiceApiException;
use Illuminate\Support\Facades\Cache;
use MoonShine\Contracts\UI\ComponentContract;
use MoonShine\Laravel\Pages\Page;
use MoonShine\Support\Enums\FormMethod;
use MoonShine\UI\Components\ActionButton;
use MoonShine\UI\Components\Alert;
use MoonShine\UI\Components\FormBuilder;
use MoonShine\UI\Components\Layout\Column;
use MoonShine\UI\Components\Layout\Flex;
use MoonShine\UI\Components\Layout\Grid;
use MoonShine\UI\Components\Link;
use MoonShine\UI\Components\Table\TableBuilder;
use MoonShine\UI\Fields\Number;
use MoonShine\UI\Fields\Select;
use MoonShine\UI\Fields\Text;
use Spatie\LaravelData\DataCollection;
use Throwable;

/**
 * Список заявок на мероприятия — данные напрямую из API UniMICE,
 * без промежуточного хранения в локальной БД.
 *
 * Фильтры — как в оригинале на Appsmith: статусы чипами, плюс панель
 * с поиском, категорией, городом, клиентом, менеджером агентства и
 * периодом мероприятия. Состояние — в GET-параметрах, справочные
 * фильтры уходят в API (см. EventFilters), текстовый поиск
 * накладывается локально. Пагинация клиентская: API /events отдаёт
 * выборку одним ответом, страницы нарезаем сами (?page=, по 15).
 *
 * Есть выгрузка текущего набора в XLSX (та же фильтрация).
 */
final class EventsPage extends Page
{
    private const STATUSES_CACHE_KEY = 'unimice.events.statuses';

    private const CATEGORIES_CACHE_KEY = 'unimice.events.categories';

    private const CLIENTS_CACHE_KEY = 'unimice.clients.mine';

    private const MANAGERS_CACHE_KEY = 'unimice.users.agency';

    private const PER_PAGE = 15;

    public function getTitle(): string
    {
        return $this->title ?: 'Заявки';
    }

    /**
     * @return list<ComponentContract>
     */
    protected function components(): iterable
    {
        $filters = EventFilters::fromRequest(request());

        try {
            $events = app(EventsEndpoint::class)->list($filters->toApiFilters());
        } catch (UniMiceApiException $exception) {
            return [
                Alert::make(type: 'error')->content($exception->getMessage()),
            ];
        }

        $rows = [];

        foreach ($events as $event) {
            if (! $filters->matches($event)) {
                continue;
            }

            $rows[] = [
                'id' => $event->id,
                'title' => $event->title,
                'detailUrl' => url('/admin/page/'.EventDetailPage::URI).'?'.http_build_query(['id' => $event->id]),
                'statusId' => $event->status->id,
                'status' => $event->status->name,
                'type' => $event->type->name,
                'city' => $event->city?->name ?? '—',
                'startDate' => $event->startDate?->format('d.m.Y H:i') ?? '—',
                'participantsCount' => $event->participantsCount,
            ];
        }

        $components = [];

        if (($exportError = session('exportError')) !== null) {
            $components[] = Alert::make(type: 'error')->content((string) $exportError);
        }

        $components[] = $this->filterForm($filters);

        $statusBar = $this->statusBar($filters);

        if ($statusBar !== null) {
            $components[] = $statusBar;
        }

        $page = PagePaginator::boundedPage(count($rows), self::PER_PAGE);
        $pageRows = array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE);

        $components[] = Flex::make([
            ActionButton::make(
                'Скачать XLSX',
                route('admin.events.export').($filters->queryParams() === [] ? '' : '?'.http_build_query($filters->queryParams())),
            )->secondary(),
            $filters->hasActiveFilters()
                ? ActionButton::make('Сбросить фильтры', request()->url())->secondary()
                : null,
        ], justifyAlign: 'between');

        $components[] = TableBuilder::make()
            // вся строка кликабельна: ссылка названия растянута на tr
            // через CSS (unimice-clickable-rows), без собственного JS
            ->customAttributes(['class' => 'unimice-clickable-rows'])
            ->items($pageRows)
            ->fields([
                Text::make('ID', 'id'),
                Text::make('Название', 'title')
                    ->changePreview(static fn (string $title, $field) => Link::make(
                        $field->getData()?->toArray()['detailUrl'] ?? '#',
                        $title,
                    )->class('unimice-row-link')),
                Text::make('Статус', 'status')
                    ->badge(static fn ($value, $field) => EventStatusColor::byId(
                        (int) ($field->getData()?->toArray()['statusId'] ?? 0),
                    )),
                Text::make('Тип', 'type'),
                Text::make('Город', 'city'),
                Text::make('Начало', 'startDate'),
                Number::make('Участники', 'participantsCount'),
            ])
            ->paginator(PagePaginator::make($pageRows, count($rows), self::PER_PAGE, $page));

        return $components;
    }

    /**
     * Панель фильтров (GET-форма): поиск, категория, город, клиент,
     * менеджер, период. Отправка — обычный GET, состояние в query string.
     */
    private function filterForm(EventFilters $filters): FormBuilder
    {
        return FormBuilder::make()
            ->action(request()->url())
            ->method(FormMethod::GET)
            ->fields([
                Grid::make([
                    Column::make([
                        Text::make('Поиск', 'q')
                            ->placeholder('Номер, название, юрлицо, инициатор или площадка'),
                    ], colSpan: 4),
                    Column::make([
                        Select::make('Категория', 'category')
                            ->options($this->categoryOptions())
                            ->searchable()
                            ->placeholder('Все'),
                    ], colSpan: 2),
                    Column::make([
                        Select::make('Город', 'city')
                            ->options($this->selectedCityOptions($filters->cityId))
                            ->async(route('admin.cities.search'))
                            ->searchable()
                            ->placeholder('Все'),
                    ], colSpan: 2),
                    Column::make([
                        Select::make('Клиент', 'client')
                            ->options($this->clientOptions())
                            ->searchable()
                            ->placeholder('Все'),
                    ], colSpan: 2),
                    Column::make([
                        Select::make('Менеджер агентства', 'manager')
                            ->options($this->managerOptions())
                            ->searchable()
                            ->placeholder('Все'),
                    ], colSpan: 2),
                    Column::make([
                        SafeDate::make('Период с', 'date_from')->format('Y-m-d'),
                    ], colSpan: 2),
                    Column::make([
                        SafeDate::make('Период по', 'date_to')->format('Y-m-d'),
                    ], colSpan: 2),
                ]),
            ])
            ->fill([
                'q' => $filters->q,
                'category' => $filters->categoryId,
                'city' => $filters->cityId,
                'client' => $filters->clientId,
                'manager' => $filters->managerId,
                'date_from' => $filters->dateFrom,
                'date_to' => $filters->dateTo,
            ])
            ->submit('Применить');
    }

    /**
     * Панель статусов: чип — ссылка, клик добавляет статус в выборку,
     * повторный клик — убирает. Кнопка «Все» сбрасывает только статусы,
     * остальные фильтры сохраняются. Справочник кешируется на час:
     * это маленький ответ, но лишний запрос к API стоит секунд.
     */
    private function statusBar(EventFilters $filters): ?Flex
    {
        // Кешируем plain-массив, а не DataCollection: объекты spatie-data
        // с анонимными классами внутри не переживают serialize кеша.
        try {
            $items = Cache::remember(
                self::STATUSES_CACHE_KEY,
                now()->addHour(),
                fn (): array => app(EventsEndpoint::class)->statuses()->toArray(),
            );

            $statuses = EventStatusDto::collect($items, DataCollection::class);
        } catch (Throwable) {
            return null;
        }

        $buttons = [$this->statusChip('Все', [], $filters->statusIds === [])];

        foreach ($statuses as $status) {
            $isActive = in_array($status->id, $filters->statusIds, true);

            $next = $isActive
                ? array_values(array_diff($filters->statusIds, [$status->id]))
                : [...$filters->statusIds, $status->id];

            $buttons[] = $this->statusChip($status->name, $next, $isActive);
        }

        return Flex::make($buttons, justifyAlign: 'start');
    }

    private function statusChip(string $label, array $statusIds, bool $isActive): ActionButton
    {
        $button = ActionButton::make($label, $this->statusFilterUrl($statusIds));

        return $isActive ? $button->primary() : $button->secondary();
    }

    /**
     * Ссылка с заменённым набором статусов; остальные фильтры
     * сохраняются, страница пагинации сбрасывается.
     */
    private function statusFilterUrl(array $statusIds): string
    {
        $filters = EventFilters::fromRequest(request());
        $params = $filters->queryParams();

        unset($params['status']);

        if ($statusIds !== []) {
            $params['status'] = array_values(array_unique($statusIds));
        }

        return $params === []
            ? request()->url()
            : request()->url().'?'.http_build_query($params);
    }

    /** @return array<int, string> */
    private function categoryOptions(): array
    {
        try {
            $items = Cache::remember(
                self::CATEGORIES_CACHE_KEY,
                now()->addHour(),
                fn (): array => app(EventsEndpoint::class)->categories()->toArray(),
            );
        } catch (Throwable) {
            return [];
        }

        $options = [];

        foreach (EventCategoryDto::collect($items, DataCollection::class) as $category) {
            $options[$category->id] = $category->name;
        }

        return $options;
    }

    /** Клиенты текущего агента (GET /users/{id}/clients). */
    private function clientOptions(): array
    {
        try {
            $items = Cache::remember(
                self::CLIENTS_CACHE_KEY,
                now()->addHour(),
                function (): array {
                    $users = app(UsersEndpoint::class);

                    return $users->clients($users->me()->id)->toArray();
                },
            );
        } catch (Throwable) {
            return [];
        }

        $options = [];

        foreach (ClientDto::collect($items, DataCollection::class) as $client) {
            $options[$client->id] = $client->name;
        }

        return $options;
    }

    /** Сотрудники агентства (GET /users) — для фильтра по менеджеру. */
    private function managerOptions(): array
    {
        try {
            $items = Cache::remember(
                self::MANAGERS_CACHE_KEY,
                now()->addHour(),
                fn (): array => app(UsersEndpoint::class)->list(['limit' => 500])->items->toArray(),
            );
        } catch (Throwable) {
            return [];
        }

        $options = [];

        foreach (UserDto::collect($items, DataCollection::class) as $user) {
            $options[$user->id] = $user->fullName;
        }

        return $options;
    }

    /**
     * Подпись выбранного в фильтре города: async-select подтягивает
     * варианты только по поиску, поэтому текущее значение подсвечиваем
     * сами (запрос одного города кешируется на час).
     *
     * @return array<int, string>
     */
    private function selectedCityOptions(?int $cityId): array
    {
        if ($cityId === null) {
            return [];
        }

        try {
            $items = Cache::remember(
                'unimice.cities.'.$cityId,
                now()->addHour(),
                fn (): array => app(EventsEndpoint::class)->city($cityId)->toArray(),
            );
        } catch (Throwable) {
            return [];
        }

        $city = CityDto::from($items);

        return [$city->id => $city->name];
    }
}
