<?php

declare(strict_types=1);

namespace App\Services\UniMice\Dto;

use Spatie\LaravelData\Data;

/**
 * Фото площадки/услуги. Контент по uuid отдаётся через прокси
 * админки (см. PhotoProxyController): <img> не умеет слать
 * Authorization, а API фото без токена отдаёт 401.
 */
final class PhotoDto extends Data
{
    public function __construct(
        public readonly ?int $id,
        public readonly ?string $uuid,
        public readonly bool $isMain,
    ) {}
}
