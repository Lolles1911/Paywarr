<?php

namespace Paymenter\Extensions\Others\PaywarrSeasons\Admin\Pages;

use App\Models\Product;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Others\PaywarrSeasons\Admin\InPaywarrMenu;
use Paymenter\Extensions\Others\PaywarrSeasons\Calendar;
use Paymenter\Extensions\Others\PaywarrSeasons\CalendarReport;
use Paymenter\Extensions\Others\PaywarrSeasons\ChristmasCalendar;
use Throwable;

/**
 * Paywarr: Mail and offers → Christmas calendar: who opens doors and which
 * gifts are on, the 24 doors of a year (a ready plan, each door can be
 * changed, with a picture and a link; next year's can be made ready ahead,
 * or copied) and how many customers opened each. "Preview" shows a December
 * day with what one customer can expect by then; "Customer's gifts" shows
 * what a customer got, when, on which subscription and where it is kept.
 */
class SeasonsCalendar extends Page implements HasTable
{
    use InPaywarrMenu;
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-gift-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Paywarr: Mail and offers';

    protected static ?int $navigationSort = 1290;

    protected static ?string $navigationLabel = 'Christmas calendar';

    protected static ?string $title = 'Christmas calendar';

    protected static ?string $slug = 'paywarr-seasons-calendar';

    /** The year shown (this year when empty); last year to two years ahead. */
    public ?int $year = null;

    /** The December day "Preview" shows; null: none. */
    public ?int $previewDay = null;

    /** The customer "Customer's gifts" shows; null: none. */
    public ?int $giftsFor = null;

    private function year(): int
    {
        $now = (int) ChristmasCalendar::now()->format('Y');

        return $this->year !== null && $this->year >= $now - 1 && $this->year <= $now + 2 ? $this->year : $now;
    }

    /** The years to choose from: last year to two years ahead. */
    private static function years(): array
    {
        $now = (int) ChristmasCalendar::now()->format('Y');
        $years = [];
        foreach (range($now - 1, $now + 2) as $y) {
            $years[$y] = $y . ($y === $now ? ' (this year)' : ($y < $now ? ' (looking back)' : ''));
        }

        return $years;
    }

    /** Doors of this year and later can be changed; last year's are kept as they were. */
    private function editable(): bool
    {
        return self::canEdit() && $this->year() >= (int) ChristmasCalendar::now()->format('Y');
    }

    public function getSubheading(): ?string
    {
        $state = ChristmasCalendar::enabled()
            ? 'On.'
            : 'Off: turn on "Christmas calendar" in Extensions → Paywarr Seasons.';
        $rules = ChristmasCalendar::rules();
        $year = $this->year();
        $plan = ChristmasCalendar::plan($year);
        $t = Calendar::totals($plan);
        $people = ChristmasCalendar::openedCounts($year)['people'];
        $now = (int) ChristmasCalendar::now()->format('Y');
        $own = in_array($year, ChristmasCalendar::planYears(), true);
        $odds = Calendar::odds($plan, $rules);

        return $state . ' The plan for ' . $year . ($year === $now ? ' (this year)' : ($year > $now ? ': customers see it from December 1, ' . $year : ', as it was')) . ', '
            . ($own ? 'its own.' : 'carried on from an earlier year (or the ready plan) until a door is changed or a plan is copied.') . ' Who opens doors: ' . self::whoText($rules) . '. Door N opens on December N'
            . ($rules['catch_up'] ? ', and missed doors stay open until December 31' : ' and closes when the day is over (missed doors are gone)') . ' (the shop\'s time zone). '
            . 'The odds customers see: ' . implode(', ', array_map(fn ($key, $name) => $name . ' ' . $odds[$key] . '%', array_keys(Calendar::RARITIES), Calendar::RARITIES))
            . ($rules['eve_rare'] ? '; door 24 draws only Rare or better' : '') . '. '
            . 'All 24 doors give one customer ' . $t['days'] . ' free days, ' . $t['requests'] . ' free requests (a free day instead without a request limit), '
            . $t['discount'] . ' discount(s) on the next invoice (the biggest is kept, once, no code needed), ' . $t['friend'] . ' friend code(s), '
            . $t['code'] . ' code(s) for the customer (one use, ' . Calendar::VALID_DAYS . ' days), ' . $t['surprise'] . ' surprise(s) and ' . $t['random'] . ' Random door(s) (counted above only by their odds). '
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
                        ->helperText('When door 24 is a surprise or Random: only its Rare, Epic and Legendary gifts (if it has any).'),
                    Toggle::make('trial')->label('Customers in a trial'),
                    Toggle::make('free')->label('Customers with free access or a gift card'),
                    Toggle::make('everyone')->label('Everyone with an account, also without a subscription')
                        ->helperText('Without a subscription they get the greeting instead of free days and free requests; discounts, codes, pictures and links work.'),
                    Select::make('products')->label('Only these products')->multiple()->options(fn () => self::products())
                        ->helperText('Empty = every Paywarr product. Customers with a paid subscription always count, on these products.'),
                    CheckboxList::make('off')->label('Gifts that are off')
                        ->options(array_diff_key(Calendar::TYPES, array_flip(Calendar::NOT_GIFTS)))
                        ->helperText('A door with a gift that is off gives its greeting only; a surprise or a Random door never draws it.'),
                ])
                ->modalHeading('Who and which gifts')
                ->modalSubmitActionLabel('Save')
                ->action(function (array $data) {
                    abort_unless(self::canEdit(), 403);
                    ChristmasCalendar::saveRules($data);
                    Notification::make()->title('Saved')->success()->send();
                    $this->resetTable();
                }),
            Action::make('year')->label(fn () => 'Year: ' . $this->year())->icon('ri-calendar-line')->color('gray')
                ->fillForm(fn () => ['year' => $this->year()])
                ->schema([Select::make('year')->label('Show the plan for')->options(fn () => self::years())->required()
                    ->helperText('Next year\'s plan can be made ready now; customers see it from December 1 that year.')])
                ->modalSubmitActionLabel('Show')
                ->action(function (array $data) {
                    $this->year = isset(self::years()[(int) $data['year']]) ? (int) $data['year'] : null;
                    $this->previewDay = null;
                    $this->resetTable();
                }),
        ];
    }

    /** The year's plan and the looks into it, in a row above the doors (it wraps; the header has room for two). */
    private function tools(): array
    {
        return [
            Action::make('copy')->label('Copy a plan')->icon('ri-file-copy-line')->color('gray')
                ->visible(fn () => $this->editable())
                ->schema([Select::make('from')->label(fn () => 'Copy into ' . $this->year() . ' the plan of')
                    ->options(fn () => array_diff_key(self::years(), [$this->year() => 1]))->required()])
                ->modalDescription('Every door of this year\'s plan gets the gift, text, picture and link of the other year\'s. Doors customers opened already keep what they got.')
                ->modalSubmitActionLabel('Copy')
                ->action(function (array $data) {
                    abort_unless($this->editable() && isset(self::years()[(int) $data['from']]), 403);
                    ChristmasCalendar::copyPlan((int) $data['from'], $this->year());
                    Notification::make()->title('Copied')->success()->send();
                    $this->resetTable();
                }),
            Action::make('ready')->label('Use the ready plan')->icon('ri-refresh-line')->color('gray')
                ->visible(fn () => $this->editable())
                ->requiresConfirmation()
                ->modalDescription('Every door of this year\'s plan gets the gift and text of the ready plan again. Doors customers opened already keep what they got.')
                ->action(function () {
                    abort_unless($this->editable(), 403);
                    ChristmasCalendar::useReadyPlan($this->year());
                    Notification::make()->title('The ready plan is back')->success()->send();
                    $this->resetTable();
                }),
            Action::make('pool')->label('Gift pool')->icon('ri-dice-line')->color('gray')
                ->visible(fn () => self::canEdit())
                ->fillForm(fn () => ['pool' => ChristmasCalendar::rules()['pool']])
                ->schema([
                    Repeater::make('pool')->label('The gifts')
                        ->helperText('A Random door draws one of these for each customer when it is opened, and "Shuffle" fills doors from here. Weight: the higher, the more often (e.g. 30, 25, 20, 10, 10 and 5). Gifts that are off are never drawn.')
                        ->schema(self::choiceFields())
                        ->columns(4)->minItems(2)->maxItems(10)->defaultItems(2),
                ])
                ->modalHeading('Gift pool')
                ->modalSubmitActionLabel('Save')
                ->action(function (array $data) {
                    abort_unless(self::canEdit(), 403);
                    try {
                        ChristmasCalendar::savePool(self::choicesFromForm($data['pool'] ?? []));
                        Notification::make()->title('Saved')->success()->send();
                    } catch (Throwable $e) {
                        Notification::make()->title('Not saved')->body('2 to 10 gifts, each with an amount and a weight from 1 to 100.')->danger()->send();
                    }
                    $this->resetTable();
                }),
            Action::make('shuffle')->label('Shuffle')->icon('ri-shuffle-line')->color('gray')
                ->visible(fn () => $this->editable())
                ->fillForm(['how' => 'draw', 'keep_greetings' => true])
                ->schema([
                    Select::make('how')->label('Behind the doors')->required()->options([
                        'draw' => 'Gifts drawn now from the pool: the same for every customer, shown here before December',
                        'random' => 'Random doors: each customer gets their own gift from the pool when they open it',
                    ]),
                    Toggle::make('keep_greetings')->label('Keep the greeting-only doors as they are'),
                ])
                ->modalDescription('New gifts from the gift pool behind the doors of this year\'s plan. Doors customers opened already stay as they are, and gifts that are off are not drawn. Drawn gifts get a plain text you can change with Edit; "Use the ready plan" brings the ready plan back.')
                ->modalSubmitActionLabel('Shuffle')
                ->action(function (array $data) {
                    abort_unless($this->editable(), 403);
                    $done = ChristmasCalendar::shufflePlan($this->year(), ($data['how'] ?? '') === 'random', (bool) ($data['keep_greetings'] ?? true));
                    Notification::make()->title('Shuffled ' . $done['shuffled'] . ' door(s)')
                        ->body($done['kept'] ? $done['kept'] . ' door(s) kept: opened by a customer already' . (($data['keep_greetings'] ?? true) ? ', or a greeting only' : '') . '.' : null)
                        ->success()->send();
                    $this->resetTable();
                }),
            Action::make('preview')->label('Preview')->icon('ri-eye-line')->color('gray')
                ->fillForm(fn () => ['day' => $this->previewDay ?? max(1, min(24, (int) ChristmasCalendar::now()->format('j')))])
                ->schema([Select::make('day')->label('December')->options(array_combine(range(1, 31), range(1, 31)))->required()
                    ->helperText('Which doors are open that day, and what one customer who opened every one of them can expect. Nothing is given.')])
                ->modalSubmitActionLabel('Show')
                ->action(function (array $data) {
                    $day = (int) $data['day'];
                    $this->previewDay = $day >= 1 && $day <= 31 ? $day : null;
                }),
            Action::make('gifts')->label('Customer\'s gifts')->icon('ri-user-search-line')->color('gray')
                ->schema([TextInput::make('customer')->label('Customer')->placeholder('ID or email')->required()->maxLength(190)])
                ->modalSubmitActionLabel('Show')
                ->action(function (array $data) {
                    $who = trim((string) $data['customer']);
                    $user = ctype_digit($who) ? User::find((int) $who) : User::where('email', $who)->first();
                    if ($user === null) {
                        Notification::make()->title('No customer with that ID or email')->warning()->send();

                        return;
                    }
                    $this->giftsFor = (int) $user->id;
                }),
            Action::make('hide')->label('Hide preview and gifts')->icon('ri-close-line')->color('gray')->link()
                ->visible(fn () => $this->previewDay !== null || $this->giftsFor !== null)
                ->action(function () {
                    $this->previewDay = null;
                    $this->giftsFor = null;
                }),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Actions::make($this->tools()),
            Section::make(fn () => 'Preview: December ' . $this->previewDay . ', ' . $this->year())
                ->visible(fn () => $this->previewDay !== null)
                ->schema([Html::make(fn () => new HtmlString(CalendarReport::preview(ChristmasCalendar::plan($this->year()), ChristmasCalendar::rules(), (int) $this->previewDay)))]),
            Section::make(fn () => 'Customer\'s gifts in ' . $this->year())
                ->visible(fn () => $this->giftsFor !== null)
                ->schema([Html::make(fn () => new HtmlString($this->giftsHtml()))]),
            EmbeddedTable::make(),
        ]);
    }

    /** What the chosen customer got this year, when, on which subscription, the discount, and where it is all kept. */
    private function giftsHtml(): string
    {
        $user = $this->giftsFor !== null ? User::find($this->giftsFor) : null;
        if ($user === null) {
            return '<p>The customer is gone.</p>';
        }
        $year = $this->year();

        return CalendarReport::gifts($user, $year, ChristmasCalendar::opened($user, $year), ChristmasCalendar::discountStatus($user));
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function () {
                $counts = ChristmasCalendar::openedCounts($this->year())['doors'];
                $rows = [];
                foreach (ChristmasCalendar::plan($this->year()) as $day => $door) {
                    $rows['d' . $day] = $door + ['day' => $day, 'opened' => $counts[$day] ?? 0];
                }

                return $rows;
            })
            ->paginated(false)
            ->columns([
                TextColumn::make('day')->label('Door'),
                TextColumn::make('type')->label('Gift')->state(fn (array $record) => CalendarReport::giftText($record, ChristmasCalendar::rules()['off']))->badge()
                    ->color(fn (array $record) => in_array($record['type'], ChristmasCalendar::rules()['off'], true) ? 'gray'
                        : match ($record['type']) { 'days' => 'success', 'requests' => 'info', 'discount' => 'warning', 'friend', 'code' => 'primary', 'surprise', 'random' => 'danger', default => 'gray' }),
                TextColumn::make('text')->label('Text the customer sees')->wrap(),
                TextColumn::make('opened')->label('Opened'),
            ])
            ->recordActions([
                Action::make('edit')->label('Edit')->icon('ri-pencil-line')
                    ->visible(fn () => $this->editable())
                    ->fillForm(fn (array $record) => array_intersect_key($record, array_flip(['type', 'amount', 'rarity', 'text', 'choices', 'image', 'link', 'link_text']))
                        + ['choices' => [['type' => 'days', 'amount' => 1, 'weight' => 70], ['type' => 'requests', 'amount' => 2, 'weight' => 30]]])
                    ->schema([
                        Select::make('type')->label('Gift')->options(Calendar::TYPES)->required()->live(),
                        self::amountField('amount', fn ($get) => $get('type'))
                            ->hidden(fn ($get) => in_array($get('type'), Calendar::NOT_GIFTS, true)),
                        self::rarityField()->hidden(fn ($get) => in_array($get('type'), ['surprise', 'random'], true)),
                        Repeater::make('choices')->label('The gifts it draws from')
                            ->helperText('One is drawn each time a customer opens the door. Weight: the higher, the more often (e.g. 70, 25 and 5).')
                            ->schema(self::choiceFields())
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
                    ->modalHeading(fn (array $record) => 'Door ' . $record['day'] . ', ' . $this->year())
                    ->modalSubmitActionLabel('Save')
                    ->action(function (array $record, array $data) {
                        abort_unless($this->editable(), 403);
                        try {
                            ChristmasCalendar::saveDoor((int) $record['day'], self::doorFromForm($data), $this->year());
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
            ->required(fn ($get) => !in_array($type($get), Calendar::NOT_GIFTS, true));
    }

    /** One gift a surprise or the gift pool draws from: kind, amount, weight and rarity. */
    private static function choiceFields(): array
    {
        return [
            Select::make('type')->label('Gift')->options(array_diff_key(Calendar::TYPES, ['surprise' => 1, 'random' => 1]))->required()->live(),
            self::amountField('amount', fn ($get) => $get('type'))->hidden(fn ($get) => $get('type') === 'note'),
            TextInput::make('weight')->label('Weight')->numeric()->integer()->minValue(1)->maxValue(100)->default(10)->required(),
            self::rarityField(),
        ];
    }

    /** A form's repeater rows as gifts to draw from (a hidden amount is 0). */
    private static function choicesFromForm(mixed $rows): array
    {
        return array_values(array_map(fn ($c) => ['type' => (string) ($c['type'] ?? ''), 'amount' => (int) ($c['amount'] ?? 0), 'weight' => (int) ($c['weight'] ?? 0), 'rarity' => (string) ($c['rarity'] ?? '')],
            is_array($rows) ? array_filter($rows, 'is_array') : []));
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
        $choices = self::choicesFromForm($data['choices'] ?? []);

        return ['type' => (string) ($data['type'] ?? ''), 'amount' => (int) ($data['amount'] ?? 0), 'rarity' => (string) ($data['rarity'] ?? ''), 'text' => (string) ($data['text'] ?? ''),
            'choices' => $choices, 'image' => is_string($image) ? $image : '', 'link' => (string) ($data['link'] ?? ''), 'link_text' => (string) ($data['link_text'] ?? '')];
    }
}
