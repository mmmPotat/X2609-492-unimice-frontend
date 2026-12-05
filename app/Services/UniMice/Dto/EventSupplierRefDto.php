<?php

declare(strict_types=1);

namespace App\Services\UniMice\Dto;

use Spatie\LaravelData\Data;

/**
 * Краткая ссылка на поставщика (площадку) внутри заявки:
 * GET /events/{id} отдаёт объект supplier с минимальным набором полей.
 */
final class EventSupplierRefDto extends Data
{
    public function __construct(
        public readonly int $id,
        public readonly ?string $name = null,
        public readonly ?string $nameEn = null,
    ) {}
}
