<?php

declare(strict_types=1);

namespace Tests\Feature\Services\UniMice;

use App\Services\UniMice\Endpoints\EventsEndpoint;
use App\Services\UniMice\UniMiceClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class EventWizardEndpointsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'unimice.base_url' => 'https://api.unimice.test',
            'unimice.auth.email' => 'bot@example.com',
            'unimice.auth.password' => 'secret',
        ]);

        Cache::flush();
    }

    public function test_update_sends_patch_with_full_payload(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/events/5' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 5,
                    'title' => 'Семинар',
                    'description' => '',
                    'status' => ['id' => 1, 'name' => 'Черновик'],
                    'type' => ['id' => 1, 'name' => 'Конференция'],
                    'category' => ['id' => 3, 'name' => 'Мероприятие', 'arrangementFee' => false],
                    'city' => ['id' => 6, 'name' => 'Москва'],
                    'startDate' => '2026-11-01T10:00:00+03:00',
                    'finishDate' => '2026-11-01T18:00:00+03:00',
                    'startDateFormat' => '01-11-2026',
                    'finishDateFormat' => '01-11-2026',
                    'supplierName' => null,
                    'venue' => null,
                    'clientLegalEntity' => null,
                    'agencyLegalEntity' => null,
                    'participantsCount' => 10,
                    'createdAt' => '2026-10-29T18:26:25+03:00',
                    'canApprove' => false,
                ],
            ]),
        ]);

        $event = (new EventsEndpoint(new UniMiceClient))->update(5, ['title' => 'Семинар', 'supplierId' => 370]);

        Http::assertSent(static function ($request) {
            return $request->method() === 'PATCH'
                && str_contains($request->url(), '/events/5')
                && ($request->data()['supplierId'] ?? null) === 370;
        });

        $this->assertSame(5, $event->id);
    }

    public function test_add_amenity_posts_body(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/events/5/amenities' => Http::response(['status' => 'success', 'data' => []]),
        ]);

        (new EventsEndpoint(new UniMiceClient))->addAmenity(5, [
            'name' => 'Питание',
            'categoryId' => 14,
        ]);

        Http::assertSent(static function ($request) {
            return $request->method() === 'POST'
                && str_contains($request->url(), '/events/5/amenities')
                && ($request->data()['name'] ?? null) === 'Питание'
                && ($request->data()['categoryId'] ?? null) === 14;
        });
    }

    public function test_amenities_returns_raw_items(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/events/5/amenities' => Http::response([
                'status' => 'success',
                'data' => ['items' => [
                    ['id' => 1185, 'name' => 'Зал', 'categoryId' => 9],
                ]],
            ]),
        ]);

        $amenities = (new EventsEndpoint(new UniMiceClient))->amenities(5);

        $this->assertCount(1, $amenities);
        $this->assertSame('Зал', $amenities[0]['name']);
    }

    public function test_delete_amenity_sends_delete(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/events/5/amenities/1185' => Http::response(['status' => 'success']),
        ]);

        (new EventsEndpoint(new UniMiceClient))->deleteAmenity(5, 1185);

        Http::assertSent(static function ($request) {
            return $request->method() === 'DELETE'
                && str_contains($request->url(), '/events/5/amenities/1185');
        });
    }

    public function test_amenity_categories_maps_and_caches(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/amenities/categories' => Http::response([
                'status' => 'success',
                'data' => ['items' => [
                    ['id' => 1, 'name' => 'Разное'],
                    ['id' => 14, 'name' => 'Питание'],
                ]],
            ]),
        ]);

        $endpoint = new EventsEndpoint(new UniMiceClient);

        $first = $endpoint->amenityCategories();
        $second = $endpoint->amenityCategories();

        $this->assertSame([['id' => 1, 'name' => 'Разное'], ['id' => 14, 'name' => 'Питание']], $first);
        $this->assertSame($first, $second);

        // второй вызов — из кеша, запрос к API один
        Http::assertSentCount(2); // login + categories
    }
}
