<?php

declare(strict_types=1);

namespace Tests\Feature\MoonShine;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Тонкие маршруты админки (контроллеры-прокси к API платформы)
 * недоступны гостю: middleware-группа «moonshine» авторизацию
 * не включает, поэтому на каждый маршрут дополнительно вешаем
 * Authenticate MoonShine. Здесь это закрепляем.
 */
final class AdminRoutesAuthTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return list<array{string, string}>
     */
    public static function guestRoutes(): array
    {
        return [
            ['POST', '/admin/event-create'],
            ['GET', '/admin/event-create/cities'],
            ['POST', '/admin/event-wizard/supplier'],
            ['POST', '/admin/event-wizard/request'],
            ['POST', '/admin/event-wizard/hall'],
            ['POST', '/admin/event-wizard/meal'],
            ['POST', '/admin/event-wizard/extra'],
            ['POST', '/admin/event-wizard/amenity-delete'],
            ['GET', '/admin/cities/search'],
            ['GET', '/admin/events/export'],
            ['POST', '/admin/profile-update'],
            ['POST', '/admin/profile-password'],
            ['GET', '/admin/photos/abc123def0'],
            ['POST', '/admin/venues/favorite'],
        ];
    }

    #[DataProvider('guestRoutes')]
    public function test_guest_is_redirected_to_login(string $method, string $uri): void
    {
        Http::fake();

        $this->call($method, $uri)->assertRedirect();

        Http::assertNothingSent();
    }
}
