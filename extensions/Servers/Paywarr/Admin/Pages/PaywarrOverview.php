<?php

namespace Paymenter\Extensions\Servers\Wizarr\Admin\Pages;

use App\Admin\Resources\ProductResource;
use App\Admin\Resources\ServerResource;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class PaywarrOverview extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'ri-dashboard-line';

    protected static ?int $navigationSort = 90;

    protected static ?string $navigationLabel = 'Paywarr overview';

    protected static ?string $title = 'Paywarr overview';

    protected static ?string $slug = 'paywarr-overview';

    private const GROUPS = [
        'Customers and subscriptions' => [
            'Manage customer access, send invitations and review media accounts.',
            [PaywarrCustomers::class, PaywarrInvitations::class, PaywarrUsers::class, PaywarrFree::class,
                PaywarrPaid::class, PaywarrSharing::class, PaywarrWaitlist::class, PaywarrAtRisk::class, PaywarrPrices::class],
        ],
        'Servers, products and requests' => [
            'Connect media servers, choose product libraries and set up requests.',
            [ServerResource::class, ProductResource::class, PaywarrLibraries::class, PaywarrSettings::class,
                PaywarrChecks::class, PaywarrPlex::class, PaywarrWishes::class],
        ],
        'Email and help' => [
            'Manage automatic emails, find a sent email and edit the customer help page.',
            [PaywarrMails::class, PaywarrMailRecipients::class, PaywarrMessages::class, PaywarrMailSent::class,
                PaywarrMailDesign::class, PaywarrHelp::class],
        ],
        'Offers and events' => [
            'Manage promotions, referrals, movie nights and customer feedback.',
            [PaywarrCampaigns::class, PaywarrCodes::class, PaywarrReferrals::class, PaywarrParties::class,
                PaywarrChallenges::class, PaywarrSatisfaction::class],
        ],
        'Status and maintenance' => [
            'Check availability, capacity and download queues, or open updates, backups and reports.',
            [PaywarrStatus::class, PaywarrNotices::class, PaywarrCapacity::class, PaywarrMediaOperations::class, PaywarrUpdates::class,
                PaywarrBackup::class, PaywarrReports::class],
        ],
    ];

    public static function canAccess(): bool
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

    private static function canOpen(string $page): bool
    {
        return is_subclass_of($page, Page::class) ? $page::canAccess() : $page::canViewAny();
    }

    public function content(Schema $schema): Schema
    {
        $sections = [];
        foreach (self::GROUPS as $title => [$description, $pages]) {
            $links = [];
            foreach ($pages as $page) {
                if (!self::canOpen($page)) {
                    continue;
                }
                $links[] = Action::make(class_basename($page))
                    ->label($page::getNavigationLabel())
                    ->url($page::getUrl())
                    ->outlined();
            }
            if ($links) {
                $sections[] = Section::make($title)->description($description)
                    ->compact()->collapsed()->schema([Actions::make($links)]);
            }
        }

        return $schema->components($sections);
    }
}
