<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Controllers\Admin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use MoonShine\Laravel\Models\MoonshineUser;
use Tests\TestCase;

final class ProfilePasswordControllerTest extends TestCase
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

    public function test_change_password_posts_wrapped_password_and_redirects(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/users/me' => Http::response([
                'status' => 'success',
                'data' => ['user' => ['id' => 690, 'firstName' => 'Иван', 'lastName' => 'Петров']],
            ]),
            '*/users/690/change-password' => Http::response([
                'status' => 'success',
                'data' => 'Password updated successfully',
            ]),
        ]);

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->post(route('admin.profile-password'), [
                'oldPassword' => 'fiit123',
                'newPassword' => 'new-secret-1',
                'newPassword_confirmation' => 'new-secret-1',
            ]);

        $response->assertRedirect('/admin/page/profile');
        $response->assertSessionHas('successMessage');

        Http::assertSent(static fn ($request) => $request->method() === 'POST'
            && str_ends_with((string) $request->url(), '/users/690/change-password')
            && ($request['oldPassword'] ?? null) === 'fiit123'
            && ($request['newPassword'] ?? null) === ['value' => 'new-secret-1']);
    }

    public function test_mismatched_confirmation_is_rejected(): void
    {
        Http::fake();

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->post(route('admin.profile-password'), [
                'oldPassword' => 'fiit123',
                'newPassword' => 'new-secret-1',
                'newPassword_confirmation' => 'other',
            ]);

        $response->assertSessionHasErrors('newPassword');
        Http::assertNothingSent();
    }

    public function test_short_password_is_rejected(): void
    {
        Http::fake();

        $response = $this
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->post(route('admin.profile-password'), [
                'oldPassword' => 'fiit123',
                'newPassword' => 'short',
                'newPassword_confirmation' => 'short',
            ]);

        $response->assertSessionHasErrors('newPassword');
        Http::assertNothingSent();
    }

    public function test_api_failure_shows_alert_and_keeps_input(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/users/me' => Http::response([
                'status' => 'success',
                'data' => ['user' => ['id' => 690, 'firstName' => 'Иван', 'lastName' => 'Петров']],
            ]),
            '*/users/690/change-password' => Http::response([
                'status' => 'error',
                'message' => 'Old password is incorrect',
            ], 400),
        ]);

        $response = $this
            ->from('/admin/page/profile')
            ->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->post(route('admin.profile-password'), [
                'oldPassword' => 'wrong',
                'newPassword' => 'new-secret-1',
                'newPassword_confirmation' => 'new-secret-1',
            ]);

        $response->assertRedirect('/admin/page/profile');
        $response->assertSessionHas('apiError');
    }
}
