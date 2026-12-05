<?php

namespace Paymenter\Extensions\Servers\Wizarr\Admin;

use App\Admin\Resources\ProductResource;
use App\Admin\Resources\ServerResource;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Wizarr\Admin\Pages as P;
use Throwable;

/**
 * Paywarr's admin menu, in one place: the groups in the sidebar ("Paywarr:
 * <group>") and the links on the admin dashboard are the same groups, with
 * the same pages in the same order. A page joins its group with the
 * InPaywarrMenu trait; a test checks every Paywarr page is listed here.
 */
final class PaywarrMenu
{
    /**
     * Group => [what it is for, its pages (Paymenter's own resources only on
     * the dashboard)]. Pages of Paywarr Stats and Paywarr Seasons are named
     * by class, as they may not be installed; they ask groupOf() and sortOf().
     */
    public const GROUPS = [
        'Customers' => [
            'Manage customer access, send invitations and review media accounts.',
            [P\PaywarrCustomers::class, P\PaywarrInvitations::class, P\PaywarrUsers::class, P\PaywarrFree::class,
                P\PaywarrPaid::class, P\PaywarrSharing::class, P\PaywarrWaitlist::class, P\PaywarrAtRisk::class, P\PaywarrPrices::class],
        ],
        'Viewing' => [
            'What customers watch: per customer, per server, rankings and trends (Paywarr Stats).',
            [self::STATS . 'StatsCustomers', self::STATS . 'StatsServers', self::STATS . 'StatsTrends'],
        ],
        'Mail and offers' => [
            'Automatic emails, messages and the help page; promotions, referrals, movie nights, the Christmas calendar and feedback.',
            [P\PaywarrMails::class, P\PaywarrMailRecipients::class, P\PaywarrMessages::class, P\PaywarrMailSent::class,
                P\PaywarrMailDesign::class, P\PaywarrHelp::class, P\PaywarrCampaigns::class, P\PaywarrCodes::class,
                P\PaywarrReferrals::class, P\PaywarrParties::class, P\PaywarrChallenges::class, P\PaywarrSatisfaction::class,
                'Paymenter\\Extensions\\Others\\PaywarrSeasons\\Admin\\Pages\\SeasonsCalendar'],
        ],
        'Setup and status' => [
            'Connect media servers, choose product libraries and requests; check connections, capacity and downloads; updates, backups and reports.',
            [ServerResource::class, ProductResource::class, P\PaywarrSettings::class, P\PaywarrLibraries::class,
                P\PaywarrChecks::class, P\PaywarrPlex::class, P\PaywarrWishes::class, P\PaywarrStatus::class,
                P\PaywarrNotices::class, P\PaywarrCapacity::class, P\PaywarrMediaOperations::class,
                P\PaywarrUpdates::class, P\PaywarrBackup::class, P\PaywarrReports::class],
        ],
    ];

    /** Where Paywarr Stats' admin pages are. */
    private const STATS = 'Paymenter\\Extensions\\Others\\PaywarrStats\\Admin\\Pages\\';

    public const PREFIX = 'Paywarr: ';

    /** The sidebar group of a page, e.g. "Paywarr: Customers". */
    public static function groupOf(string $page): ?string
    {
        foreach (self::GROUPS as $group => [, $pages]) {
            if (in_array($page, $pages, true)) {
                return self::PREFIX . $group;
            }
        }

        return null;
    }

    /** Its place: the groups in this order, then the pages in their order. */
    public static function sortOf(string $page): ?int
    {
        $index = 0;
        foreach (self::GROUPS as [, $pages]) {
            $position = array_search($page, $pages, true);
            if ($position !== false) {
                return 1000 + $index * 100 + (int) $position;
            }
            $index++;
        }

        return null;
    }

    private static function canOpen(string $page): bool
    {
        return self::urlOf($page) !== null;
    }

    /**
     * The page's address when the signed-in admin may open it; null when not,
     * or when its extension (Paywarr Stats, Seasons) isn't installed or is off.
     */
    private static function urlOf(string $page): ?string
    {
        if (!class_exists($page)) {
            return null;
        }
        try {
            if (!(is_subclass_of($page, Page::class) ? $page::canAccess() : $page::canViewAny())) {
                return null;
            }

            return $page::getUrl(); // throws when the page has no route: its extension is off
        } catch (Throwable) {
            return null;
        }
    }

    /** Whether any page here may be opened by the signed-in admin. */
    public static function anyOpen(): bool
    {
        foreach (self::GROUPS as [, $pages]) {
            foreach ($pages as $page) {
                if (self::canOpen($page)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The groups as sections of links, for the admin dashboard. Always open. */
    public static function dashboardLinks(): HtmlString|string
    {
        $groups = [];
        foreach (self::GROUPS as $title => [$description, $pages]) {
            $links = [];
            foreach ($pages as $page) {
                if (($url = self::urlOf($page)) !== null) {
                    $links[] = ['label' => $page::getNavigationLabel(), 'url' => $url];
                }
            }
            if ($links) {
                $groups[] = ['title' => $title, 'description' => $description, 'links' => $links];
            }
        }
        if ($groups === []) {
            return '';
        }

        return new HtmlString(Blade::render(<<<'BLADE'
            <div style="display:grid;gap:1.5rem;margin-top:1.5rem">
                @foreach ($groups as $group)
                    <x-filament::section :heading="'Paywarr: ' . $group['title']" :description="$group['description']" compact>
                        <div style="display:flex;flex-wrap:wrap;gap:.5rem">
                            @foreach ($group['links'] as $link)
                                <x-filament::button tag="a" :href="$link['url']" outlined size="sm">{{ $link['label'] }}</x-filament::button>
                            @endforeach
                        </div>
                    </x-filament::section>
                @endforeach
            </div>
            BLADE, ['groups' => $groups]));
    }
}
