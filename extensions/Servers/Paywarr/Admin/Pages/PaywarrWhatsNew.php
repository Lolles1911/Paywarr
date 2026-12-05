<?php

namespace Paymenter\Extensions\Servers\Wizarr\Admin\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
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
use Paymenter\Extensions\Servers\Wizarr\Wizarr;

/**
 * Paywarr → What's new: news for customers (a new app guide, a new server, a
 * change). Customers read them on /paywarr/whats-new; what came since their
 * last visit is marked new, and the dashboard says how much.
 */
class PaywarrWhatsNew extends Page implements HasTable
{
    use \Paymenter\Extensions\Servers\Wizarr\Admin\InPaywarrMenu;

    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-newspaper-line';

    protected static ?string $navigationLabel = 'What\'s new';

    protected static ?string $title = 'What\'s new';

    protected static ?string $slug = 'paywarr-whats-new';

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
        return 'News for customers, newest first, on /paywarr/whats-new and under "My …" in the menu. What came since a customer last looked is marked new, and their dashboard says how much. News published later waits until its time (and shows within 5 minutes of it). Unlike an event card, news stays to be found again.';
    }

    private function fields(): array
    {
        return [
            TextInput::make('title')->label('Title')->required()->maxLength(120)->placeholder('New guide: watching on Apple TV'),
            Textarea::make('text')->label('Text (optional)')->rows(5)->maxLength(2000)->helperText('Plain text. An empty line starts a new paragraph.'),
            TextInput::make('link')->label('Link (optional)')->maxLength(500)->placeholder('/paywarr/help or https://…')
                ->rule(fn () => function (string $attribute, $value, \Closure $fail) {
                    if (trim((string) $value) !== '' && Wizarr::newsLink((string) $value) === '') {
                        $fail('Use https://… or a path starting with /.');
                    }
                }),
            TextInput::make('link_text')->label('Link text (optional)')->maxLength(40)->placeholder('Read more'),
            DateTimePicker::make('published')->label('Published')->seconds(false)->required()->helperText('Customers see it from then on.'),
        ];
    }

    private function save(array $data, ?string $id): void
    {
        abort_unless(self::canEdit(), 403);
        $item = Wizarr::saveNews($data, $id);
        Notification::make()->title($item['published'] > time() ? 'Saved: customers see it from ' . date('M j, H:i', $item['published']) : 'Saved: customers see it now')->success()->send();
        $this->resetTable();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('new')->label('New news')->icon('ri-add-line')->visible(fn () => self::canEdit())
                ->fillForm(fn () => ['published' => date('Y-m-d H:i')])
                ->schema(fn () => $this->fields())
                ->modalSubmitActionLabel('Save')
                ->action(fn (array $data) => $this->save($data, null)),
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
                $rows = [];
                foreach (Wizarr::whatsNew() as $item) {
                    $rows[(string) $item['id']] = $item;
                }

                return $rows;
            })
            ->paginated(false)
            ->columns([
                TextColumn::make('title')->label('News')->description(fn (array $record) => mb_strimwidth((string) ($record['text'] ?? ''), 0, 120, '…'))->wrap(),
                TextColumn::make('link')->label('Link')->placeholder('–'),
                TextColumn::make('published')->label('Published')
                    ->formatStateUsing(fn ($state) => date('M j, Y H:i', (int) $state))
                    ->badge()->color(fn ($state) => (int) $state > time() ? 'info' : 'success'),
            ])
            ->recordActions([
                Action::make('edit')->label('Edit')->icon('ri-pencil-line')->visible(fn () => self::canEdit())
                    ->fillForm(fn (array $record) => ['published' => date('Y-m-d H:i', (int) $record['published'])] + array_diff_key($record, ['id' => 1, 'published' => 1]))
                    ->schema(fn () => $this->fields())
                    ->modalSubmitActionLabel('Save')
                    ->action(fn (array $data, array $record) => $this->save($data, (string) $record['id'])),
                Action::make('delete')->label('Delete')->icon('ri-delete-bin-line')->color('danger')->requiresConfirmation()
                    ->modalDescription('It is gone from the customers\' page at once.')
                    ->visible(fn () => self::canEdit())
                    ->action(function (array $record) {
                        abort_unless(self::canEdit(), 403);
                        Wizarr::deleteNews((string) $record['id']);
                        Notification::make()->title('Deleted')->success()->send();
                        $this->resetTable();
                    }),
            ])
            ->emptyStateHeading('No news yet')
            ->emptyStateDescription('"New news" at the top writes one, e.g. a new guide or a new server.');
    }
}
