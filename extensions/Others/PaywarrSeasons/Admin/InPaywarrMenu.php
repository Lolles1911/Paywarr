<?php

namespace Paymenter\Extensions\Others\PaywarrSeasons\Admin;

use Filament\Pages\Enums\SubNavigationPosition;
use Illuminate\Support\Facades\Auth;

/**
 * Paywarr Seasons' admin pages in Paywarr's menu (PaywarrMenu, Paywarr
 * 2.23+): their group and place, one sidebar item with its neighbours, and
 * them as tabs. Without Paywarr's menu, the page's own defaults. Who may see
 * them (admin.services.view) and change them (admin.services.update).
 */
trait InPaywarrMenu
{
    private static function paywarrMenu(): string
    {
        return 'Paymenter\\Extensions\\Servers\\Wizarr\\Admin\\PaywarrMenu';
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        $menu = self::paywarrMenu();

        return (class_exists($menu) ? $menu::groupOf(static::class) : null) ?? parent::getNavigationGroup();
    }

    public static function getNavigationSort(): ?int
    {
        $menu = self::paywarrMenu();

        return (class_exists($menu) ? $menu::sortOf(static::class) : null) ?? parent::getNavigationSort();
    }

    public static function getNavigationItems(): array
    {
        $menu = self::paywarrMenu();

        return method_exists($menu, 'navigationItems')
            ? $menu::navigationItems(static::class, fn (): array => parent::getNavigationItems())
            : parent::getNavigationItems();
    }

    public function getSubNavigation(): array
    {
        $menu = self::paywarrMenu();

        return (method_exists($menu, 'subNavigation') ? $menu::subNavigation(static::class) : []) ?: parent::getSubNavigation();
    }

    public static function getSubNavigationPosition(): SubNavigationPosition
    {
        return SubNavigationPosition::Top;
    }

    public static function canAccess(): bool
    {
        return (bool) Auth::user()?->hasPermission('admin.services.view');
    }

    private static function canEdit(): bool
    {
        return (bool) Auth::user()?->hasPermission('admin.services.update');
    }
}
