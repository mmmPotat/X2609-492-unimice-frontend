<?php

declare(strict_types=1);

namespace Tests\Feature\Services\UniMice;

use App\Services\UniMice\Dto\PhotoDto;
use App\Services\UniMice\Dto\SupplierDto;
use App\Services\UniMice\Endpoints\SuppliersEndpoint;
use App\Services\UniMice\UniMiceApiException;
use App\Services\UniMice\UniMiceClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class SuppliersEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'unimice.base_url' => 'https://api.unimice.test',
            'unimice.auth.email' => 'bot@example.com',
            'unimice.auth.password' => 'secret',
        ]);
    }

    public function test_get_maps_supplier_with_photos(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/suppliers/26' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 26,
                    'name' => 'Гранд-отель «Урал»',
                    'nameEn' => null,
                    'description' => 'Пятизвёздочный отель в центре.',
                    'city' => ['id' => 1, 'name' => 'Екатеринбург'],
                    'address' => 'ул. Ленина, 1',
                    'type' => ['id' => 1, 'name' => 'Отель'],
                    'status' => ['id' => 5, 'name' => 'Активен'],
                    'stars' => 5,
                    'photos' => [
                        ['id' => 1, 'name' => 'главный зал', 'uuid' => 'uuid-main-1', 'url' => 'https://x/y', 'isMain' => true, 'createdAt' => '2026-12-22T10:16:41+03:00'],
                        ['id' => 2, 'name' => 'фасад', 'uuid' => 'uuid-2', 'url' => 'https://x/z', 'isMain' => false, 'createdAt' => '2026-12-22T10:17:41+03:00'],
                    ],
                    'deletedAt' => null,
                    'isFavorite' => false,
                ],
            ]),
        ]);

        $supplier = (new SuppliersEndpoint(new UniMiceClient))->get(26);

        $this->assertInstanceOf(SupplierDto::class, $supplier);
        $this->assertSame(26, $supplier->id);
        $this->assertSame('Гранд-отель «Урал»', $supplier->name);
        $this->assertNotNull($supplier->photos);
        $this->assertCount(2, $supplier->photos);
        $this->assertInstanceOf(PhotoDto::class, $supplier->photos->first());
        $this->assertSame('uuid-main-1', $supplier->photos->first()->uuid);
        $this->assertTrue($supplier->photos->first()->isMain);
    }

    public function test_get_without_photos_maps_fine(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/suppliers/26' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 26,
                    'name' => 'Гранд-отель «Урал»',
                    'nameEn' => null,
                    'description' => null,
                    'city' => null,
                    'address' => null,
                    'type' => null,
                    'status' => null,
                    'stars' => null,
                    'photos' => null,
                    'deletedAt' => null,
                    'isFavorite' => false,
                ],
            ]),
        ]);

        $supplier = (new SuppliersEndpoint(new UniMiceClient))->get(26);

        $this->assertNull($supplier->photos);
        $this->assertNull($supplier->city);
        $this->assertFalse($supplier->isFavorite);
    }

    public function test_get_404_throws_typed_exception(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/suppliers/99' => Http::response([
                'status' => 'error',
                'message' => 'Not found',
            ], 404),
        ]);

        $this->expectException(UniMiceApiException::class);

        (new SuppliersEndpoint(new UniMiceClient))->get(99);
    }

    public function test_photo_content_returns_raw_response(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/photos/uuid-1/content' => Http::response("\xFF\xD8\xFF\xE0jpeg-data", 200, [
                'Content-Type' => 'image/jpeg',
            ]),
        ]);

        $response = (new SuppliersEndpoint(new UniMiceClient))->photoContent('uuid-1');

        $this->assertTrue($response->successful());
        $this->assertSame('image/jpeg', $response->header('Content-Type'));
        $this->assertSame("\xFF\xD8\xFF\xE0jpeg-data", $response->body());
    }

    public function test_add_to_favorites_posts_ids(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/suppliers/favorites' => Http::response(['status' => 'success', 'data' => null], 201),
        ]);

        (new SuppliersEndpoint(new UniMiceClient))->addToFavorites([26, 27]);

        Http::assertSent(static fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/suppliers/favorites')
            && $request['supplierIds'] === [26, 27]);
    }

    public function test_remove_from_favorites_deletes_ids(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/suppliers/favorites' => Http::response(['status' => 'success', 'data' => null]),
        ]);

        (new SuppliersEndpoint(new UniMiceClient))->removeFromFavorites([26]);

        Http::assertSent(static fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/suppliers/favorites')
            && $request['supplierIds'] === [26]);
    }
}
