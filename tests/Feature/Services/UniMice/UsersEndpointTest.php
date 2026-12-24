<?php

declare(strict_types=1);

namespace Tests\Feature\Services\UniMice;

use App\Services\UniMice\Dto\MeDto;
use App\Services\UniMice\Dto\UserDto;
use App\Services\UniMice\Endpoints\UsersEndpoint;
use App\Services\UniMice\UniMiceApiException;
use App\Services\UniMice\UniMiceClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class UsersEndpointTest extends TestCase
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

    public function test_me_reads_user_with_nested_legal_entity(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/users/me' => Http::response([
                'status' => 'success',
                'data' => [
                    'user' => [
                        'id' => 690,
                        'clientId' => 5,
                        'legalEntity' => ['id' => 5, 'name' => 'ООО «Ракета»'],
                    ],
                ],
            ]),
        ]);

        $me = (new UsersEndpoint(new UniMiceClient))->me();

        $this->assertInstanceOf(MeDto::class, $me);
        $this->assertSame(690, $me->id);
        $this->assertSame(5, $me->clientId);
        $this->assertSame(5, $me->legalEntityId);
    }

    public function test_me_tolerates_missing_legal_entity(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/users/me' => Http::response([
                'status' => 'success',
                'data' => ['user' => ['id' => 1]],
            ]),
        ]);

        $me = (new UsersEndpoint(new UniMiceClient))->me();

        $this->assertSame(1, $me->id);
        $this->assertNull($me->clientId);
        $this->assertNull($me->legalEntityId);
    }

    public function test_get_maps_employee_with_chief_and_legal_entity(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/users/42' => Http::response([
                'status' => 'success',
                'data' => [
                    'user' => [
                        'id' => 42,
                        'email' => 'ivan@example.com',
                        'fullName' => 'Иванов Иван',
                        'post' => 'Менеджер',
                        'phone' => '89990001122',
                        'createdAt' => '2026-10-03',
                        'role' => ['id' => 2, 'name' => 'Менеджер'],
                        'client' => ['id' => 5, 'name' => 'ООО «Ракета»'],
                        'chief' => ['id' => 2, 'fullName' => 'Петров Пётр'],
                        'legalEntity' => [
                            'id' => 5,
                            'name' => 'ООО «Ракета»',
                            'inn' => '6661060352',
                            'kpp' => '667101001',
                        ],
                    ],
                ],
            ]),
        ]);

        $user = (new UsersEndpoint(new UniMiceClient))->get(42);

        $this->assertInstanceOf(UserDto::class, $user);
        $this->assertSame(42, $user->id);
        $this->assertSame('Иванов Иван', $user->fullName);
        $this->assertSame('Петров Пётр', $user->chiefName);
        $this->assertSame('6661060352', $user->legalEntity?->inn);
        $this->assertSame('ООО «Ракета»', $user->client?->name);
    }

    public function test_get_tolerates_missing_chief_and_legal_entity(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/users/7' => Http::response([
                'status' => 'success',
                'data' => ['user' => ['id' => 7, 'email' => 'a@b.c', 'fullName' => 'А']],
            ]),
        ]);

        $user = (new UsersEndpoint(new UniMiceClient))->get(7);

        $this->assertSame(7, $user->id);
        $this->assertNull($user->chiefName);
        $this->assertNull($user->legalEntity);
    }

    public function test_get_404_throws_typed_exception(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['token' => 'jwt-abc']),
            '*/users/99' => Http::response([
                'status' => 'error',
                'message' => 'Not found',
            ], 404),
        ]);

        $this->expectException(UniMiceApiException::class);

        (new UsersEndpoint(new UniMiceClient))->get(99);
    }
}
