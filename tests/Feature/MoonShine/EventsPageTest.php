<?php

declare(strict_types=1);

namespace Tests\Feature\MoonShine;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use MoonShine\Laravel\Models\MoonshineUser;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

final class EventsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'unimice.base_url' => 'https://api.unimice.test',
            'unimice.auth.email' => 'bot@example.com',
            'unimice.auth.password' => 'secret',
        ]);
    }

    public function test_page_renders_events_and_status_filter_chips(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            // порядок важен: специфичный паттерн до общего
            '*/events/statuses' => Http::response([
                'status' => 'success',
                'data' => ['items' => [
                    ['id' => 1, 'name' => 'Черновик', 'nameEn' => 'Draft'],
                    ['id' => 2, 'name' => 'Новая заявка', 'nameEn' => 'New'],
                ]],
            ]),
            '*/events*' => Http::response([
                'status' => 'success',
                'data' => ['events' => [$this->fakeEvent()]],
            ]),
        ]);

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->get('/admin/page/events-page');

        $response->assertOk();
        $response->assertSee('Новая заявка'); // чип фильтра
        $response->assertSee('Конференция в Москве'); // строка таблицы
    }

    public function test_status_query_parameter_is_passed_to_api(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/events/statuses' => Http::response([
                'status' => 'success',
                'data' => ['items' => [
                    ['id' => 1, 'name' => 'Черновик', 'nameEn' => 'Draft'],
                    ['id' => 2, 'name' => 'Новая заявка', 'nameEn' => 'New'],
                ]],
            ]),
            '*/events*' => Http::response([
                'status' => 'success',
                'data' => ['events' => []],
            ]),
        ]);

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->get('/admin/page/events-page?status[]=2&status[]=6');

        $response->assertOk();

        Http::assertSent(static function ($request) {
            return ($request->data()['statusIds'] ?? null) === '[2,6]';
        });
    }

    public function test_pagination_slices_rows_and_keeps_status_filter(): void
    {
        $events = [];

        foreach (range(1, 20) as $i) {
            $events[] = array_merge($this->fakeEvent(), [
                'id' => $i,
                'title' => 'Заявка '.$i,
            ]);
        }

        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/events/statuses' => Http::response([
                'status' => 'success',
                'data' => ['items' => [
                    ['id' => 1, 'name' => 'Черновик', 'nameEn' => 'Draft'],
                    ['id' => 2, 'name' => 'Новая заявка', 'nameEn' => 'New'],
                ]],
            ]),
            '*/events*' => Http::response([
                'status' => 'success',
                'data' => ['events' => $events],
            ]),
        ]);

        // первая страница: 15 из 20, фильтр статуса в ссылках сохраняется
        $first = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->get('/admin/page/events-page?status[]=2');

        $first->assertOk();
        $first->assertSee('Заявка 15');
        $first->assertDontSee('Заявка 16');
        $first->assertSee('page=2');
        $first->assertSee('status%5B0%5D=2');

        // вторая страница: оставшиеся 5
        $second = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->get('/admin/page/events-page?status[]=2&page=2');

        $second->assertOk();
        $second->assertSee('Заявка 16');
        $second->assertSee('Заявка 20');
        $second->assertDontSee('Заявка 15');
    }

    public function test_pagination_clamps_out_of_range_page_to_last_one(): void
    {
        $events = [];

        foreach (range(1, 20) as $i) {
            $events[] = array_merge($this->fakeEvent(), [
                'id' => $i,
                'title' => 'Заявка '.$i,
            ]);
        }

        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/events/statuses' => Http::response([
                'status' => 'success',
                'data' => ['items' => [
                    ['id' => 1, 'name' => 'Черновик', 'nameEn' => 'Draft'],
                ]],
            ]),
            '*/events*' => Http::response([
                'status' => 'success',
                'data' => ['events' => $events],
            ]),
        ]);

        // ?page= за пределами выборки: показываем последнюю страницу,
        // а не пустую таблицу со счётчиком «1 to 1»
        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->get('/admin/page/events-page?page=99');

        $response->assertOk();
        $response->assertSee('Заявка 20');
        $response->assertDontSee('Заявка 15');
    }

    public function test_page_works_without_filters(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/events/statuses' => Http::response([
                'status' => 'success',
                'data' => ['items' => [
                    ['id' => 1, 'name' => 'Черновик', 'nameEn' => 'Draft'],
                ]],
            ]),
            '*/events*' => Http::response([
                'status' => 'success',
                'data' => ['events' => []],
            ]),
        ]);

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->get('/admin/page/events-page');

        $response->assertOk();

        Http::assertSent(static function ($request) {
            return ($request->url() === 'https://api.unimice.test/events')
                && ! isset($request->data()['statusIds']);
        });
    }

    public function test_page_renders_twice_with_serialized_cache(): void
    {
        // Регрессия: DataCollection spatie-data нельзя класть в кеш как
        // объект (сериализация ломается), поэтому чипы строятся из
        // plain-массива. Только сериализующий store (database) ловит баг.
        config(['cache.default' => 'database']);

        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/events/statuses' => Http::response([
                'status' => 'success',
                'data' => ['items' => [
                    ['id' => 1, 'name' => 'Черновик', 'nameEn' => 'Draft'],
                ]],
            ]),
            '*/events*' => Http::response([
                'status' => 'success',
                'data' => ['events' => []],
            ]),
        ]);

        $user = MoonshineUser::factory()->create();

        // второй запрос читает справочник из кеша — там баг и проявлялся
        $this->actingAs($user, 'moonshine')->get('/admin/page/events-page')->assertOk();
        $this->actingAs($user, 'moonshine')->get('/admin/page/events-page')->assertOk();
    }

    public function test_list_rows_have_open_buttons(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/events/statuses' => Http::response([
                'status' => 'success',
                'data' => ['items' => [
                    ['id' => 2, 'name' => 'Новая заявка', 'nameEn' => 'New'],
                ]],
            ]),
            '*/events*' => Http::response([
                'status' => 'success',
                'data' => ['events' => [$this->fakeEvent()]],
            ]),
        ]);

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->get('/admin/page/events-page');

        $response->assertOk();
        // название заявки — ссылка на карточку (id из fakeEvent),
        // строка целиком кликабельна через растянутую ссылку
        $response->assertSee('event-detail?id=1', escape: false);
        $response->assertSee('Конференция в Москве');
        $response->assertSee('unimice-clickable-rows', escape: false);
        $response->assertSee('unimice-row-link', escape: false);
    }

    public function test_filter_params_are_passed_to_api_and_search_is_local(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/events/statuses' => Http::response([
                'status' => 'success',
                'data' => ['items' => [
                    ['id' => 2, 'name' => 'Новая заявка', 'nameEn' => 'New'],
                ]],
            ]),
            '*/events/categories' => Http::response([
                'status' => 'success',
                'data' => ['items' => [
                    ['id' => 3, 'code' => ['name' => 'Event', 'value' => 'event'], 'name' => 'Мероприятие', 'nameEn' => 'Event', 'arrangementFee' => false],
                ]],
            ]),
            '*/events*' => Http::response([
                'status' => 'success',
                'data' => ['events' => [
                    $this->fakeEvent(),
                    array_merge($this->fakeEvent(), [
                        'id' => 2,
                        'title' => 'Семинар по офтальмологии',
                        'type' => ['id' => 2, 'name' => 'Семинар', 'nameEn' => 'Seminar'],
                        'status' => ['id' => 6, 'name' => 'Завершённая', 'nameEn' => 'Completed'],
                    ]),
                ]],
            ]),
        ]);

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->get('/admin/page/events-page?category=3&city=6&date_from=2026-10-01&date_to=2026-12-31&initiator=687&aobserver=690&client=5&legal_entity=7&manager=690');

        $response->assertOk();

        // справочные фильтры уходят в API (id кодируются строкой "[6]")
        Http::assertSent(static function ($request) {
            $data = $request->data();

            return ($data['categoryIds'] ?? null) === '[3]'
                && ($data['cityIds'] ?? null) === '[6]'
                && ($data['clientIds'] ?? null) === '[5]'
                && ($data['clientLegalEntityIds'] ?? null) === '[7]'
                && ($data['agencyManagerIds'] ?? null) === '[690]'
                && ($data['clientInitiatorIds'] ?? null) === '[687]'
                && ($data['agencyObserverIds'] ?? null) === '[690]'
                && ($data['startDate'] ?? null) === '2026-10-01'
                && ($data['finishDate'] ?? null) === '2026-12-31';
        });

        // все двенадцать полей панели фильтров на месте, кнопка — «Найти»
        foreach ([
            'Дата начала заявки',
            'Дата завершения заявки',
            'Статусы заявки',
            'Город',
            'Инициаторы клиента',
            'Наблюдатели клиента',
            'Категория заявки',
            'Типы мероприятий',
            'Менеджеры агентства',
            'Наблюдатели агентства',
            'Клиент',
            'Юр. лица клиента',
        ] as $label) {
            $response->assertSee($label);
        }
        $response->assertSee('Найти');
        $response->assertSee('unimice-events-filter', escape: false);
        $response->assertSee('Скачать XLSX');
        $response->assertSee('admin/events/export', escape: false);
    }

    public function test_export_downloads_xlsx_with_filtered_events(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/events*' => Http::response([
                'status' => 'success',
                'data' => ['events' => [$this->fakeEvent()]],
            ]),
        ]);

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->get('/admin/events/export?q=Конференция');

        $response->assertOk();
        $this->assertStringContainsString(
            'spreadsheetml',
            (string) $response->headers->get('content-type'),
        );

        // файл валидный: через PhpSpreadsheet читается заголовок и строка
        $path = $response->getFile()->getPathname();
        $sheet = IOFactory::load($path)->getActiveSheet();
        $this->assertSame('ID', $sheet->getCell('A1')->getValue());
        $this->assertSame('Конференция в Москве', $sheet->getCell('B2')->getValue());
    }

    public function test_detail_page_renders_event_card(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/events/1' => Http::response([
                'status' => 'success',
                'data' => $this->fakeEvent(),
            ]),
        ]);

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->get('/admin/page/event-detail?id=1');

        $response->assertOk();
        $response->assertSee('Конференция в Москве');
        $response->assertSee('Параметры');
        $response->assertSee('Новая заявка');
        $response->assertSee('Москва');
    }

    public function test_detail_page_renders_all_sections_as_tabs(): void
    {
        $event = array_merge($this->fakeEvent(), [
            'clientLegalEntity' => [
                'id' => 29,
                'name' => 'ООО «Клиент»',
                'nameEn' => null,
                'clientId' => 23,
                'inn' => '1112223335',
                'kpp' => '999888777',
                'address' => 'Татищева 20/20',
                'vatRate' => '22',
                'createdAt' => '2026-01-01T00:00:00+03:00',
                'updatedAt' => null,
            ],
            'clientInitiator' => [
                'id' => 687,
                'email' => 'client@test.com',
                'firstName' => 'Иван',
                'lastName' => 'Клиентов',
                'middleName' => null,
                'post' => 'Менеджер',
                'phone' => '89001112233',
                'role' => ['id' => 1, 'name' => 'Сотрудник', 'nameEn' => 'Employee'],
                'client' => ['id' => 23, 'name' => 'ООО «Клиент»', 'nameEn' => null],
            ],
            'agencyManager' => [
                'id' => 690,
                'email' => 'agent@test.com',
                'firstName' => 'Агент',
                'lastName' => 'Студентов',
                'middleName' => 'Тестовый',
                'post' => 'Студент ФИИТ',
                'phone' => '89998887766',
            ],
            'eventFees' => [
                [
                    'id' => 252,
                    'eventId' => 1,
                    'name' => 'Орг. сбор',
                    'amount' => 1000.5,
                    'vatRate' => '22',
                    'description' => null,
                    'createdAt' => '2026-10-29T18:26:25+03:00',
                ],
            ],
            'extraFields' => [
                [
                    'id' => 56,
                    'name' => 'Номер РО',
                    'type' => 'input',
                    'required' => true,
                    'options' => [],
                    'value' => 'РО-123',
                    'eventExtraFieldValue' => null,
                ],
            ],
            'amountSummaries' => [
                'totalAmountServices' => ['withVat' => 0, 'withoutVat' => 0, 'vat' => 0],
                'totalAmountFees' => ['withVat' => 1220.61, 'withoutVat' => 1000, 'vat' => 220.61],
                'totalAmount' => ['withVat' => 1220.61, 'withoutVat' => 1000, 'vat' => 220.61],
            ],
        ]);

        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/events/1' => Http::response([
                'status' => 'success',
                'data' => $event,
            ]),
        ]);

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->get('/admin/page/event-detail?id=1');

        $response->assertOk();
        // заголовки всех табов
        foreach (['Общая информация', 'Клиент', 'Агентство', 'Участники', 'Услуги', 'Организационные взносы', 'Дополнительные поля'] as $tab) {
            $response->assertSee($tab);
        }
        // инициатор и менеджер
        $response->assertSee('Клиентов Иван');
        $response->assertSee('client@test.com');
        $response->assertSee('Студентов Агент Тестовый');
        // юр. лицо из fakeEvent
        $response->assertSee('1112223335');
        // взносы и суммы
        $response->assertSee('Орг. сбор');
        $response->assertSee('1 000,50 ₽');
        $response->assertSee('1 220,61 ₽');
        // доп. поля
        $response->assertSee('Номер РО');
        $response->assertSee('РО-123');
        // пустые разделы — дружелюбные заглушки
        $response->assertSee('Услуги не добавлены.');
    }

    public function test_detail_page_404_for_missing_event(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/events/999' => Http::response([
                'status' => 'error',
                'data' => null,
                'message' => 'Event not found',
                'errors' => null,
                'timestamp' => '2026-10-31 18:00:00',
            ], 404),
        ]);

        $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->get('/admin/page/event-detail?id=999')
            ->assertNotFound();
    }

    public function test_create_page_renders_form(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/events/types' => Http::response([
                'status' => 'success',
                'data' => ['items' => [
                    ['id' => 1, 'name' => 'Конференция', 'nameEn' => 'Conference'],
                ]],
            ]),
        ]);

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->get('/admin/page/event-create');

        $response->assertOk();
        $response->assertSee('Новое мероприятие');
        $response->assertSee('Создать и выбрать площадку');
        $response->assertSee('Конференция'); // опции справочника типов
        // select города провязан с эндпоинтом async-поиска
        // (в x-data URL JSON-экранирован: слэши с бэкслешем)
        $response->assertSee('event-create\/cities', escape: false);
    }

    public function test_create_page_fee_mode_fixes_type(): void
    {
        Http::fake(['*/auth/login' => Http::response(['token' => 'jwt-abc'])]);

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->get('/admin/page/event-create?category=fee');

        $response->assertOk();
        $response->assertSee('Новый орг. взнос');
        // текст info-алерта реально рендерится в слот (регрессия:
        // Alert::make('текст') кладёт текст в icon, а слот остаётся пустым)
        $response->assertSee('Тип заявки фиксирован');
        // тип фиксирован — справочник не запрашиваем
        Http::assertNotSent(static fn ($request) => str_contains((string) $request->url(), '/events/types'));
    }

    public function test_create_page_survives_invalid_old_date(): void
    {
        // Регрессия: поле Date MoonShine падает с TypeError на строке,
        // которую не разбирает strtotime (вендорный баг) — форма должна
        // просто перерендериться без подстановки таких значений
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/events/types' => Http::response([
                'status' => 'success',
                'data' => ['items' => [
                    ['id' => 1, 'name' => 'Конференция', 'nameEn' => 'Conference'],
                ]],
            ]),
        ]);

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->withSession(['_old_input' => ['startDate' => '12.12.121212', 'title' => 'Тест']])
            ->get('/admin/page/event-create');

        $response->assertOk();
        $response->assertSee('Тест'); // остальные old-значения на месте
    }

    public function test_detail_page_without_id_shows_warning(): void
    {
        Http::fake(['*/auth/login' => Http::response(['token' => 'jwt-abc'])]);

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->get('/admin/page/event-detail');

        $response->assertOk();
        $response->assertSee('Откройте заявку из списка заявок');
    }

    /**
     * @return array<string, mixed>
     */
    private function fakeEvent(): array
    {
        return [
            'id' => 1,
            'title' => 'Конференция в Москве',
            'description' => '',
            'status' => ['id' => 2, 'name' => 'Новая заявка', 'nameEn' => 'New'],
            'type' => ['id' => 1, 'name' => 'Конференция', 'nameEn' => 'Conference'],
            'category' => [
                'id' => 3,
                'code' => ['name' => 'Event', 'value' => 'event'],
                'name' => 'Мероприятие',
                'nameEn' => 'Event',
                'arrangementFee' => false,
            ],
            'city' => [
                'id' => 6,
                'name' => 'Москва',
                'nameEn' => 'Moscow',
                'country' => ['id' => 1, 'name' => 'Россия', 'nameEn' => 'Russia'],
                'timezone' => 'Europe/Moscow',
            ],
            'startDate' => '2026-11-01T10:00:00+03:00',
            'finishDate' => '2026-11-01T18:00:00+03:00',
            'startDateFormat' => '01-11-2026',
            'finishDateFormat' => '01-11-2026',
            'supplierName' => null,
            'venue' => 'Конференц-зал',
            'clientLegalEntity' => null,
            'agencyLegalEntity' => null,
            'participantsCount' => 10,
            'createdAt' => '2026-10-29T18:26:25+03:00',
            'canApprove' => false,
        ];
    }
}
