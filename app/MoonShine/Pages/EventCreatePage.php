<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\MoonShine\Fields\SafeDate;
use App\MoonShine\Support\PagePaginator;
use App\Services\UniMice\Dto\EventDto;
use App\Services\UniMice\Dto\SupplierTypeDto;
use App\Services\UniMice\Endpoints\EventsEndpoint;
use App\Services\UniMice\Endpoints\SuppliersEndpoint;
use App\Services\UniMice\UniMiceApiException;
use Illuminate\Support\Facades\Cache;
use MoonShine\Contracts\UI\ComponentContract;
use MoonShine\Crud\Components\Paginator as PaginatorComponent;
use MoonShine\Laravel\Pages\Page;
use MoonShine\Support\Enums\FormMethod;
use MoonShine\UI\Components\ActionButton;
use MoonShine\UI\Components\Alert;
use MoonShine\UI\Components\Card;
use MoonShine\UI\Components\FormBuilder;
use MoonShine\UI\Components\Heading;
use MoonShine\UI\Components\Layout\Column;
use MoonShine\UI\Components\Layout\Divider;
use MoonShine\UI\Components\Layout\Flex;
use MoonShine\UI\Components\Layout\Grid;
use MoonShine\UI\Components\Modal;
use MoonShine\UI\Components\Tabs;
use MoonShine\UI\Components\Tabs\Tab;
use MoonShine\UI\Fields\Checkbox;
use MoonShine\UI\Fields\Hidden;
use MoonShine\UI\Fields\Number;
use MoonShine\UI\Fields\Select;
use MoonShine\UI\Fields\Text;
use MoonShine\UI\Fields\Textarea;
use Spatie\LaravelData\DataCollection;
use Throwable;

/**
 * Создание заявки — мастер из шагов, как в Appsmith:
 *
 *  1. без ?eventId — форма «Общая информация» (создание заявки);
 *  2. с ?eventId — табы «Поиск площадки → Выбор зала → Оборудование →
 *     Добавление питания → Дополнительные услуги», активный таб — ?step=.
 *
 * Действия табов — POST-формы на маршруты admin.event-wizard.*,
 * редирект обратно сюда с flash-сообщением. Всё серверное, без JS
 * (см. AGENTS.md); состояние фильтров площадок живёт в GET-параметрах.
 *
 * Город — async-select (GET /admin/event-create/cities), поиск делает
 * API через GET /cities/search.
 */
final class EventCreatePage extends Page
{
    public const URI = 'event-create';

    private const CATEGORY_EVENT = 'event';

    public const CATEGORY_FEE = 'fee';

    /** Тип «Орг. взнос» (из справочника GET /events/types). */
    private const FEE_TYPE_ID = 29;

    private const TYPES_CACHE_KEY = 'unimice.suppliers.types';

    private const AMENITY_CATEGORIES_CACHE_KEY = 'unimice.amenities.categories';

    /** Порядок шагов wizard'а (соответствует вкладкам Appsmith). */
    private const STEPS = ['supplier', 'hall', 'equipment', 'meal', 'extra'];

    /** Допустимые значения «записей на странице» (селектор limit). */
    private const PER_PAGE_OPTIONS = [12, 24, 48];

    /** Категории услуг, доступные в табе «Дополнительные услуги». */
    private const EXTRA_CATEGORY_IDS = [1, 2, 3, 4, 5, 6, 7];

    /** Категории «оборудование площадки» (таб «Оборудование»). */
    private const EQUIPMENT_CATEGORY_IDS = [8, 11];

    /** Кеш услуг поставщика на время одного рендера (залы+оборудование). */
    private ?array $supplierAmenitiesCache = null;

    public function getUriKey(): string
    {
        return self::URI;
    }

    public function getTitle(): string
    {
        return $this->isFee() ? 'Новый орг. взнос' : 'Новое мероприятие';
    }

    /**
     * @return list<ComponentContract>
     */
    protected function components(): iterable
    {
        $components = $this->flashes();

        if ($this->isFee()) {
            $components[] = Alert::make(type: 'info')->content('Тип заявки фиксирован: «Орг. взнос»');
        }

        $eventId = filter_var(request()->query('eventId'), FILTER_VALIDATE_INT);

        if ($eventId === false || $eventId <= 0) {
            return [...$components, ...$this->createForm()];
        }

        return [...$components, ...$this->wizard($eventId)];
    }

    /**
     * Flash-сообщения мастера и формы создания.
     *
     * @return list<ComponentContract>
     */
    private function flashes(): array
    {
        $components = [];

        if (($success = session('wizardSuccess')) !== null) {
            $components[] = Alert::make(type: 'success')->content((string) $success);
        }

        if (($error = session('wizardError')) !== null) {
            $components[] = Alert::make(type: 'error')->content((string) $error);
        }

        if (($apiError = session('apiError')) !== null) {
            $components[] = Alert::make(type: 'error')->content((string) $apiError);
        }

        return $components;
    }

    /**
     * Шаг 1 — форма «Общая информация» (без ?eventId).
     *
     * @return list<ComponentContract>
     */
    private function createForm(): array
    {
        $isFee = $this->isFee();

        $fields = [
            Text::make('Название', 'title')->required(),
        ];

        if (! $isFee) {
            $fields[] = Select::make('Тип мероприятия', 'typeId')
                ->options($this->eventTypeOptions())
                ->required()
                ->searchable();
        } else {
            $fields[] = Hidden::make('typeId', 'typeId');
        }

        $fields[] = Select::make('Город', 'cityId')
            ->options($this->selectedCityOptions())
            ->async(route('admin.event-create.cities'))
            ->required();

        $fields[] = Number::make('Количество участников', 'participantsCount')->required()->min(1);
        // Бэкенд платформы при создании учитывает только календарный день —
        // время не спрашиваем, формат Y-m-d.
        $fields[] = SafeDate::make('Начало', 'startDate')->required()->format('Y-m-d');
        $fields[] = SafeDate::make('Завершение', 'finishDate')->required()->format('Y-m-d');
        $fields[] = Textarea::make('Комментарий к заявке', 'description');

        return [
            Heading::make($this->getTitle()),
            FormBuilder::make()
                ->action(route('admin.event-create', ['category' => $isFee ? self::CATEGORY_FEE : self::CATEGORY_EVENT]))
                ->method(FormMethod::POST)
                ->fields($fields)
                ->submit($isFee ? 'Создать заявку' : 'Создать и выбрать площадку'),
        ];
    }

    /**
     * Шаги 2–6 — табы поверх существующей заявки.
     *
     * @return list<ComponentContract>
     */
    private function wizard(int $eventId): array
    {
        try {
            $event = app(EventsEndpoint::class)->get($eventId);
        } catch (UniMiceApiException $exception) {
            if ($exception->httpStatus === 404) {
                abort(404);
            }

            return [Alert::make(type: 'error')->content($exception->getMessage())];
        }

        $step = $this->currentStep();

        $summary = Card::make($event->title, values: [
            'Начало' => $event->startDate?->format('d.m.Y') ?? '—',
            'Завершение' => $event->finishDate?->format('d.m.Y') ?? '—',
            'Город' => $event->city?->name ?? '—',
            'Участники' => $event->participantsCount,
            'Площадка' => $event->supplier?->name ?? 'не выбрана',
        ]);

        $tabs = [
            'supplier' => Tab::make('Поиск площадки', $this->supplierStep($event)),
            'hall' => Tab::make('Выбор зала', $this->hallStep($event)),
            'equipment' => Tab::make('Оборудование', $this->equipmentStep($event)),
            'meal' => Tab::make('Добавление питания', $this->mealStep($event)),
            'extra' => Tab::make('Дополнительные услуги', $this->extraStep($event)),
        ];

        // активный таб подсвечиваем по текущему шагу
        $tabs[$step] = $tabs[$step]->active();

        return [
            ActionButton::make('← К заявке', '/admin/page/event-detail?id='.$event->id)->secondary(),
            $summary,
            Tabs::make(array_values($tabs)),
        ];
    }

    private function currentStep(): string
    {
        $step = (string) request()->query('step', self::STEPS[0]);

        return in_array($step, self::STEPS, true) ? $step : self::STEPS[0];
    }

    /**
     * Шаг «Поиск площадки»: фильтры и карточки из каталога поставщиков,
     * на карточке — кнопка «Выбрать» (PATCH заявки) и модалка «Нет
     * площадки» (запрос на добавление).
     *
     * @return list<ComponentContract>
     */
    private function supplierStep(EventDto $event): array
    {
        $filters = $this->filters();
        $page = PagePaginator::currentPage();
        $perPage = $this->perPage();

        try {
            $result = app(SuppliersEndpoint::class)->list([
                ...$filters,
                'page' => $page,
                'limit' => $perPage,
            ]);

            if ($page > 1 && count($result->items) === 0 && $result->total > 0) {
                $page = PagePaginator::boundedPage($result->total, $perPage);
                $result = app(SuppliersEndpoint::class)->list([
                    ...$filters,
                    'page' => $page,
                    'limit' => $perPage,
                ]);
            }
        } catch (UniMiceApiException $exception) {
            return [Alert::make(type: 'error')->content($exception->getMessage())];
        }

        $components = [
            Heading::make('Поиск площадки ('.$result->total.')'),
            $this->supplierFilterForm($event, $filters, $perPage),
            $this->requestModal(
                $event,
                'supplier',
                'Нет подходящей площадки?',
                'Запрос на добавление площадки',
            ),
        ];

        if (count($result->items) === 0) {
            $components[] = Alert::make(type: 'info')->content('Ничего не найдено. Измените фильтры или запрос.');

            return $components;
        }

        $cards = [];

        foreach ($result->items as $supplier) {
            $cards[] = Column::make([
                Card::make(
                    title: $supplier->name,
                    values: [
                        'Город' => $supplier->city?->name ?? '—',
                        'Адрес' => trim((string) $supplier->address) ?: '—',
                        'Звёзды' => $supplier->stars !== null ? str_repeat('★', $supplier->stars) : 'без звёзд',
                    ],
                    subtitle: $supplier->type?->name,
                )->actions(fn (): string => (string) $this->cardForm(
                    route('admin.event-wizard.supplier'),
                    ['eventId' => $event->id, 'supplierId' => $supplier->id],
                    '⊕ Выбрать площадку',
                )),
            ], colSpan: 4, adaptiveColSpan: 12);
        }

        $components[] = Grid::make($cards, gap: 4);
        $components[] = PaginatorComponent::make(
            PagePaginator::laravelPaginator(
                array_fill(0, count($result->items), []),
                $result->total,
                $perPage,
                $page,
            ),
        );

        return $components;
    }

    /**
     * Шаг «Выбор зала»: залы выбранной площадки (категория «Зал
     * площадки»), у каждого — кнопка «Выбрать» (добавляет зал услугой
     * в заявку).
     *
     * @return list<ComponentContract>
     */
    private function hallStep(EventDto $event): array
    {
        if ($event->supplier === null) {
            return [
                Alert::make(type: 'info')->content('Сначала выберите площадку на первом шаге.'),
                ActionButton::make('К поиску площадки', $this->wizardUrl($event->id, 'supplier')),
            ];
        }

        try {
            $halls = $this->supplierAmenities($event->supplier->id, [9]);
        } catch (UniMiceApiException $exception) {
            return [Alert::make(type: 'error')->content($exception->getMessage())];
        }

        if ($halls === []) {
            return [
                Alert::make(type: 'info')->content('У площадки «'.$event->supplier->name.'» нет залов в каталоге.'),
                $this->requestModal($event, 'hall', 'Нет подходящего зала?', 'Запрос на добавление зала'),
            ];
        }

        $cards = [];

        foreach ($halls as $hall) {
            $data = is_array($hall['additionalData'] ?? null) ? $hall['additionalData'] : [];

            $cards[] = Column::make([
                Card::make(
                    title: (string) ($hall['name'] ?? '—'),
                    values: [
                        'Площадь, м²' => $data['size'] ?? '—',
                        'Вместимость' => $data['capacity'] ?? '—',
                        'Рассадки' => $data['seats'] ?? '—',
                        'Стоимость' => isset($hall['referenceAmount']) && is_numeric($hall['referenceAmount'])
                            ? number_format((float) $hall['referenceAmount'], 2, ',', ' ').' ₽'
                            : '—',
                    ],
                )->actions(fn (): string => (string) $this->cardForm(
                    route('admin.event-wizard.hall'),
                    [
                        'eventId' => $event->id,
                        'amenityId' => (int) $hall['id'],
                        'name' => (string) ($hall['name'] ?? 'Зал'),
                        'price' => (float) ($hall['referenceAmount'] ?? 0),
                        'categoryId' => 9,
                    ],
                    '⊕ Выбрать зал',
                )),
            ], colSpan: 4, adaptiveColSpan: 12);
        }

        return [
            Heading::make('Залы площадки «'.$event->supplier->name.'»'),
            Grid::make($cards, gap: 4),
            $this->requestModal($event, 'hall', 'Нет подходящего зала?', 'Запрос на добавление зала'),
        ];
    }

    /**
     * Шаг «Оборудование»: услуги площадки категорий «Услуги площадки»
     * и «Оборудование площадки» + модалка «Под запрос».
     *
     * @return list<ComponentContract>
     */
    private function equipmentStep(EventDto $event): array
    {
        if ($event->supplier === null) {
            return [
                Alert::make(type: 'info')->content('Сначала выберите площадку на первом шаге.'),
                ActionButton::make('К поиску площадки', $this->wizardUrl($event->id, 'supplier')),
            ];
        }

        try {
            $equipment = $this->supplierAmenities($event->supplier->id, self::EQUIPMENT_CATEGORY_IDS);
        } catch (UniMiceApiException $exception) {
            return [Alert::make(type: 'error')->content($exception->getMessage())];
        }

        $components = [
            Heading::make('Оборудование площадки «'.$event->supplier->name.'»'),
            $this->requestModal($event, 'equipment', 'Добавить оборудование под запрос', 'Добавить оборудование под запрос'),
        ];

        if ($equipment === []) {
            $components[] = Alert::make(type: 'info')->content('Оборудование в каталоге площадки не найдено.');

            return $components;
        }

        $cards = [];

        foreach ($equipment as $item) {
            $cards[] = Column::make([
                Card::make(
                    title: (string) ($item['name'] ?? '—'),
                    subtitle: is_array($item['category'] ?? null) ? ($item['category']['name'] ?? null) : null,
                    values: [
                        'Стоимость' => isset($item['referenceAmount']) && is_numeric($item['referenceAmount'])
                            ? number_format((float) $item['referenceAmount'], 2, ',', ' ').' ₽'
                            : '—',
                    ],
                ),
            ], colSpan: 4, adaptiveColSpan: 12);
        }

        $components[] = Grid::make($cards, gap: 4);

        return $components;
    }

    /**
     * Шаг «Добавление питания»: упрощённая форма (бюджет/описание/
     * комментарий), добавляется услуга категории «Питание».
     *
     * @return list<ComponentContract>
     */
    private function mealStep(EventDto $event): array
    {
        return [
            Heading::make('Добавление питания'),
            FormBuilder::make()
                ->action(route('admin.event-wizard.meal'))
                ->method(FormMethod::POST)
                ->fields([
                    Hidden::make('eventId', 'eventId')->fill($event->id),
                    Number::make('Бюджет, ₽', 'budget')->min(0),
                    Text::make('Описание', 'description'),
                    Text::make('Комментарий', 'comment'),
                ])
                ->submit('Добавить'),
        ];
    }

    /**
     * Шаг «Дополнительные услуги»: упрощённая форма (категория +
     * название + бюджет) и список уже добавленных услуг с удалением.
     *
     * @return list<ComponentContract>
     */
    private function extraStep(EventDto $event): array
    {
        $components = [
            Heading::make('Дополнительные услуги'),
            FormBuilder::make()
                ->action(route('admin.event-wizard.extra'))
                ->method(FormMethod::POST)
                ->fields([
                    Hidden::make('eventId', 'eventId')->fill($event->id),
                    Select::make('Категория услуги', 'categoryId')
                        ->options($this->extraCategoryOptions())
                        ->required()
                        ->searchable(),
                    Text::make('Название', 'name')->required(),
                    Number::make('Бюджет, ₽', 'budget')->min(0),
                    Text::make('Описание', 'description'),
                    Text::make('Комментарий', 'comment'),
                ])
                ->submit('Добавить'),
        ];

        try {
            $amenities = app(EventsEndpoint::class)->amenities($event->id);
        } catch (UniMiceApiException $exception) {
            $components[] = Alert::make(type: 'error')->content($exception->getMessage());

            return $components;
        }

        if ($amenities === []) {
            $components[] = Alert::make(type: 'info')->content('Услуги пока не добавлены.');

            return $components;
        }

        $cards = [];

        foreach ($amenities as $amenity) {
            $column = [
                Card::make(
                    title: (string) ($amenity['name'] ?? '—'),
                    subtitle: is_array($amenity['category'] ?? null) ? ($amenity['category']['name'] ?? null) : null,
                    values: [
                        'Бюджет' => isset($amenity['budget']) && is_numeric($amenity['budget']) && (float) $amenity['budget'] > 0
                            ? number_format((float) $amenity['budget'], 2, ',', ' ').' ₽'
                            : '—',
                        'Поставщик' => is_array($amenity['supplier'] ?? null)
                            ? (string) ($amenity['supplier']['name'] ?? '—')
                            : '—',
                    ],
                ),
            ];

            if (isset($amenity['id']) && is_numeric($amenity['id'])) {
                $column[] = $this->cardForm(
                    route('admin.event-wizard.amenity-delete'),
                    ['eventId' => $event->id, 'amenityByEventId' => (int) $amenity['id']],
                    'Удалить',
                );
            }

            $cards[] = Column::make($column, colSpan: 4, adaptiveColSpan: 12);
        }

        $components[] = Grid::make($cards, gap: 4);

        return $components;
    }

    /**
     * Модалка «Нет подходящего варианта» — форма запроса на добавление
     * (POST /suppliers/request), редирект обратно на текущий шаг.
     */
    private function requestModal(EventDto $event, string $step, string $button, string $title): Modal
    {
        return Modal::make(
            $title,
            components: [
                FormBuilder::make()
                    ->action(route('admin.event-wizard.request'))
                    ->method(FormMethod::POST)
                    ->fields([
                        Hidden::make('eventId', 'eventId')->fill($event->id),
                        Hidden::make('step', 'step')->fill($step),
                        Text::make('Название площадки, зала или оборудования', 'name')->required(),
                        Textarea::make('Описание', 'description')->required(),
                    ])
                    ->submit('Отправить'),
            ],
            outer: ActionButton::make($button)->secondary(),
            name: 'request-'.$step.'-'.$event->id,
        );
    }

    /**
     * Мини-форма-действие для карточки: скрытые поля + одна кнопка.
     *
     * @param  array<string, int|float|string>  $hidden
     */
    private function cardForm(string $route, array $hidden, string $label): FormBuilder
    {
        $fields = [];

        foreach ($hidden as $name => $value) {
            $fields[] = Hidden::make($name, $name)->fill($value);
        }

        return FormBuilder::make()
            ->action($route)
            ->method(FormMethod::POST)
            ->fields($fields)
            ->submit($label);
    }

    /**
     * Фильтр-панель шага «Поиск площадки» — повторяет каталог
     * площадок (VenuesPage), action сохраняет eventId и step.
     */
    private function supplierFilterForm(EventDto $event, array $filters, int $perPage): ComponentContract
    {
        return FormBuilder::make()
            ->action($this->wizardUrl($event->id, 'supplier'))
            ->method(FormMethod::GET)
            ->fields([
                Grid::make([
                    Column::make([Text::make('Название', 'name')], colSpan: 3, adaptiveColSpan: 6),
                    Column::make([
                        Select::make('Типы', 'type')
                            ->multiple()
                            ->options($this->venueTypeOptions()),
                    ], colSpan: 3, adaptiveColSpan: 6),
                    Column::make([$this->cityField()], colSpan: 2, adaptiveColSpan: 6),
                    Column::make([Text::make('Адрес', 'address')], colSpan: 2, adaptiveColSpan: 6),
                    Column::make([
                        Select::make('Звёздность', 'stars')
                            ->multiple()
                            ->options([
                                5 => '★★★★★',
                                4 => '★★★★',
                                3 => '★★★',
                                2 => '★★',
                                1 => '★',
                                0 => 'Без звёзд',
                            ]),
                    ], colSpan: 2, adaptiveColSpan: 6),
                ], gap: 2),

                Divider::make(),

                Flex::make([
                    Number::make('Вместительность от', 'capacityMin')
                        ->wrapperClass('unimice-filter-num'),
                    Number::make('Площадь от, м²', 'sizeMin')
                        ->wrapperClass('unimice-filter-num'),
                    Number::make('Стоимость от', 'priceMin')
                        ->wrapperClass('unimice-filter-num'),
                    Checkbox::make('Только избранные', 'isFavorite')
                        ->wrapperClass('unimice-filter-check'),
                ], justifyAlign: 'start'),
                Flex::make([
                    Number::make('Вместительность до', 'capacityMax')
                        ->wrapperClass('unimice-filter-num'),
                    Number::make('Площадь до, м²', 'sizeMax')
                        ->wrapperClass('unimice-filter-num'),
                    Number::make('Стоимость до', 'priceMax')
                        ->wrapperClass('unimice-filter-num'),
                    Select::make('На странице', 'limit')
                        ->options([
                            12 => '12',
                            24 => '24',
                            48 => '48',
                        ])
                        ->wrapperClass('unimice-filter-limit'),
                ], justifyAlign: 'start'),
            ])
            ->fill([
                'name' => $filters['name'],
                'address' => $filters['address'],
                'type' => $filters['typeSelected'],
                'stars' => $filters['stars'],
                'cityId' => $filters['cityId'],
                'priceMin' => $filters['priceMin'],
                'priceMax' => $filters['priceMax'],
                'sizeMin' => $filters['sizeMin'],
                'sizeMax' => $filters['sizeMax'],
                'capacityMin' => $filters['capacityMin'],
                'capacityMax' => $filters['capacityMax'],
                'isFavorite' => $filters['isFavorite'],
                'limit' => $perPage,
            ])
            ->buttons([
                ActionButton::make('Сбросить', $this->wizardUrl($event->id, 'supplier'))->secondary(),
            ])
            ->submit('Найти');
    }

    /**
     * Услуги поставщика, отфильтрованные по вложенной категории.
     *
     * @param  list<int>  $categoryIds
     * @return list<array<string, mixed>>
     *
     * @throws UniMiceApiException
     */
    private function supplierAmenities(int $supplierId, array $categoryIds): array
    {
        $this->supplierAmenitiesCache ??= app(SuppliersEndpoint::class)->amenities($supplierId);

        return array_values(array_filter(
            $this->supplierAmenitiesCache,
            static fn (array $item): bool => in_array(
                (int) (is_array($item['category'] ?? null) ? ($item['category']['id'] ?? 0) : 0),
                $categoryIds,
                true,
            ),
        ));
    }

    /**
     * Категории услуг для таба «Дополнительные услуги» (1–7, как в
     * Appsmith) — из кешированного справочника GET /amenities/categories.
     *
     * @return array<int, string>
     */
    private function extraCategoryOptions(): array
    {
        try {
            $items = Cache::remember(
                self::AMENITY_CATEGORIES_CACHE_KEY,
                now()->addHour(),
                fn (): array => app(EventsEndpoint::class)->amenityCategories(),
            );
        } catch (Throwable) {
            return [];
        }

        $options = [];

        foreach ($items as $item) {
            if (in_array($item['id'], self::EXTRA_CATEGORY_IDS, true)) {
                $options[$item['id']] = $item['name'];
            }
        }

        return $options;
    }

    private function isFee(): bool
    {
        return request()->query('category') === self::CATEGORY_FEE;
    }

    /**
     * Подпись уже выбранного города (рендер формы после ошибки
     * валидации): иначе select с async-опциями покажет «пустое»
     * выбранное значение — label приезжает только из поиска.
     *
     * @return array<int, string>
     */
    private function selectedCityOptions(): array
    {
        $cityId = filter_var(old('cityId'), FILTER_VALIDATE_INT);

        if ($cityId === false || $cityId <= 0) {
            return [];
        }

        try {
            $city = app(EventsEndpoint::class)->city($cityId);
        } catch (UniMiceApiException) {
            return [];
        }

        return [$city->id => $city->name];
    }

    /**
     * @return array<int, string>
     */
    private function eventTypeOptions(): array
    {
        try {
            $types = app(EventsEndpoint::class)->types();
        } catch (UniMiceApiException) {
            return [];
        }

        $options = [];

        foreach ($types as $type) {
            $options[$type->id] = $type->name;
        }

        return $options;
    }

    /** Город: async-select (поиск по вводу), как в каталоге площадок. */
    private function cityField(): Select
    {
        $options = [];

        $cityId = filter_var(request()->query('cityId'), FILTER_VALIDATE_INT);

        if ($cityId !== false && $cityId > 0) {
            try {
                $city = app(EventsEndpoint::class)->city($cityId);
                $options[$city->id] = $city->name;
            } catch (Throwable) {
                // город не найден — оставляем пустым
            }
        }

        return Select::make('Город', 'cityId')
            ->options($options)
            ->async(route('admin.event-create.cities'))
            ->nullable();
    }

    /** Типы-площадки из кешированного справочника (не-площадки отбрасываем). */
    private function venueTypeOptions(): array
    {
        try {
            $items = Cache::remember(
                self::TYPES_CACHE_KEY,
                now()->addHour(),
                fn (): array => app(SuppliersEndpoint::class)->types()->toArray(),
            );

            /** @var DataCollection<int, SupplierTypeDto> $types */
            $types = SupplierTypeDto::collect($items, DataCollection::class);
        } catch (Throwable) {
            return [];
        }

        $options = [];

        foreach ($types as $type) {
            if (in_array($type->id, SuppliersEndpoint::VENUE_TYPE_IDS, true)) {
                $options[$type->id] = $type->name;
            }
        }

        return $options;
    }

    /**
     * Чтение фильтров площадок из GET-параметров. Мусор отбрасываем,
     * числа приводим к типам, пустое — в null.
     */
    private function filters(): array
    {
        $query = request()->query();

        return [
            'name' => $this->string($query['name'] ?? null),
            'address' => $this->string($query['address'] ?? null),
            'cityId' => $this->int($query['cityId'] ?? null),
            'typeIds' => $this->intList($query['type'] ?? null, SuppliersEndpoint::VENUE_TYPE_IDS),
            'typeSelected' => $this->intList($query['type'] ?? null, null) ?? [],
            'stars' => $this->intList($query['stars'] ?? null, null),
            'priceMin' => $this->floatOrNull($query['priceMin'] ?? null),
            'priceMax' => $this->floatOrNull($query['priceMax'] ?? null),
            'sizeMin' => $this->int($query['sizeMin'] ?? null),
            'sizeMax' => $this->int($query['sizeMax'] ?? null),
            'capacityMin' => $this->int($query['capacityMin'] ?? null),
            'capacityMax' => $this->int($query['capacityMax'] ?? null),
            'isFavorite' => filter_var($query['isFavorite'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /** Записей на странице из ?limit= (только допустимые значения). */
    private function perPage(): int
    {
        $limit = filter_var(request()->query('limit'), FILTER_VALIDATE_INT);

        return in_array($limit, self::PER_PAGE_OPTIONS, true) ? $limit : 12;
    }

    private function wizardUrl(int $eventId, string $step): string
    {
        return url('/admin/page/'.self::URI.'?eventId='.$eventId.'&step='.$step);
    }

    private function string(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : $value;
    }

    private function int(mixed $value): ?int
    {
        $value = filter_var($value, FILTER_VALIDATE_INT);

        return $value === false ? null : $value;
    }

    private function floatOrNull(mixed $value): ?float
    {
        $value = filter_var($value, FILTER_VALIDATE_FLOAT);

        return $value === false ? null : $value;
    }

    /**
     * Список целых из массива-параметра (?stars[]=2). Если параметр
     * не передан — дефолт (для типов это все типы-площадки).
     *
     * @return list<int>|null
     */
    private function intList(mixed $value, ?array $default): ?array
    {
        if ($value === null) {
            return $default;
        }

        $ids = [];

        foreach ((array) $value as $item) {
            $id = filter_var($item, FILTER_VALIDATE_INT);

            if ($id !== false && $id >= 0) {
                $ids[] = $id;
            }
        }

        $ids = array_values(array_unique($ids));

        return $ids === [] ? $default : $ids;
    }

    public static function feeTypeId(): int
    {
        return self::FEE_TYPE_ID;
    }
}
