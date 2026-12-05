<?php

namespace Paymenter\Extensions\Servers\Wizarr\Admin\Pages;

use App\Classes\FilamentInput;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Wizarr\Wizarr;
use Throwable;

/** Shop-wide settings. Media connections are managed under Servers. */
class PaywarrSettings extends Page
{
    use \Paymenter\Extensions\Servers\Wizarr\Admin\InPaywarrMenu;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-settings-3-line';

    protected static ?string $navigationLabel = 'Paywarr settings';

    protected static ?string $title = 'Paywarr settings';

    protected static ?string $slug = 'paywarr-settings';

    /** @var array<string, mixed> */
    public array $data = [];

    private const ICONS = ['Shop' => 'ri-store-2-line', 'Reminders' => 'ri-alarm-line', 'Loyalty' => 'ri-heart-line', 'Discord' => 'ri-discord-line',
        'Connections' => 'ri-plug-line', 'Alerts and clean-up' => 'ri-notification-3-line'];

    private const TAB_HELP = [
        'Shop' => 'Control the storefront, welcome email, refunds and customer requests.',
        'Reminders' => 'Choose when Paywarr sends reminders, surveys and updates about new titles.',
        'Loyalty' => 'Manage subscription pauses, referrals, friend passes and returning-customer offers.',
        'Discord' => 'Connect Discord for sign-in, membership checks and announcements.',
        'Connections' => 'Open an integration to edit it, then use Save at the top of the page. Manage subscription access to Plex, Jellyfin, Emby and Silo under Servers.',
        'Alerts and clean-up' => 'Set up service alerts and decide when Paywarr may disable or delete unassigned accounts.',
    ];

    private const INTEGRATIONS = [
        'sonarr_' => ['Sonarr', 'TV episode requests and the Coming soon calendar'],
        'radarr_' => ['Radarr', 'Movie requests and the Coming soon calendar'],
        'seerr_' => ['Seerr', 'Requests through your main Seerr instance'],
        'seerr2_' => ['Seerr 2', 'Optional Seerr instance for another media server'],
        'seerr3_' => ['Seerr 3', 'Optional Seerr instance for another media server'],
        'play_' => ['Watch data', 'Choose Tracearr or Tautulli for plays, streams, devices and posters'],
        'tracearr_' => ['Tracearr', 'Playback statistics, stream limits and sharing rules (Plex, Jellyfin, Emby, Silo)'],
        'tautulli_' => ['Tautulli', 'Playback statistics and stream limits for Plex, instead of Tracearr'],
        'plex_' => ['Plex share audit', 'Review shared access to a Plex server'],
    ];

    private const GROUPS = [
        'Shop' => [
            'Storefront' => ['showcase', 'coming_soon', 'app_icon'],
            'Requests and support' => ['requests_page_for', 'more_requests_url', 'request_refund_days', 'report_department'],
            'Subscriptions and refunds' => ['refund_action', 'streams_over_limit'],
            'Welcome email' => ['welcome_mail', 'welcome_text'],
        ],
        'Reminders' => [
            'Invitations and renewals' => ['remind_link', 'remind_trial', 'remind_renewal'],
            'Abandoned carts' => ['cart_reminder_hours', 'cart_reminder_again_hours'],
            'New titles and surveys' => ['new_episodes', 'news_day', 'news_mail', 'survey'],
        ],
        'Loyalty' => [
            'Subscription pauses' => ['pause_per_year', 'pause_max_days'],
            'Referral rewards and friend passes' => ['referral_percent', 'referral_products', 'referral_reward_months', 'friend_pass'],
            'Returning customers' => ['winback_days', 'winback_percent', 'winback_valid_days'],
            'Anniversary rewards' => ['anniversary_months', 'anniversary_reward', 'anniversary_amount'],
        ],
        'Discord' => [
            'Community and sign-in' => ['discord_invite_url', 'discord_guild_id', 'discord_client_id', 'discord_client_secret'],
            'Bot and announcements' => ['discord_bot_token', 'discord_public_key', 'announce_channel_id'],
            'Membership rules' => ['discord_gate_shop', 'discord_suspend_leavers', 'discord_grace_hours'],
        ],
        'Alerts and clean-up' => [
            'Alerts and heartbeat' => ['alert_webhook', 'heartbeat_url'],
            'Unused media accounts' => ['cleanup_disable_days', 'cleanup_delete_days'],
        ],
    ];

    public static function canAccess(): bool
    {
        return (bool) Auth::user()?->hasPermission('admin.servers.update') || (bool) Auth::user()?->hasPermission('admin.settings.update');
    }

    /** The fields in Paymenter's format, by name. */
    private static function fields(): array
    {
        $byName = [];
        foreach ((new Wizarr([]))->allConfigFields() as $field) {
            $byName[$field['name']] = $field;
        }

        return $byName;
    }

    public function mount(): void
    {
        Wizarr::migrateSettings();
        $values = Wizarr::globalSettings() ?? [];
        $fill = [];
        foreach (self::fields() as $name => $field) {
            if (!in_array($name, Wizarr::globalKeys(), true)) {
                continue;
            }
            if (in_array($name, Wizarr::secretKeys(), true)) {
                $fill[$name] = null; // never sent to the browser; empty keeps the stored one

                continue;
            }
            $value = $values[$name] ?? ($field['default'] ?? null);
            if (!empty($field['multiple']) && is_string($value)) {
                $value = json_decode($value, true) ?: array_filter(explode(',', $value));
            }
            if (($field['type'] ?? '') === 'checkbox') {
                $value = in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true);
            }
            $fill[$name] = $value;
        }
        $this->form->fill($fill);
    }

    public function getSubheading(): ?string
    {
        return 'Settings for the whole shop. Set each media server’s address and credentials under Servers.';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedSchema::make('form')]);
    }

    public function form(Schema $schema): Schema
    {
        $fields = self::fields();
        $tabs = [];
        foreach (Wizarr::SETTING_TABS as $label => $names) {
            $components = [Text::make(self::TAB_HELP[$label])->color('gray')->columnSpanFull()];
            array_push($components, ...($label === 'Connections'
                ? $this->connectionSections($fields, $names)
                : $this->settingsSections($fields, $names, self::GROUPS[$label] ?? [])));
            $tabs[] = Tab::make($label)->icon(self::ICONS[$label] ?? null)->schema($components);
        }

        return $schema->statePath('data')->components([Tabs::make('settings')->tabs($tabs)->persistTabInQueryString()]);
    }

    private function settingsSections(array $fields, array $names, array $groups): array
    {
        $sections = [];
        foreach ($groups as $title => $group) {
            $group = array_intersect($names, $group);
            $sections[] = Section::make($title)
                ->compact()
                ->columns(['md' => 2])
                ->columnSpanFull()
                ->schema($this->inputs($fields, $group));
            $names = array_diff($names, $group);
        }

        return [...$sections, ...$this->inputs($fields, $names)];
    }

    private function connectionSections(array $fields, array $names): array
    {
        $sections = [];
        $connectionFields = array_intersect_key($fields, array_flip($names));
        $secrets = Wizarr::secretKeys();
        foreach (self::INTEGRATIONS as $prefix => [$title, $help]) {
            $integration = array_values(array_filter($names, fn ($name) => str_starts_with($name, $prefix)));
            foreach (array_intersect($integration, $secrets) as $name) {
                $field = $connectionFields[$name];
                $connectionFields[$name]['description'] = trim(($field['description'] ?? '') . ' Leave blank to keep a saved credential.');
            }
            $description = function () use ($help, $integration, $prefix): string {
                $values = Wizarr::globalSettings() ?? [];
                $saved = array_filter($integration, fn ($name) => trim((string) ($values[$name] ?? '')) !== '');
                $status = match (true) {
                    $saved === [] => 'Not set up',
                    count($saved) === count($integration) => 'Settings saved',
                    $prefix === 'radarr_' && in_array('radarr_url', $saved, true) && in_array('radarr_api_key', $saved, true)
                        => 'Add a root folder and quality profile ID for movie requests',
                    default => 'Partially set up',
                };

                return $help . ' · ' . $status;
            };
            $sections[] = Section::make($title)
                ->description($description)
                ->compact()
                ->columns(['md' => 2])
                ->columnSpanFull()
                ->schema($this->inputs($connectionFields, $integration));
            $connectionFields = array_diff_key($connectionFields, array_flip($integration));
        }

        return [...$sections, ...$this->inputs($connectionFields, array_keys($connectionFields))];
    }

    private function inputs(array $fields, array $names): array
    {
        $inputs = [];
        foreach ($names as $name) {
            if (isset($fields[$name])) {
                try {
                    $inputs[] = FilamentInput::convert($fields[$name]);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        return $inputs;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')->label('Save')->icon('ri-save-line')->action(function () {
                $state = $this->form->getState();
                // Secrets are not in the form: an empty one keeps what is stored (Wizarr::updateGlobalSettings).
                Wizarr::updateGlobalSettings(array_intersect_key($state, array_flip(Wizarr::globalKeys())));
                foreach (Wizarr::secretKeys() as $secret) {
                    $this->data[$secret] = null;
                }
                Cache::forget('wizarr:coming-on');
                Notification::make()->title('Saved')->success()->send();
            }),
        ];
    }
}
