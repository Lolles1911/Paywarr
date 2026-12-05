<?php

namespace Paymenter\Extensions\Servers\Wizarr\Admin;

use Filament\Pages\Enums\SubNavigationPosition;

/**
 * A Paywarr admin page in its group and place of PaywarrMenu; pages of one
 * hub share a sidebar item and show each other as tabs at the top.
 */
trait InPaywarrMenu
{
    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return PaywarrMenu::groupOf(static::class) ?? parent::getNavigationGroup();
    }

    public static function getNavigationSort(): ?int
    {
        return PaywarrMenu::sortOf(static::class) ?? parent::getNavigationSort();
    }

    public static function getNavigationItems(): array
    {
        return PaywarrMenu::navigationItems(static::class, fn (): array => parent::getNavigationItems());
    }

    public function getSubNavigation(): array
    {
        return PaywarrMenu::subNavigation(static::class) ?: parent::getSubNavigation();
    }

    public static function getSubNavigationPosition(): SubNavigationPosition
    {
        return SubNavigationPosition::Top;
    }
}
