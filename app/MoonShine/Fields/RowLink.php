<?php

declare(strict_types=1);

namespace App\MoonShine\Fields;

use Illuminate\Contracts\Support\Renderable;
use MoonShine\UI\Components\Link;
use MoonShine\UI\Fields\Text;

/**
 * Текстовая ячейка-ссылка, растянутая на всю строку таблицы: кликабельна
 * не только надпись, но и вся tr (за счёт CSS-класса таблицы, см.
 * App\MoonShine\Support\ClickableRows).
 *
 * URL строки берётся из колонки данных detailUrl — её нужно добавить
 * в каждый элемент таблицы (например: ['title' => ..., 'detailUrl' =>
 * url('/admin/page/...')?id=1]). Это позволяет применять поле в любой
 * таблице без колбэков и сырой вёрстки.
 */
final class RowLink extends Text
{
    /** Колонка элементов таблицы, откуда берётся URL перехода. */
    public const URL_COLUMN = 'detailUrl';

    protected function resolvePreview(): Renderable|string
    {
        $row = $this->getData()?->toArray() ?? [];

        $url = \is_string($row[self::URL_COLUMN] ?? null) && $row[self::URL_COLUMN] !== ''
            ? $row[self::URL_COLUMN]
            : '#';

        return Link::make($url, (string) ($this->toFormattedValue() ?? ''))
            ->class('unimice-row-link')
            ->render();
    }
}
