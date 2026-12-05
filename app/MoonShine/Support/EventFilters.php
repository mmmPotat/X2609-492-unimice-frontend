<?php

declare(strict_types=1);

namespace App\MoonShine\Support;

use App\Services\UniMice\Dto\EventDto;
use Illuminate\Http\Request;

/**
 * Фильтры списка заявок, как в оригинале на Appsmith: период заявки,
 * статусы, город, инициаторы/наблюдатели клиента, категория, типы
 * мероприятий, менеджеры/наблюдатели агентства, клиент и его юрлица.
 *
 * Состояние живёт в GET-параметрах. Справочные фильтры уходят в API
 * платформы; текстовый поиск накладывается на полученную выборку
 * локально — в API такого параметра нет. Класс общий: его используют
 * и страница списка, и выгрузка XLSX, чтобы экспорт всегда отдавал
 * тот же набор, что на экране.
 */
final class EventFilters
{
    /**
     * @param  list<int>  $statusIds
     */
    private function __construct(
        public readonly array $statusIds,
        public readonly array $typeIds,
        public readonly string $q,
        public readonly ?int $categoryId,
        public readonly ?int $cityId,
        public readonly ?int $clientId,
        public readonly ?int $legalEntityId,
        public readonly ?int $managerId,
        public readonly ?int $initiatorId,
        public readonly ?int $clientObserverId,
        public readonly ?int $agencyObserverId,
        public readonly ?string $dateFrom,
        public readonly ?string $dateTo,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $ids = [];

        foreach ((array) $request->query('status', []) as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT);

            if ($id !== false && $id > 0) {
                $ids[] = $id;
            }
        }

        return new self(
            statusIds: array_values(array_unique($ids)),
            typeIds: self::idList($request->query('type', [])),
            q: trim((string) $request->query('q', '')),
            categoryId: self::positiveInt($request->query('category')),
            cityId: self::positiveInt($request->query('city')),
            clientId: self::positiveInt($request->query('client')),
            legalEntityId: self::positiveInt($request->query('legal_entity')),
            managerId: self::positiveInt($request->query('manager')),
            initiatorId: self::positiveInt($request->query('initiator')),
            clientObserverId: self::positiveInt($request->query('cobserver')),
            agencyObserverId: self::positiveInt($request->query('aobserver')),
            dateFrom: self::date($request->query('date_from')),
            dateTo: self::date($request->query('date_to')),
        );
    }

    /**
     * Параметры для GET /events. Массивы и id в сыром виде:
     * EventsEndpoint::buildQuery сам кодирует id-фильтры строкой
     * вида "[1,2]" (так требует валидация API, см. AGENTS.md).
     *
     * @return array<string, int|list<int>|string>
     */
    public function toApiFilters(): array
    {
        $filters = [];

        if ($this->statusIds !== []) {
            $filters['statusIds'] = $this->statusIds;
        }

        if ($this->typeIds !== []) {
            $filters['typeIds'] = $this->typeIds;
        }

        foreach ([
            'categoryIds' => $this->categoryId,
            'cityIds' => $this->cityId,
            'clientIds' => $this->clientId,
            'clientLegalEntityIds' => $this->legalEntityId,
            'agencyManagerIds' => $this->managerId,
            'clientInitiatorIds' => $this->initiatorId,
            'clientObserverIds' => $this->clientObserverId,
            'agencyObserverIds' => $this->agencyObserverId,
        ] as $param => $id) {
            if ($id !== null) {
                $filters[$param] = $id;
            }
        }

        if ($this->dateFrom !== null) {
            $filters['startDate'] = $this->dateFrom;
        }

        if ($this->dateTo !== null) {
            $filters['finishDate'] = $this->dateTo;
        }

        return $filters;
    }

    /** Локальный текстовый поиск по выборке из API. */
    public function matches(EventDto $event): bool
    {
        if ($this->q === '') {
            return true;
        }

        $haystack = implode(' ', array_filter([
            (string) $event->id,
            $event->title,
            $event->type->name,
            $event->city?->name,
            $event->venue,
            $event->supplierName,
            $event->clientLegalEntity?->name,
        ]));

        return mb_stripos($haystack, $this->q) !== false;
    }

    public function hasActiveFilters(): bool
    {
        return $this->statusIds !== []
            || $this->typeIds !== []
            || $this->categoryId !== null
            || $this->cityId !== null
            || $this->clientId !== null
            || $this->legalEntityId !== null
            || $this->managerId !== null
            || $this->initiatorId !== null
            || $this->clientObserverId !== null
            || $this->agencyObserverId !== null
            || $this->dateFrom !== null
            || $this->dateTo !== null;
    }

    /** Текущие параметры (для ссылок чипов, выгрузки и т.п.). */
    public function queryParams(): array
    {
        $params = [];

        if ($this->statusIds !== []) {
            $params['status'] = $this->statusIds;
        }

        if ($this->typeIds !== []) {
            $params['type'] = $this->typeIds;
        }

        foreach ([
            'q' => $this->q,
            'category' => $this->categoryId,
            'city' => $this->cityId,
            'client' => $this->clientId,
            'legal_entity' => $this->legalEntityId,
            'manager' => $this->managerId,
            'initiator' => $this->initiatorId,
            'cobserver' => $this->clientObserverId,
            'aobserver' => $this->agencyObserverId,
            'date_from' => $this->dateFrom,
            'date_to' => $this->dateTo,
        ] as $key => $value) {
            if ($value !== null && $value !== '') {
                $params[$key] = $value;
            }
        }

        return $params;
    }

    /** Список положительных id из ?type[]=1&status[]=2-подобного параметра. */
    private static function idList(mixed $values): array
    {
        $ids = [];

        foreach ((array) $values as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT);

            if ($id !== false && $id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    private static function positiveInt(mixed $value): ?int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT);

        return $id !== false && $id > 0 ? $id : null;
    }

    /** Строго Y-m-d; мусор отбрасываем — SafeDate на странице сам покажет ошибку. */
    private static function date(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        return $value;
    }
}
