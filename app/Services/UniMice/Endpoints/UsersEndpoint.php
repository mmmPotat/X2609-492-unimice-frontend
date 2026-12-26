<?php

declare(strict_types=1);

namespace App\Services\UniMice\Endpoints;

use App\Services\UniMice\ApiResponse;
use App\Services\UniMice\Dto\ClientDto;
use App\Services\UniMice\Dto\GroupDto;
use App\Services\UniMice\Dto\LegalEntityRefDto;
use App\Services\UniMice\Dto\MeDto;
use App\Services\UniMice\Dto\RoleDto;
use App\Services\UniMice\Dto\UserDto;
use App\Services\UniMice\Dto\UsersResultDto;
use App\Services\UniMice\UniMiceApiException;
use App\Services\UniMice\UniMiceClient;
use Spatie\LaravelData\DataCollection;

/**
 * Доступ к пользователям платформы.
 */
final class UsersEndpoint
{
    public function __construct(
        private readonly UniMiceClient $client,
    ) {}

    /**
     * Текущий пользователь (по токену сервисной учётки).
     *
     * @throws UniMiceApiException
     */
    public function me(): MeDto
    {
        $response = ApiResponse::fromHttp(
            $this->client->request('GET', '/users/me'),
        );

        if (($exception = $response->toException()) !== null) {
            throw $exception;
        }

        $user = is_array($response->data) ? ($response->data['user'] ?? null) : null;

        if (! is_array($user)) {
            throw new UniMiceApiException('Пустой ответ API при загрузке профиля', 0);
        }

        return $this->meFromArray($user);
    }

    /**
     * Один сотрудник (GET /users/{id}). Ответ — data.user или сам data,
     * полный набор полей (chief, legalEntity, post, phone).
     *
     * @throws UniMiceApiException
     */
    public function get(int $id): UserDto
    {
        $response = ApiResponse::fromHttp(
            $this->client->request('GET', "/users/{$id}"),
        );

        if (($exception = $response->toException()) !== null) {
            throw $exception;
        }

        $user = is_array($response->data) ? ($response->data['user'] ?? $response->data) : null;

        if (! is_array($user) || ! isset($user['id'])) {
            throw new UniMiceApiException('Пустой ответ API при загрузке сотрудника', 0);
        }

        return $this->userFromArray($user);
    }

    /**
     * Прикреплённые клиенты пользователя
     * (GET /users/{targetUserId}/clients, data.items).
     *
     * @return DataCollection<int, ClientDto>
     *
     * @throws UniMiceApiException
     */
    public function clients(int $userId): DataCollection
    {
        $response = ApiResponse::fromHttp(
            $this->client->request('GET', "/users/{$userId}/clients"),
        );

        if (($exception = $response->toException()) !== null) {
            throw $exception;
        }

        $items = is_array($response->data) ? ($response->data['items'] ?? []) : [];

        /** @var DataCollection<int, ClientDto> $clients */
        $clients = ClientDto::collect($items, DataCollection::class);

        return $clients;
    }

    /**
     * Обновление профиля текущего пользователя (PATCH /users).
     * Имена полей совпадают с формой — ошибки 422 маппятся на поля.
     *
     * @param  array{firstName: string, lastName: string, middleName?: ?string, post?: ?string, phone?: ?string}  $data
     *
     * @throws UniMiceApiException
     */
    public function update(array $data): MeDto
    {
        $response = ApiResponse::fromHttp(
            $this->client->request('PATCH', '/users', [], $data),
        );

        if (($exception = $response->toException()) !== null) {
            throw $exception;
        }

        // ответ — data.user (как у /users/me) или сам data
        $user = is_array($response->data)
            ? ($response->data['user'] ?? $response->data)
            : null;

        if (! is_array($user) || ! isset($user['id'])) {
            throw new UniMiceApiException('Пустой ответ API при обновлении профиля', 0);
        }

        return $this->meFromArray($user);
    }

    /**
     * Смена пароля (POST /users/{id}/change-password). newPassword —
     * объект-обёртка Password {value} по спецификации API.
     *
     * @throws UniMiceApiException
     */
    public function changePassword(int $userId, string $oldPassword, string $newPassword): void
    {
        $response = ApiResponse::fromHttp(
            $this->client->request('POST', '/users/'.$userId.'/change-password', [], [
                'oldPassword' => $oldPassword,
                'newPassword' => ['value' => $newPassword],
            ]),
        );

        if (($exception = $response->toException()) !== null) {
            throw $exception;
        }
    }

    /**
     * @param  array<array-key, mixed>  $user
     */
    private function meFromArray(array $user): MeDto
    {
        $legalEntity = is_array($user['legalEntity'] ?? null) ? $user['legalEntity'] : null;
        $client = is_array($user['client'] ?? null) ? $user['client'] : null;
        $chief = is_array($user['chief'] ?? null) ? $user['chief'] : null;

        return new MeDto(
            id: (int) ($user['id'] ?? 0),
            clientId: isset($user['clientId']) ? (int) $user['clientId'] : null,
            legalEntityId: isset($legalEntity['id']) ? (int) $legalEntity['id'] : null,
            email: isset($user['email']) ? (string) $user['email'] : null,
            firstName: isset($user['firstName']) ? (string) $user['firstName'] : null,
            lastName: isset($user['lastName']) ? (string) $user['lastName'] : null,
            middleName: isset($user['middleName']) ? (string) $user['middleName'] : null,
            fullName: isset($user['fullName']) ? (string) $user['fullName'] : null,
            shortName: isset($user['shortName']) ? (string) $user['shortName'] : null,
            post: isset($user['post']) ? (string) $user['post'] : null,
            phone: isset($user['phone']) ? (string) $user['phone'] : null,
            createdAt: isset($user['createdAt']) ? (string) $user['createdAt'] : null,
            role: is_array($user['role'] ?? null) ? RoleDto::from($user['role']) : null,
            group: is_array($user['group'] ?? null) ? GroupDto::from($user['group']) : null,
            clientName: isset($client['name']) ? (string) $client['name'] : null,
            chiefName: isset($chief['fullName']) ? (string) $chief['fullName'] : null,
        );
    }

    /**
     * Список сотрудников (GET /users, data.items + data.total).
     *
     * Документированные фильтры: query (поиск по ФИО/email),
     * clientId, legalEntityId, page, limit.
     *
     * @param  array{query?: string, clientId?: int, legalEntityId?: int, page?: int, limit?: int}  $filters
     *
     * @throws UniMiceApiException
     */
    public function list(array $filters = []): UsersResultDto
    {
        $query = array_filter([
            'query' => $filters['query'] ?? null,
            'clientId' => $filters['clientId'] ?? null,
            'legalEntityId' => $filters['legalEntityId'] ?? null,
            'page' => $filters['page'] ?? null,
            'limit' => $filters['limit'] ?? null,
        ], static fn ($value): bool => $value !== null && $value !== '');

        $response = ApiResponse::fromHttp(
            $this->client->request('GET', '/users', $query),
        );

        if (($exception = $response->toException()) !== null) {
            throw $exception;
        }

        $items = is_array($response->data) ? ($response->data['items'] ?? []) : [];
        $total = is_array($response->data) ? (int) ($response->data['total'] ?? count($items)) : 0;

        return new UsersResultDto(
            items: UserDto::collect($this->withChiefNames($items), DataCollection::class),
            total: $total,
        );
    }

    /**
     * Сборка DTO сотрудника: chief — полный вложенный пользователь,
     * берём только ФИО; legalEntity приходит snake_case — маппим вручную.
     *
     * @param  array<array-key, mixed>  $user
     */
    private function userFromArray(array $user): UserDto
    {
        $chiefName = null;

        if (is_array($user['chief'] ?? null)) {
            $chiefName = isset($user['chief']['fullName']) ? (string) $user['chief']['fullName'] : null;
            unset($user['chief']);
        }

        $legalEntity = null;

        if (is_array($user['legalEntity'] ?? null)) {
            $le = $user['legalEntity'];

            $legalEntity = new LegalEntityRefDto(
                id: isset($le['id']) ? (int) $le['id'] : null,
                name: isset($le['name']) ? (string) $le['name'] : null,
                inn: isset($le['inn']) ? (string) $le['inn'] : null,
                kpp: isset($le['kpp']) ? (string) $le['kpp'] : null,
            );

            unset($user['legalEntity']);
        }

        return UserDto::from([
            ...$user,
            'chiefName' => $chiefName,
            'legalEntity' => $legalEntity,
        ]);
    }

    /**
     * Вложенный chief приходит полным объектом пользователя —
     * для таблицы достаточно ФИО, вытаскиваем его до сборки DTO.
     *
     * @param  array<array-key, mixed>  $items
     * @return array<array-key, mixed>
     */
    private function withChiefNames(array $items): array
    {
        foreach ($items as $i => $item) {
            if (is_array($item) && is_array($item['chief'] ?? null)) {
                $items[$i]['chiefName'] = isset($item['chief']['fullName'])
                    ? (string) $item['chief']['fullName']
                    : null;
                unset($items[$i]['chief']);
            }
        }

        return $items;
    }
}
