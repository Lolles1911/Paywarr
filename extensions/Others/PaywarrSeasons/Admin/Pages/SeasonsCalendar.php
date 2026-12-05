<?php

namespace Paymenter\Extensions\Others\PaywarrSeasons\Admin\Pages;

use App\Models\Product;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Others\PaywarrSeasons\Calendar;
use Paymenter\Extensions\Others\PaywarrSeasons\ChristmasCalendar;
use Throwable;

/**
 * Paywarr: Mail and offers → Christmas calendar: who opens doors and which
 * gifts are on, the 24 doors (a ready plan, each door can be changed, with a
 * picture and a link) and how many customers opened each.
 */
class SeasonsCalendar extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-gift-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Paywarr: Mail and offers';

    protected static ?int $navigationSort = 1290;

    /** Its group and place in Paywarr's menu (PaywarrMenu); the defaults above without it. */
    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        $menu = 'Paymenter\\Extensions\\Servers\\Wizarr\\Admin\\PaywarrMenu';

        return (class_exists($menu) ? $menu::groupOf(static::class) : null) ?? parent::getNavigationGroup();
    }

    public static function getNavigationSort(): ?int
    {
        $menu = 'Paymenter\\Extensions\\Servers\\Wizarr\\Admin\\PaywarrMenu';

        return (class_exists($menu) ? $menu::sortOf(static::class) : null) ?? parent::getNavigationSort();
    }

    /** With Paywarr 2.23+: one sidebar item with its neighbours ("Events"), and them as tabs. */
    public static function getNavigationItems(): array
    {
        $menu = 'Paymenter\\Extensions\\Servers\\Wizarr\\Admin\\PaywarrMenu';

        return method_exists($menu, 'navigationItems')
            ? $menu::navigationItems(static::class, fn (): array => parent::getNavigationItems())
            : parent::getNavigationItems();
    }

    public function getSubNavigation(): array
    {
        $menu = 'Paymenter\\Extensions\\Servers\\Wizarr\\Admin\\PaywarrMenu';

        return (method_exists($menu, 'subNavigation') ? $menu::subNavigation(static::class) : []) ?: parent::getSubNavigation();
    }

    public static function getSubNavigationPosition(): SubNavigationPosition
    {
        return SubNavigationPosition::Top;
    }

    protected static ?string $navigationLabel = 'Christmas calendar';

    protected static ?string $title = 'Christmas calendar';

    protected static ?string $slug = 'paywarr-seasons-calendar';

    public static function canAccess(): bool
    {
        return (bool) Auth::user()?->hasPermission('admin.services.view');
    }

    private static function canEdit(): bool
    {
        return (bool) Auth::user()?->hasPermission('admin.services.update');
    }

    public function getSubheading(): ?string
    {
        $state = ChristmasCalendar::enabled()
            ? 'On.'
            : 'Off: turn on "Christmas calendar" in Extensions → Paywarr Seasons.';
        $rules = ChristmasCalendar::rules();
        $t = Calendar::totals(ChristmasCalendar::plan());
        $year = (int) ChristmasCalendar::now()->format('Y');
        $people = ChristmasCalendar::openedCounts($year)['people'];

        $odds = Calendar::odds(ChristmasCalendar::plan(), $rules);

        return $state . ' Who opens doors: ' . self::whoText($rules) . '. Door N opens on December N'
            . ($rules['catch_up'] ? ', and missed doors stay open until December 31' : ' and closes when the day is over (missed doors are gone)') . ' (the shop\'s time zone). '
            . 'The odds customers see: ' . implode(', ', array_map(fn ($key, $name) => $name . ' ' . $odds[$key] . '%', array_keys(Calendar::RARITIES), Calendar::RARITIES))
            . ($rules['eve_rare'] ? '; door 24 draws only Rare or better' : '') . '. '
            . 'All 24 doors give one customer ' . $t['days'] . ' free days, ' . $t['requests'] . ' free requests (a free day instead without a request limit), '
            . $t['discount'] . ' discount(s) on the next invoice (the biggest is kept, once, no code needed), ' . $t['friend'] . ' friend code(s), '
            . $t['code'] . ' code(s) for the customer (one use, ' . Calendar::VALID_DAYS . ' days) and ' . $t['surprise'] . ' surprise(s). '
            . ($rules['off'] ? 'Turned off: ' . implode(', ', array_map(fn ($type) => Calendar::TYPES[$type], $rules['off'])) . ' (those doors give their greeting). ' : '')
            . $people . ' customer(s) opened a door in ' . $year . '.';
    }

    private static function whoText(array $rules): string
    {
        if ($rules['everyone']) {
            return 'everyone with an account (without a subscription: no free days or requests)';
        }
        $who = ['paying customers'];
        if ($rules['trial']) {
            $who[] = 'trials';
        }
        if ($rules['free']) {
            $who[] = 'free access and gift cards';
        }

        return implode(', ', $who) . ($rules['products'] ? ' on ' . count($rules['products']) . ' chosen product(s)' : '');
    }

    /** The Paywarr products, for "Only these products". */
    private static function products(): array
    {
        try {
            return Product::whereHas('server', fn ($q) => $q->where('extension', 'Wizarr'))->orderBy('name')->pluck('name', 'id')->all();
        } catch (Throwable $e) {
            return [];
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('rules')->label('Who and which gifts')->icon('ri-team-line')
                ->visible(fn () => self::canEdit())
                ->fillForm(fn () => ChristmasCalendar::rules())
                ->schema([
                    Toggle::make('catch_up')->label('Missed doors can be opened until December 31')
                        ->helperText('Off: a door opens only on its own day; after that it shows as "Missed", gone for good.'),
                    Toggle::make('eve_rare')->label('Door 24 draws only Rare or better')
                        ->helperText('When door 24 is a surprise: only its Rare, Epic and Legendary gifts (if it has any).'),
                    Toggle::make('trial')->label('Customers in a trial'),
                    Toggle::make('free')->label('Customers with free access or a gift card'),
                    Toggle::make('everyone')->label('Everyone with an account, also without a subscription')
                        ->helperText('Without a subscription they get the greeting instead of free days and free requests; discounts, codes, pictures and links work.'),
                    Select::make('products')->label('Only these products')->multiple()->options(fn () => self::products())
                        ->helperText('Empty = every Paywarr product. Customers with a paid subscription always count, on these products.'),
                    CheckboxList::make('off')->label('Gifts that are off')
                        ->options(array_diff_key(Calendar::TYPES, ['note' => 1, 'surprise' => 1]))
                        ->helperText('A door with a gift that is off gives its greeting only; a surprise never draws it.'),
                ])
                ->modalHeading('Who and which gifts')
                ->modalSubmitActionLabel('Save')
                ->action(function (array $data) {
                    ChristmasCalendar::saveRules($data);
                    Notification::make()->title('Saved')->success()->send();
                    $this->resetTable();
                }),
            Action::make('ready')->label('Use the ready plan')->icon('ri-refresh-line')->color('gray')
                ->visible(fn () => self::canEdit())
                ->requiresConfirmation()
                ->modalDescription('Every door gets the gift and text of the ready plan again. Doors customers opened already keep what they got.')
                ->action(function () {
                    ChristmasCalendar::useReadyPlan();
                    Notification::make()->title('The ready plan is back')->success()->send();
                    $this->resetTable();
                }),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function () {
                $counts = ChristmasCalendar::openedCounts((int) ChristmasCalendar::now()->format('Y'))['doors'];
                $rows = [];
                foreach (ChristmasCalendar::plan() as $day => $door) {
                    $rows['d' . $day] = $door + ['day' => $day, 'opened' => $counts[$day] ?? 0];
                }

                return $rows;
            })
            ->paginated(false)
            ->columns([
                TextColumn::make('day')->label('Door'),
                TextColumn::make('type')->label('Gift')->state(fn (array $record) => self::giftText($record))->badge()
                    ->color(fn (array $record) => in_array($record['type'], ChristmasCalendar::rules()['off'], true) ? 'gray'
                        : match ($record['type']) { 'days' => 'success', 'requests' => 'info', 'discount' => 'warning', 'friend', 'code' => 'primary', 'surprise' => 'danger', default => 'gray' }),
                TextColumn::make('text')->label('Text the customer sees')->wrap(),
                TextColumn::make('opened')->label('Opened'),
            ])
            ->recordActions([
                Action::make('edit')->label('Edit')->icon('ri-pencil-line')
                    ->visible(fn () => self::canEdit())
                    ->fillForm(fn (array $record) => array_intersect_key($record, array_flip(['type', 'amount', 'rarity', 'text', 'choices', 'image', 'link', 'link_text']))
                        + ['choices' => [['type' => 'days', 'amount' => 1, 'weight' => 70], ['type' => 'requests', 'amount' => 2, 'weight' => 30]]])
                    ->schema([
                        Select::make('type')->label('Gift')->options(Calendar::TYPES)->required()->live(),
                        self::amountField('amount', fn ($get) => $get('type'))
                            ->hidden(fn ($get) => in_array($get('type'), ['note', 'surprise'], true)),
                        self::rarityField()->hidden(fn ($get) => $get('type') === 'surprise'),
                        Repeater::make('choices')->label('The gifts it draws from')
                            ->helperText('One is drawn each time a customer opens the door. Weight: the higher, the more often (e.g. 70, 25 and 5).')
                            ->schema([
                                Select::make('type')->label('Gift')->options(array_diff_key(Calendar::TYPES, ['surprise' => 1]))->required()->live(),
                                self::amountField('amount', fn ($get) => $get('type'))->hidden(fn ($get) => $get('type') === 'note'),
                                TextInput::make('weight')->label('Weight')->numeric()->integer()->minValue(1)->maxValue(100)->default(10)->required(),
                                self::rarityField(),
                            ])
                            ->columns(4)->minItems(2)->maxItems(6)->defaultItems(2)
                            ->visible(fn ($get) => $get('type') === 'surprise'),
                        Textarea::make('text')->label('Text the customer sees')->maxLength(300)->rows(2),
                        FileUpload::make('image')->label('Picture (optional)')->image()
                            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/gif', 'image/webp'])
                            ->disk('public')->directory(Calendar::IMAGE_DIR)->visibility('public')->maxSize(2048),
                        TextInput::make('link')->label('Link (optional)')->url()->maxLength(500)->placeholder('https://')->live(onBlur: true),
                        TextInput::make('link_text')->label('Text on the link')->maxLength(60)->placeholder('Open')
                            ->visible(fn ($get) => trim((string) $get('link')) !== ''),
                    ])
                    ->modalHeading(fn (array $record) => 'Door ' . $record['day'])
                    ->modalSubmitActionLabel('Save')
                    ->action(function (array $record, array $data) {
                        try {
                            ChristmasCalendar::saveDoor((int) $record['day'], self::doorFromForm($data));
                            Notification::make()->title('Saved')->success()->send();
                        } catch (Throwable $e) {
                            Notification::make()->title('Not saved')->body('Check the gift, the amounts and the link (http or https).')->danger()->send();
                        }
                        $this->resetTable();
                    }),
            ]);
    }

    /** The amount of a gift: days, requests or percent. */
    private static function amountField(string $name, callable $type): TextInput
    {
        return TextInput::make($name)->label(fn ($get) => match ($type($get)) {
            'days' => 'Days', 'requests' => 'Requests (for ' . Calendar::REQUEST_DAYS . ' days)', 'discount', 'friend', 'code' => 'Percent off', default => 'Amount',
        })->numeric()->integer()->minValue(1)
            ->maxValue(fn ($get) => in_array($type($get), Calendar::PERCENT, true) ? 100 : 365)
            ->required(fn ($get) => !in_array($type($get), ['note', 'surprise'], true));
    }

    /** Automatic (from the gift's size) or a chosen rarity. */
    private static function rarityField(): Select
    {
        return Select::make('rarity')->label('Rarity')->options(Calendar::RARITIES)->placeholder('Automatic')
            ->helperText('Automatic: bigger gifts are rarer.');
    }

    /** The form's values as a door (a hidden amount is 0; an upload is its path). */
    private static function doorFromForm(array $data): array
    {
        $image = $data['image'] ?? null;
        if (is_array($image)) {
            $image = reset($image) ?: null;
        }
        $choices = array_values(array_map(fn ($c) => ['type' => (string) ($c['type'] ?? ''), 'amount' => (int) ($c['amount'] ?? 0), 'weight' => (int) ($c['weight'] ?? 0), 'rarity' => (string) ($c['rarity'] ?? '')],
            is_array($data['choices'] ?? null) ? $data['choices'] : []));

        return ['type' => (string) ($data['type'] ?? ''), 'amount' => (int) ($data['amount'] ?? 0), 'rarity' => (string) ($data['rarity'] ?? ''), 'text' => (string) ($data['text'] ?? ''),
            'choices' => $choices, 'image' => is_string($image) ? $image : '', 'link' => (string) ($data['link'] ?? ''), 'link_text' => (string) ($data['link_text'] ?? '')];
    }

    private static function giftText(array $door): string
    {
        $text = self::oneGift($door);
        if ($door['type'] === 'surprise') {
            $total = array_sum(array_column($door['choices'] ?? [], 'weight')) ?: 1;
            $text = 'Surprise: ' . implode(' / ', array_map(fn ($c) => self::oneGift($c) . ' (' . round($c['weight'] * 100 / $total) . '%, ' . Calendar::RARITIES[Calendar::rarity($c)] . ')', $door['choices'] ?? []));
        } else {
            $text .= ' · ' . Calendar::RARITIES[Calendar::rarity($door)];
        }
        $extras = array_filter([isset($door['image']) ? 'picture' : null, isset($door['link']) ? 'link' : null]);
        $off = in_array($door['type'], ChristmasCalendar::rules()['off'], true) ? ' (off: greeting only)' : '';

        return $text . $off . ($extras ? ' + ' . implode(' and ', $extras) : '');
    }

    private static function oneGift(array $gift): string
    {
        return match ($gift['type']) {
            'days' => $gift['amount'] . ' free day(s)',
            'requests' => $gift['amount'] . ' free request(s)',
            'discount' => $gift['amount'] . '% off the next invoice',
            'friend' => 'Friend code, ' . $gift['amount'] . '% off',
            'code' => 'Code for the customer, ' . $gift['amount'] . '% off',
            default => 'Greeting only',
        };
    }
}
