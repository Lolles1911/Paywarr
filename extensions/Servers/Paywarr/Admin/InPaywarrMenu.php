<?php

namespace Paymenter\Extensions\Servers\Wizarr\Admin;

/** A Paywarr admin page in its group and place of PaywarrMenu. */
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
}
