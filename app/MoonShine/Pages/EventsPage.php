<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\MoonShine\Fields\SafeDate;
use App\MoonShine\Support\EventFilters;
use App\MoonShine\Support\EventStatusColor;
use App\MoonShine\Support\PagePaginator;
use App\Services\UniMice\Dto\CityDto;
use App\Services\UniMice\Dto\ClientDto;
use App\Services\UniMice\Dto\ClientLegalEntityDto;
use App\Services\UniMice\Dto\EventCategoryDto;
use App\Services\UniMice\Dto\EventStatusDto;
use App\Services\UniMice\Dto\EventTypeDto;
use App\Services\UniMice\Dto\UserDto;
use App\Services\UniMice\Endpoints\ClientsEndpoint;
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
 * Фильтры — как в оригинале на Appsmith: панель из двенадцати полей
 * (период заявки, статусы, город, инициаторы/наблюдатели клиента,
 * категория, типы мероприятий, менеджеры/наблюдатели агентства,
 * клиент и его юрлица). Состояние — в GET-параметрах, фильтры
 * уходят в API (см. EventFilters). Пагинация клиентская: API /events
 * отдаёт выборку одним ответом, страницы нарезаем сами (?page=, по 15).
 *
 * Есть выгрузка текущего набора в XLSX (та же фильтрация).
 */
final class EventsPage extends Page
{
    private const STATUSES_CACHE_KEY = 'unimice.events.statuses';

    private const TYPES_CACHE_KEY = 'unimice.events.types';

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
     * Панель фильтров (GET-форма) — точь-в-точь как в оригинале
     * на Appsmith: сетка 4×3 из двенадцати полей, кнопка «Найти».
     * Отправка — обычный GET, состояние в query string. Категория
     * обязательна (так же, как в оригинале).
     */
    private function filterForm(EventFilters $filters): FormBuilder
    {
        $userOptions = $this->managerOptions();

        return FormBuilder::make()
            ->action(request()->url())
            ->method(FormMethod::GET)
            ->customAttributes(['class' => 'unimice-events-filter'])
            ->fields([
                Grid::make([
                    Column::make([
                        SafeDate::make('Дата начала заявки', 'date_from')->format('Y-m-d'),
                    ], colSpan: 3),
                    Column::make([
                        SafeDate::make('Дата завершения заявки', 'date_to')->format('Y-m-d'),
                    ], colSpan: 3),
                    Column::make([
                        Select::make('Статусы заявки', 'status')
                            ->options($this->statusOptions())
                            ->multiple()
                            ->searchable()
                            ->placeholder('Все'),
                    ], colSpan: 3),
                    Column::make([
                        Select::make('Город', 'city')
                            ->options($this->selectedCityOptions($filters->cityId))
                            ->async(route('admin.cities.search'))
                            ->searchable()
                            ->placeholder('Все'),
                    ], colSpan: 3),
                ]),
                Grid::make([
                    Column::make([
                        Select::make('Инициаторы клиента', 'initiator')
                            ->options($userOptions)
                            ->searchable()
                            ->placeholder('Все'),
                    ], colSpan: 3),
                    Column::make([
                        Select::make('Наблюдатели клиента', 'cobserver')
                            ->options($userOptions)
                            ->searchable()
                            ->placeholder('Все'),
                    ], colSpan: 3),
                    Column::make([
                        Select::make('Категория заявки', 'category')
                            ->options($this->categoryOptions())
                            ->searchable()
                            ->placeholder('Все')
                            ->required(),
                    ], colSpan: 3),
                    Column::make([
                        Select::make('Типы мероприятий', 'type')
                            ->options($this->typeOptions())
                            ->multiple()
                            ->searchable()
                            ->placeholder('Все'),
                    ], colSpan: 3),
                ]),
                Grid::make([
                    Column::make([
                        Select::make('Менеджеры агентства', 'manager')
                            ->options($userOptions)
                            ->searchable()
                            ->placeholder('Все'),
                    ], colSpan: 3),
                    Column::make([
                        Select::make('Наблюдатели агентства', 'aobserver')
                            ->options($userOptions)
                            ->searchable()
                            ->placeholder('Все'),
                    ], colSpan: 3),
                    Column::make([
                        Select::make('Клиент', 'client')
                            ->options($this->clientOptions())
                            ->searchable()
                            ->placeholder('Все'),
                    ], colSpan: 3),
                    Column::make([
                        Select::make('Юр. лица клиента', 'legal_entity')
                            ->options($this->legalEntityOptions($filters->clientId))
                            ->searchable()
                            ->placeholder('Все'),
                    ], colSpan: 3),
                ]),
            ])
            ->fill([
                'date_from' => $filters->dateFrom,
                'date_to' => $filters->dateTo,
                'status' => $filters->statusIds,
                'city' => $filters->cityId,
                'initiator' => $filters->initiatorId,
                'cobserver' => $filters->clientObserverId,
                'category' => $filters->categoryId,
                'type' => $filters->typeIds,
                'manager' => $filters->managerId,
                'aobserver' => $filters->agencyObserverId,
                'client' => $filters->clientId,
                'legal_entity' => $filters->legalEntityId,
            ])
            ->submit('Найти');
    }

    /**
     * Статусы для мультиселекта фильтра. Справочник кешируется
     * plain-массивом на час: объекты spatie-data с анонимными
     * классами внутри не переживают serialize кеша.
     *
     * @return array<int, string>
     */
    private function statusOptions(): array
    {
        try {
            $items = Cache::remember(
                self::STATUSES_CACHE_KEY,
                now()->addHour(),
                fn (): array => app(EventsEndpoint::class)->statuses()->toArray(),
            );
        } catch (Throwable) {
            return [];
        }

        $options = [];

        foreach (EventStatusDto::collect($items, DataCollection::class) as $status) {
            $options[$status->id] = $status->name;
        }

        return $options;
    }

    /** @return array<int, string> */
    private function typeOptions(): array
    {
        try {
            $items = Cache::remember(
                self::TYPES_CACHE_KEY,
                now()->addHour(),
                fn (): array => app(EventsEndpoint::class)->types()->toArray(),
            );
        } catch (Throwable) {
            return [];
        }

        $options = [];

        foreach (EventTypeDto::collect($items, DataCollection::class) as $type) {
            $options[$type->id] = $type->name;
        }

        return $options;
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

    /**
     * Сотрудники агентства (GET /users) — общий список для фильтров
     * «Менеджеры агентства», «Наблюдатели агентства», «Инициаторы
     * клиента» и «Наблюдатели клиента» (в оригинале — один список).
     */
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
     * Юрлица выбранного в фильтре клиента (GET
     * /client/{id}/legal-entities). Без выбранного клиента список
     * пуст — в оригинале юрлица зависят от клиента; обновление
     * происходит после отправки формы (без собственного JS).
     *
     * @return array<int, string>
     */
    private function legalEntityOptions(?int $clientId): array
    {
        if ($clientId === null) {
            return [];
        }

        try {
            $items = Cache::remember(
                'unimice.client-legal-entities.'.$clientId,
                now()->addHour(),
                fn (): array => app(ClientsEndpoint::class)->legalEntities($clientId)->toArray(),
            );
        } catch (Throwable) {
            return [];
        }

        $options = [];

        foreach (ClientLegalEntityDto::collect($items, DataCollection::class) as $legalEntity) {
            $options[$legalEntity->id] = $legalEntity->name;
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
