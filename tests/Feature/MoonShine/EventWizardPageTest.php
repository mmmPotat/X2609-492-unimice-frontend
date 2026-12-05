<?php

declare(strict_types=1);

namespace Tests\Feature\MoonShine;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use MoonShine\Laravel\Models\MoonshineUser;
use Tests\TestCase;

/**
 * Мастер создания заявки: табы поверх ?eventId и POST-действия шагов.
 */
final class EventWizardPageTest extends TestCase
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

        Http::preventStrayRequests();
    }

    public function test_wizard_renders_tabs_with_event(): void
    {
        Http::fake($this->fakes());

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->get('/admin/page/event-create?eventId=5&step=hall');

        $response->assertOk();
        $response->assertSee('Поиск площадки');
        $response->assertSee('Выбор зала');
        $response->assertSee('Оборудование');
        $response->assertSee('Добавление питания');
        $response->assertSee('Дополнительные услуги');
        // сводка заявки и залы площадки
        $response->assertSee('Семинар');
        $response->assertSee('Третьяков+Морозов');
        $response->assertSee('Микрофон');
        $response->assertSee('Авиабилет'); // категория доп. услуг из справочника
        $response->assertSee('Питание (услуга)'); // уже добавленная услуга
    }

    public function test_hall_step_requires_selected_supplier(): void
    {
        Http::fake($this->fakes(withoutSupplier: true));

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->get('/admin/page/event-create?eventId=5&step=hall');

        $response->assertOk();
        $response->assertSee('Сначала выберите площадку');
    }

    public function test_select_supplier_patches_event_and_redirects_to_hall_step(): void
    {
        Http::fake($this->fakes());

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->post('/admin/event-wizard/supplier', ['eventId' => 5, 'supplierId' => 370]);

        $response->assertRedirect('/admin/page/event-create?eventId=5&step=hall');

        // PATCH уходит с полным набором полей + выбранный поставщик
        Http::assertSent(static function ($request) {
            $data = $request->data();

            return $request->method() === 'PATCH'
                && str_contains($request->url(), '/events/5')
                && ($data['supplierId'] ?? null) === 370
                && ($data['title'] ?? null) === 'Семинар'
                && ($data['statusId'] ?? null) === 1
                && ($data['cityId'] ?? null) === 6
                && ($data['participantsCount'] ?? null) === 10;
        });
    }

    public function test_select_supplier_requires_supplier_id(): void
    {
        Http::fake($this->fakes());

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->post('/admin/event-wizard/supplier', ['eventId' => 5]);

        $response->assertSessionHasErrors('supplierId');
    }

    public function test_add_extra_posts_amenity_with_category(): void
    {
        Http::fake($this->fakes());

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->post('/admin/event-wizard/extra', [
                'eventId' => 5,
                'categoryId' => 2,
                'name' => 'Авиабилеты делегации',
                'budget' => 80000,
            ]);

        $response->assertRedirect('/admin/page/event-create?eventId=5&step=extra');

        Http::assertSent(static function ($request) {
            $data = $request->data();

            return $request->method() === 'POST'
                && str_contains($request->url(), '/events/5/amenities')
                && ($data['categoryId'] ?? null) === 2
                && ($data['name'] ?? null) === 'Авиабилеты делегации'
                && ($data['budget'] ?? null) === 80000.0
                && ($data['supplierId'] ?? null) === 370;
        });
    }

    public function test_add_meal_posts_amenity_with_meal_category(): void
    {
        Http::fake($this->fakes());

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->post('/admin/event-wizard/meal', [
                'eventId' => 5,
                'budget' => 50000,
                'description' => 'Кофе-брейк',
            ]);

        $response->assertRedirect('/admin/page/event-create?eventId=5&step=meal');

        Http::assertSent(static function ($request) {
            $data = $request->data();

            return $request->method() === 'POST'
                && ($data['categoryId'] ?? null) === 14
                && ($data['name'] ?? null) === 'Питание';
        });
    }

    public function test_request_supplier_posts_supplier_request(): void
    {
        Http::fake([
            ...$this->fakes(),
            '*/suppliers/request' => Http::response(['status' => 'success']),
        ]);

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->post('/admin/event-wizard/request', [
                'eventId' => 5,
                'step' => 'hall',
                'name' => 'Новый зал',
                'description' => 'Нужен зал на 300 человек',
            ]);

        $response->assertRedirect('/admin/page/event-create?eventId=5&step=hall');

        Http::assertSent(static function ($request) {
            $data = $request->data();

            return $request->method() === 'POST'
                && str_contains($request->url(), '/suppliers/request')
                && ($data['name'] ?? null) === 'Новый зал'
                && isset($data['userId']);
        });
    }

    public function test_delete_amenity_redirects_with_success(): void
    {
        Http::fake([
            ...$this->fakes(),
            '*/events/5/amenities/1185' => Http::response(['status' => 'success']),
        ]);

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->post('/admin/event-wizard/amenity-delete', [
                'eventId' => 5,
                'amenityByEventId' => 1185,
            ]);

        $response->assertRedirect('/admin/page/event-create?eventId=5&step=extra');
        $response->assertSessionHas('wizardSuccess');
    }

    /**
     * @return array<string, Response>
     */
    private function fakes(bool $withoutSupplier = false): array
    {
        $event = [
            'id' => 5,
            'title' => 'Семинар',
            'description' => '',
            'status' => ['id' => 1, 'name' => 'Черновик', 'nameEn' => 'Draft'],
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
            'supplier' => $withoutSupplier ? null : [
                'id' => 370,
                'name' => 'Mercure Москва Павелецкая',
                'nameEn' => 'Mercure Москва Павелецкая',
            ],
            'supplierName' => $withoutSupplier ? null : 'Mercure Москва Павелецкая',
            'venue' => 'Конференц-зал',
            'clientLegalEntity' => null,
            'agencyLegalEntity' => ['id' => 5, 'name' => 'IBC'],
            'participantsCount' => 10,
            'createdAt' => '2026-10-29T18:26:25+03:00',
            'canApprove' => false,
        ];

        return [
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/users/me' => Http::response([
                'status' => 'success',
                'data' => ['user' => ['id' => 690, 'email' => 'bot@example.com']],
            ]),
            '*/events/5' => Http::response(['status' => 'success', 'data' => $event]),
            '*/events/5/amenities' => Http::response([
                'status' => 'success',
                'data' => ['items' => [
                    [
                        'id' => 1185,
                        'name' => 'Питание (услуга)',
                        'category' => ['id' => 14, 'name' => 'Питание'],
                        'budget' => 50000,
                        'supplier' => ['id' => 370, 'name' => 'Mercure Москва Павелецкая'],
                    ],
                ]],
            ]),
            '*/suppliers/types' => Http::response([
                'status' => 'success',
                'data' => ['items' => [
                    ['id' => 1, 'name' => 'Отель', 'nameEn' => 'Hotel', 'description' => null],
                ]],
            ]),
            '*/suppliers/370/amenities' => Http::response([
                'status' => 'success',
                'data' => ['items' => [
                    [
                        'id' => 1039,
                        'name' => 'Третьяков+Морозов',
                        'referenceAmount' => 100000,
                        'category' => ['id' => 9, 'name' => 'Зал площадки'],
                        'additionalData' => ['size' => 240, 'capacity' => 190, 'seats' => ''],
                    ],
                    [
                        'id' => 2001,
                        'name' => 'Микрофон',
                        'referenceAmount' => 1500,
                        'category' => ['id' => 11, 'name' => 'Оборудование площадки'],
                        'additionalData' => [],
                    ],
                ]],
            ]),
            '*/amenities/categories' => Http::response([
                'status' => 'success',
                'data' => ['items' => [
                    ['id' => 1, 'name' => 'Разное'],
                    ['id' => 2, 'name' => 'Авиабилет'],
                    ['id' => 14, 'name' => 'Питание'],
                ]],
            ]),
            '*/suppliers*' => Http::response([
                'status' => 'success',
                'data' => [
                    'items' => [
                        [
                            'id' => 370,
                            'name' => 'Mercure Москва Павелецкая',
                            'address' => 'Ул. Павелецкая',
                            'stars' => 4,
                            'isFavorite' => false,
                            'city' => ['id' => 6, 'name' => 'Москва'],
                            'type' => ['id' => 1, 'name' => 'Отель'],
                        ],
                    ],
                    'total' => 1,
                ],
            ]),
        ];
    }
}
