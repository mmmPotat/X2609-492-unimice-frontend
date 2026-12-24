<?php

declare(strict_types=1);

namespace App\Services\UniMice\Dto;

use Spatie\LaravelData\Data;

/**
 * Краткая ссылка на юрлицо из объекта пользователя
 * (GET /users/{id}, ключ legalEntity). В отличие от ответов
 * заявок, поля здесь приходят в snake_case (name_en, vat_rate),
 * поэтому маппинг делает endpoint, а не автоматика spatie.
 */
final class LegalEntityRefDto extends Data
{
    public function __construct(
        public readonly ?int $id,
        public readonly ?string $name,
        public readonly ?string $inn,
        public readonly ?string $kpp,
    ) {}
}
