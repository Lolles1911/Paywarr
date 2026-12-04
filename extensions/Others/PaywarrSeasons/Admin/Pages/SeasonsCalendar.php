<?php

namespace Paymenter\Extensions\Others\PaywarrSeasons\Admin\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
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
 * Paywarr: Offers and events → Christmas calendar: the 24 doors (a ready
 * plan, each door can be changed) and how many customers opened each.
 */
class SeasonsCalendar extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-gift-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Paywarr: Offers and events';

    protected static ?int $navigationSort = 1390;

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
        $t = Calendar::totals(ChristmasCalendar::plan());
        $year = (int) ChristmasCalendar::now()->format('Y');
        $people = ChristmasCalendar::openedCounts($year)['people'];

        return $state . ' Customers with a paid, active Paywarr subscription open door N from December N, and missed doors until December 31 (the shop\'s time zone). '
            . 'All 24 doors give one customer ' . $t['days'] . ' free days, ' . $t['requests'] . ' free requests (a free day instead without a request limit), '
            . $t['discount'] . ' discount(s) on the next invoice (the biggest is kept, once) and ' . $t['friend'] . ' friend code(s) (one use, ' . Calendar::VALID_DAYS . ' days). '
            . $people . ' customer(s) opened a door in ' . $year . '.';
    }

    protected function getHeaderActions(): array
    {
        return [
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
                    ->color(fn (array $record) => match ($record['type']) { 'days' => 'success', 'requests' => 'info', 'discount' => 'warning', 'friend' => 'primary', default => 'gray' }),
                TextColumn::make('text')->label('Text the customer sees')->wrap(),
                TextColumn::make('opened')->label('Opened'),
            ])
            ->recordActions([
                Action::make('edit')->label('Edit')->icon('ri-pencil-line')
                    ->visible(fn () => self::canEdit())
                    ->fillForm(fn (array $record) => ['type' => $record['type'], 'amount' => $record['amount'], 'text' => $record['text']])
                    ->schema([
                        Select::make('type')->label('Gift')->options(Calendar::TYPES)->required()->live(),
                        TextInput::make('amount')->label(fn ($get) => match ($get('type')) {
                            'days' => 'Days', 'requests' => 'Requests (for ' . Calendar::REQUEST_DAYS . ' days)', 'discount', 'friend' => 'Percent off', default => 'Amount',
                        })->numeric()->integer()->minValue(1)->maxValue(fn ($get) => in_array($get('type'), ['discount', 'friend'], true) ? 100 : 365)
                            ->required(fn ($get) => $get('type') !== 'note')->hidden(fn ($get) => $get('type') === 'note'),
                        Textarea::make('text')->label('Text the customer sees')->maxLength(300)->rows(2),
                    ])
                    ->modalHeading(fn (array $record) => 'Door ' . $record['day'])
                    ->modalSubmitActionLabel('Save')
                    ->action(function (array $record, array $data) {
                        try {
                            ChristmasCalendar::saveDoor((int) $record['day'], $data + ['amount' => 0]);
                            Notification::make()->title('Saved')->success()->send();
                        } catch (Throwable $e) {
                            Notification::make()->title('Not saved')->body('Check the gift and the amount.')->danger()->send();
                        }
                        $this->resetTable();
                    }),
            ]);
    }

    private static function giftText(array $door): string
    {
        return match ($door['type']) {
            'days' => $door['amount'] . ' free day(s)',
            'requests' => $door['amount'] . ' free request(s)',
            'discount' => $door['amount'] . '% off the next invoice',
            'friend' => 'Friend code, ' . $door['amount'] . '% off',
            default => 'Greeting only',
        };
    }
}
