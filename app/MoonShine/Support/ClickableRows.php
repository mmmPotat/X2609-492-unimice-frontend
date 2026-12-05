<?php

declare(strict_types=1);

namespace App\MoonShine\Support;

use MoonShine\UI\Components\Table\TableBuilder;

/**
 * Кликабельные строки таблицы: клик в любой ячейке tr переходит по
 * ссылке колонки detailUrl (см. App\MoonShine\Fields\RowLink).
 *
 * Применение в любом экране:
 *
 *     $components[] = ClickableRows::apply(
 *         TableBuilder::make()
 *             ->items($rows) // у каждого элемента есть 'detailUrl'
 *             ->fields([RowLink::make('Название', 'title'), ...]),
 *     );
 *
 * Стили — в public/css/unimice-admin.css (класс self::TABLE_CLASS).
 */
final class ClickableRows
{
    public const TABLE_CLASS = 'unimice-clickable-rows';

    private function __construct() {}

    /** Добавляет таблице CSS-класс кликабельных строк. */
    public static function apply(TableBuilder $table): TableBuilder
    {
        return $table->customAttributes(['class' => self::TABLE_CLASS]);
    }
}
