<?php

namespace Paymenter\Extensions\Servers\Wizarr\Admin\Pages;

use App\Models\Server;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Paymenter\Extensions\Servers\Wizarr\Wizarr;
use Throwable;

/**
 * Paywarr → Service status: the notices customers see on top of the client
 * area and on /status. Outages are added and ended by themselves; your own
 * (planned maintenance, news) are made here, with reminders and maintenance
 * mode, and "Fixed times" make planned maintenance by themselves.
 */
class PaywarrNotices extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-broadcast-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Paywarr: Operations';

    protected static ?int $navigationSort = 302;

    protected static ?string $navigationLabel = 'Service status';

    protected static ?string $title = 'Service status';

    protected static ?string $slug = 'paywarr-notices';

    public static function canAccess(): bool
    {
        return (bool) Auth::user()?->hasPermission('admin.services.view');
    }

    public static function getNavigationBadge(): ?string
    {
        try {
            $outages = count(array_filter(Wizarr::activeNotices(), fn ($n) => $n['kind'] === 'outage'));
        } catch (Throwable $e) {
            return null;
        }

        return $outages > 0 ? (string) $outages : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public function getSubheading(): ?string
    {
        return 'Shown on top of the client area to the customers it concerns, and on the public page /status. A media server that goes down gets a notice by itself (with Tracearr on the Wizarr server; a Silo when it doesn\'t answer), ended when it is back.';
    }

    private static function canChange(): bool
    {
        return (bool) Auth::user()?->hasPermission('admin.services.update');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('status')->label('Open /status')->icon('ri-external-link-line')->color('gray')->url(fn () => url('/status'))->openUrlInNewTab(),
            Action::make('new')->label('New notice')->icon('ri-add-line')->visible(fn () => self::canChange())->modalWidth('2xl')
                ->schema([
                    TextInput::make('title')->label('Title')->required()->maxLength(120)->placeholder('Planned maintenance Sunday night'),
                    Textarea::make('text')->label('Text')->required()->rows(4)->maxLength(1000),
                    Select::make('kind')->label('Kind')->required()->default('maintenance')->live()->options(['maintenance' => 'Maintenance (orange)', 'outage' => 'Outage (red)', 'info' => 'Information (purple)']),
                    Select::make('servers')->label('For customers on')->multiple()->placeholder('Everyone')
                        ->options(fn () => Server::where('extension', 'Wizarr')->pluck('name', 'id')->all()),
                    DateTimePicker::make('starts')->label('From')->default(now())->required(),
                    DateTimePicker::make('ends')->label('Until (optional)')->helperText('Empty: until you end it.'),
                    Toggle::make('mail')->label('Mail it to those customers now'),
                    Toggle::make('discord')->label('Post it in the Discord announcements channel now')->default(true),
                    ...self::maintenanceFields(fn (Get $get) => $get('kind') === 'maintenance'),
                ])
                ->action(function (array $data) {
                    try {
                        (new Wizarr([]))->addNotice(trim($data['title']), trim($data['text']), $data['kind'], (array) ($data['servers'] ?? []),
                            strtotime((string) $data['starts']) ?: time(), !empty($data['ends']) ? (strtotime((string) $data['ends']) ?: null) : null,
                            (bool) ($data['mail'] ?? false), (bool) ($data['discord'] ?? false), (string) (Auth::user()?->email ?? ''),
                            remind: $data['kind'] === 'maintenance' ? (array) ($data['remind'] ?? []) : [], via: (array) ($data['via'] ?? []),
                            mode: $data['kind'] === 'maintenance' && !empty($data['mode']));
                        Notification::make()->title('Notice added')->success()->send();
                    } catch (InvalidArgumentException $e) {
                        Notification::make()->title('Not added')->body($e->getMessage())->danger()->send();
                    } catch (Throwable $e) {
                        report($e);
                        Notification::make()->title('Not added')->body('Something went wrong; see the log.')->danger()->send();
                    }
                    $this->resetTable();
                }),
            Action::make('schedules')->label('Fixed times')->icon('ri-calendar-schedule-line')->color('gray')->visible(fn () => self::canChange())->modalWidth('4xl')
                ->modalDescription('Maintenance at a fixed time every week (for example Sunday 03:00 for 2 hours). Its notice is made a week ahead and shows under "Planned maintenance" on /status; the reminders tell the customers. Delete a notice to skip that week.')
                ->fillForm(fn () => ['schedules' => Wizarr::maintenanceSchedules()])
                ->schema([
                    Repeater::make('schedules')->label('')->addActionLabel('Add a fixed time')->defaultItems(0)->collapsible()
                        ->itemLabel(fn (array $state) => ($state['title'] ?? '') !== '' ? $state['title'] : null)
                        ->schema([
                            Hidden::make('id'),
                            TextInput::make('title')->label('Title')->required()->maxLength(120)->placeholder('Weekly maintenance'),
                            Textarea::make('text')->label('Text')->rows(2)->maxLength(1000)->placeholder('Plex and the shop are updated. It usually takes less than an hour.'),
                            Grid::make(3)->schema([
                                Select::make('weekday')->label('Every')->required()->default(7)
                                    ->options([1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday']),
                                TextInput::make('time')->label('At (HH:MM)')->required()->default('03:00')->regex('/^([01]\d|2[0-3]):[0-5]\d$/'),
                                TextInput::make('minutes')->label('For (minutes)')->required()->numeric()->minValue(15)->maxValue(1440)->default(120),
                            ]),
                            Select::make('servers')->label('For customers on')->multiple()->placeholder('Everyone')
                                ->options(fn () => Server::where('extension', 'Wizarr')->pluck('name', 'id')->all()),
                            ...self::maintenanceFields(),
                            Toggle::make('on')->label('On')->default(true),
                        ]),
                ])
                ->action(function (array $data) {
                    try {
                        $saved = Wizarr::saveMaintenanceSchedules(array_values((array) ($data['schedules'] ?? [])));
                        (new Wizarr([]))->maintenanceTick(); // this week's notices now, not in a minute
                        Notification::make()->title(count($saved) === 1 ? '1 fixed time saved' : count($saved) . ' fixed times saved')->success()->send();
                    } catch (InvalidArgumentException $e) {
                        Notification::make()->title('Not saved')->body($e->getMessage())->danger()->send();
                    } catch (Throwable $e) {
                        report($e);
                        Notification::make()->title('Not saved')->body('Something went wrong; see the log.')->danger()->send();
                    }
                    $this->resetTable();
                }),
        ];
    }

    /** Reminders and maintenance mode, for a notice and for a fixed time. */
    private static function maintenanceFields(?\Closure $visible = null): array
    {
        $visible ??= fn () => true;

        return [
            CheckboxList::make('remind')->label('Remind the customers')->options(Wizarr::REMIND_HOURS)->default([24, 1])->columns(4)->visible($visible)
                ->helperText('Before it starts. Also a countdown on top of the client area from the first reminder, and on /status.'),
            CheckboxList::make('via')->label('Remind by')->options(Wizarr::REMIND_VIA)->default(['app', 'channel'])->columns(2)->visible($visible),
            Toggle::make('mode')->label('Maintenance mode: close the client area and the shop while it lasts')->visible($visible)
                ->helperText('Customers see "We are back at …" (the end time). Admins can still sign in and use everything; /status and payments keep working. Outage alerts are quiet during any maintenance.'),
        ];
    }

    public function content(Schema $schema): Schema
    {
        $rows = '';
        $u90 = Wizarr::uptime(90);
        foreach (Wizarr::uptime(30) as $key => $u) {
            $rows .= '<div style="margin-bottom:1rem"><div style="display:flex;justify-content:space-between"><strong>' . e($u['name']) . '</strong><span style="opacity:.75">'
                . e(($u['percent'] ?? '—') . '% (30 days) · ' . ($u90[$key]['percent'] ?? '—') . '% (90 days)') . '</span></div>' . Wizarr::uptimeBars($u['days']) . '</div>';
        }

        return $schema->components([
            \Filament\Schemas\Components\Section::make('Uptime')->description('Checked every minute; each bar is a day.')->collapsible()
                ->schema([\Filament\Schemas\Components\Html::make(new \Illuminate\Support\HtmlString($rows ?: '<p style="opacity:.7">No checks yet: needs Tracearr on the Wizarr server, or a Silo.</p>'))]),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function () {
                $rows = [];
                foreach (Wizarr::notices() as $notice) {
                    $rows[$notice['id']] = $notice;
                }

                return $rows;
            })
            ->paginated(false)
            ->columns([
                TextColumn::make('title')->label('Notice')->description(fn (array $record) => mb_substr($record['text'], 0, 120))->wrap(),
                TextColumn::make('kind')->label('Kind')->badge()->formatStateUsing(fn (string $state, array $record) => ucfirst($state) . (!empty($record['auto']) ? ' (by itself)' : ''))
                    ->color(fn (string $state) => $state === 'outage' ? 'danger' : ($state === 'maintenance' ? 'warning' : 'info')),
                TextColumn::make('servers')->label('For')->state(fn (array $record) => $record['servers'] ? implode(', ', Server::whereIn('id', $record['servers'])->pluck('name')->all()) : ($record['types'] ? ucfirst(implode(', ', $record['types'])) . ' users' : 'Everyone')),
                TextColumn::make('starts')->label('When')->formatStateUsing(fn ($state, array $record) => date('M j, H:i', (int) $state) . ' – ' . (!empty($record['ends']) ? date('M j, H:i', (int) $record['ends']) : 'now'))
                    ->description(fn (array $record) => implode(' · ', array_filter([
                        !empty($record['mode']) ? 'Maintenance mode' : null,
                        !empty($record['remind']) ? 'Reminders ' . implode(', ', array_map(fn ($h) => $h . ' h', $record['remind'])) . ' before' . (!empty($record['reminded']) ? ' (' . count($record['reminded']) . ' done)' : '') : null,
                        !empty($record['schedule']) ? 'From a fixed time' : null,
                    ])) ?: null),
                TextColumn::make('state')->label('')->badge()
                    ->state(fn (array $record) => $record['starts'] > time() ? 'Planned' : (!empty($record['ends']) && $record['ends'] <= time() ? 'Ended' : 'Showing'))
                    ->color(fn (string $state) => $state === 'Showing' ? 'success' : 'gray'),
            ])
            ->recordActions([
                Action::make('end')->label('End now')->icon('ri-stop-circle-line')->requiresConfirmation()
                    ->visible(fn (array $record) => self::canChange() && (empty($record['ends']) || $record['ends'] > time()))
                    ->action(function (array $record) {
                        (new Wizarr([]))->endNotice($record['id']);
                        $this->resetTable();
                    }),
                Action::make('delete')->label('Delete')->icon('ri-delete-bin-line')->color('danger')->requiresConfirmation()
                    ->visible(fn () => self::canChange())
                    ->action(function (array $record) {
                        (new Wizarr([]))->deleteNotice($record['id']);
                        $this->resetTable();
                    }),
            ])
            ->emptyStateHeading('No notices')
            ->emptyStateDescription('Everything is running. "New notice" tells customers about planned maintenance.');
    }
}
