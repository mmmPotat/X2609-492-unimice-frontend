<?php

declare(strict_types=1);

namespace Tests\Feature\MoonShine;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use MoonShine\Laravel\Models\MoonshineUser;
use Tests\TestCase;

/**
 * Переключение избранного площадки: POST-форма → контроллер →
 * POST/DELETE /suppliers/favorites платформы → редирект назад.
 */
final class VenueFavoriteTest extends TestCase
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

    public function test_add_favorite_posts_to_api_and_redirects_back(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/suppliers/favorites' => Http::response(['status' => 'success', 'data' => null], 201),
        ]);

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->from('/admin/page/venues?name=хлеб')
            ->post('/admin/venues/favorite', ['supplierId' => 26, 'action' => 'add']);

        $response->assertRedirect('/admin/page/venues?name=хлеб');

        Http::assertSent(static fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/suppliers/favorites')
            && $request['supplierIds'] === [26]);
    }

    public function test_remove_favorite_deletes_from_api(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/suppliers/favorites' => Http::response(['status' => 'success', 'data' => null]),
        ]);

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->post('/admin/venues/favorite', ['supplierId' => 26, 'action' => 'remove']);

        $response->assertRedirect();

        Http::assertSent(static fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/suppliers/favorites')
            && $request['supplierIds'] === [26]);
    }

    public function test_invalid_action_is_rejected(): void
    {
        Http::fake();

        $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->post('/admin/venues/favorite', ['supplierId' => 26, 'action' => 'hack'])
            ->assertSessionHasErrors('action');

        Http::assertNothingSent();
    }

    public function test_api_failure_redirects_back_without_exception(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/suppliers/favorites' => Http::response(['status' => 'error', 'message' => 'boom'], 500),
        ]);

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->from('/admin/page/venues')
            ->post('/admin/venues/favorite', ['supplierId' => 26, 'action' => 'add']);

        $response->assertRedirect('/admin/page/venues');
        $response->assertSessionHas('toast');
    }

    public function test_guest_cannot_toggle_favorite(): void
    {
        Http::fake();

        $this
            ->post('/admin/venues/favorite', ['supplierId' => 26, 'action' => 'add'])
            ->assertRedirect();

        Http::assertNothingSent();
    }
}
