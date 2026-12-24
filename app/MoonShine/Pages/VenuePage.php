<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\MoonShine\Support\FavoriteForm;
use App\Services\UniMice\Dto\PhotoDto;
use App\Services\UniMice\Dto\SupplierDto;
use App\Services\UniMice\Endpoints\SuppliersEndpoint;
use App\Services\UniMice\UniMiceApiException;
use MoonShine\Contracts\UI\ComponentContract;
use MoonShine\Laravel\Pages\Page;
use MoonShine\UI\Components\ActionButton;
use MoonShine\UI\Components\Alert;
use MoonShine\UI\Components\Card;
use MoonShine\UI\Components\Carousel;
use MoonShine\UI\Components\Heading;
use MoonShine\UI\Components\Layout\Column;
use MoonShine\UI\Components\Layout\Grid;
use MoonShine\UI\Components\Table\TableBuilder;
use MoonShine\UI\Fields\Text;

/**
 * Карточка площадки. Открывается из каталога по ?id=N (slug маршрута
 * страницы MoonShine параметров не поддерживает), в меню не listed.
 *
 * Данные: GET /suppliers/{id} (карточка + фото) и
 * GET /suppliers/{id}/amenities (залы категории 9, оборудование
 * и услуги категорий 8/11). Статус площадки заказчик просил
 * не выводить. Фото — через прокси админки (тег <img> не шлёт
 * Authorization, см. PhotoProxyController).
 */
final class VenuePage extends Page
{
    public const URI = 'venue';

    private const LIST_URL = '/admin/page/venues';

    /** Категории amenities: залы / оборудование и услуги площадки. */
    private const HALL_CATEGORY_ID = 9;

    private const SERVICE_CATEGORY_IDS = [8, 11];

    private ?SupplierDto $venue = null;

    public function getUriKey(): string
    {
        return self::URI;
    }

    public function getTitle(): string
    {
        return $this->venue()?->name ?? 'Площадка';
    }

    /**
     * @return list<ComponentContract>
     */
    protected function components(): iterable
    {
        $id = filter_var(request()->query('id'), FILTER_VALIDATE_INT);

        if ($id === false || $id <= 0) {
            return [
                Alert::make(type: 'warning')->content('Откройте площадку из каталога площадок'),
            ];
        }

        try {
            $venue = $this->venue = app(SuppliersEndpoint::class)->get($id);
        } catch (UniMiceApiException $exception) {
            if ($exception->httpStatus === 404) {
                abort(404);
            }

            return [
                Alert::make(type: 'error')->content($exception->getMessage()),
            ];
        }

        $amenities = $this->loadAmenities($id);

        $left = [];

        if ($venue->photos !== null && $venue->photos->count() > 0) {
            $left[] = Carousel::make($this->photoUrls($venue), alt: $venue->name);
        }

        if (trim((string) $venue->description) !== '') {
            $left[] = Card::make('О площадке', values: [
                'Описание' => trim((string) $venue->description),
            ]);
        }

        if ($left === []) {
            $left[] = Alert::make(type: 'info')->content('Описание и фото не заполнены.');
        }

        return [
            ActionButton::make('← К каталогу площадок', $this->listUrl())->secondary(),

            Heading::make($this->heading($venue)),

            Grid::make([
                Column::make($left)->columnSpan(8),
                Column::make([
                    Card::make('Параметры', values: [
                        'Город' => $venue->city?->name ?? '—',
                        'Адрес' => trim((string) $venue->address) ?: '—',
                        'Тип' => $venue->type?->name ?? '—',
                        'Звёзды' => $venue->stars !== null ? str_repeat('★', $venue->stars) : 'без звёзд',
                    ]),
                    FavoriteForm::make($venue),
                ])->columnSpan(4),
            ]),

            ...$this->hallsSection($amenities),
            ...$this->servicesSection($amenities),
        ];
    }

    /**
     * Ленивая загрузка для заголовка страницы (запросит API один раз).
     */
    private function venue(): ?SupplierDto
    {
        if ($this->venue !== null) {
            return $this->venue;
        }

        $id = filter_var(request()->query('id'), FILTER_VALIDATE_INT);

        if ($id === false || $id <= 0) {
            return null;
        }

        try {
            return $this->venue = app(SuppliersEndpoint::class)->get($id);
        } catch (UniMiceApiException) {
            return null;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadAmenities(int $supplierId): array
    {
        try {
            return app(SuppliersEndpoint::class)->amenities($supplierId);
        } catch (UniMiceApiException $exception) {
            return ['__error' => $exception->getMessage()];
        }
    }

    /**
     * Ссылки на фото через прокси админки, главное — первым.
     *
     * @return list<string>
     */
    private function photoUrls(SupplierDto $venue): array
    {
        $photos = $venue->photos?->all() ?? [];

        usort($photos, static fn (PhotoDto $a, PhotoDto $b): int => (int) $b->isMain - (int) $a->isMain);

        $urls = [];

        foreach ($photos as $photo) {
            if ($photo->uuid !== null && $photo->uuid !== '') {
                $urls[] = route('admin.photos', ['uuid' => $photo->uuid]);
            }
        }

        return $urls;
    }

    /**
     * @param  list<array<string, mixed>>  $amenities
     * @return list<ComponentContract>
     */
    private function hallsSection(array $amenities): array
    {
        $rows = [];

        foreach ($this->byCategory($amenities, [self::HALL_CATEGORY_ID]) as $hall) {
            $extra = is_array($hall['additionalData'] ?? null) ? $hall['additionalData'] : [];

            $rows[] = [
                'name' => (string) ($hall['name'] ?? '—'),
                'size' => isset($extra['size']) && $extra['size'] !== '' ? (string) $extra['size'] : '—',
                'capacity' => isset($extra['capacity']) && $extra['capacity'] !== '' ? (string) $extra['capacity'] : '—',
            ];
        }

        $components = [Heading::make('Залы')];

        if (isset($amenities['__error'])) {
            $components[] = Alert::make(type: 'error')->content('Не удалось загрузить залы и услуги: '.$amenities['__error']);

            return $components;
        }

        if ($rows === []) {
            $components[] = Alert::make(type: 'info')->content('Залы не указаны.');

            return $components;
        }

        $components[] = TableBuilder::make()
            ->items($rows)
            ->fields([
                Text::make('Название', 'name'),
                Text::make('Площадь, м²', 'size'),
                Text::make('Вместимость, чел.', 'capacity'),
            ]);

        return $components;
    }

    /**
     * @param  list<array<string, mixed>>  $amenities
     * @return list<ComponentContract>
     */
    private function servicesSection(array $amenities): array
    {
        $rows = [];

        foreach ($this->byCategory($amenities, self::SERVICE_CATEGORY_IDS) as $service) {
            $category = is_array($service['category'] ?? null) ? $service['category'] : [];

            $rows[] = [
                'name' => (string) ($service['name'] ?? '—'),
                'category' => (string) ($category['name'] ?? '—'),
            ];
        }

        if ($rows === []) {
            return [];
        }

        return [
            Heading::make('Оборудование и услуги'),
            TableBuilder::make()
                ->items($rows)
                ->fields([
                    Text::make('Название', 'name'),
                    Text::make('Категория', 'category'),
                ]),
        ];
    }

    /**
     * Элементы amenities заданных категорий (category.id вложен).
     *
     * @param  list<array<string, mixed>>  $amenities
     * @param  list<int>  $categoryIds
     * @return list<array<string, mixed>>
     */
    private function byCategory(array $amenities, array $categoryIds): array
    {
        $rows = [];

        foreach ($amenities as $amenity) {
            if (! is_array($amenity)) {
                continue;
            }

            $categoryId = is_array($amenity['category'] ?? null) ? ($amenity['category']['id'] ?? null) : null;

            if (in_array($categoryId, $categoryIds, true)) {
                $rows[] = $amenity;
            }
        }

        return $rows;
    }

    /** Заголовок: название, тип и звёзды одной строкой. */
    private function heading(SupplierDto $venue): string
    {
        $parts = array_filter([
            $venue->name,
            $venue->type?->name,
            $venue->stars !== null ? str_repeat('★', $venue->stars) : null,
        ]);

        return implode(' · ', $parts);
    }

    private function listUrl(): string
    {
        $referer = request()->headers->get('referer');

        // вернуться туда же, откуда открыли карточку (с сохранением фильтров)
        if (is_string($referer) && str_contains($referer, self::LIST_URL)) {
            return $referer;
        }

        return url(self::LIST_URL);
    }
}
