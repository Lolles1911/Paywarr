<?php

namespace Paymenter\Extensions\Servers\Wizarr\Admin\Pages;

use App\Exceptions\DisplayException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Wizarr\Wizarr;
use Throwable;

class PaywarrMediaOperations extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'ri-hard-drive-3-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Paywarr: Operations';

    protected static ?int $navigationSort = 308;

    protected static ?string $navigationLabel = 'Media operations';

    protected static ?string $title = 'Media operations';

    protected static ?string $slug = 'paywarr-media-operations';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return (bool) ($user?->hasPermission('admin.servers.viewAny') || $user?->hasPermission('admin.servers.view'));
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->editArrAction('profile', 'Edit quality profile', TextInput::make('value')
                ->label('New minimum custom format score')->integer()->minValue(-100000)->maxValue(100000)),
            $this->editArrAction('format', 'Edit custom format', Select::make('value')
                ->label('Use the format in file names')->options(['yes' => 'Include', 'no' => 'Omit'])),
        ];
    }

    private function editArrAction(string $type, string $label, Select|TextInput $field): Action
    {
        $extension = new Wizarr([]);
        return Action::make('editArr' . ucfirst($type))->label($label)->icon('ri-pencil-line')
            ->visible(fn () => (bool) Auth::user()?->hasPermission('admin.servers.update') && $extension->arrConnectionNames() !== [])
            ->modalDescription('Changes affect future downloads on the selected server. Leave fields blank to keep their current values.')
            ->schema([
                Select::make('provider')->label('Connection')->options(fn () => $extension->arrConnectionNames())->required()->live()
                    ->afterStateUpdated(fn (Set $set) => $set('record', null)),
                Select::make('record')->label($type === 'profile' ? 'Quality profile' : 'Custom format')
                    ->options(fn (Get $get) => $extension->arrConfigurationOptions((string) $get('provider'), $type))
                    ->disabled(fn (Get $get) => !$get('provider'))->required()->searchable(),
                TextInput::make('name')->label('New name')->maxLength(100),
                $field,
            ])
            ->action(function (array $data) use ($extension, $type): void {
                $user = Auth::user();
                abort_unless($user?->hasPermission('admin.servers.update'), 403);
                $changes = [];
                if (($name = trim((string) ($data['name'] ?? ''))) !== '') {
                    $changes['name'] = $name;
                }
                if (($value = $data['value'] ?? null) !== null && $value !== '') {
                    if ($type === 'profile') {
                        $changes['minFormatScore'] = (int) $value;
                    } else {
                        $changes['includeCustomFormatWhenRenaming'] = $value === 'yes';
                    }
                }
                try {
                    $changed = $extension->updateArrConfiguration((string) $data['provider'], $type, (int) $data['record'], $changes, (int) $user->id);
                    Notification::make()->title($changed ? 'Configuration updated' : 'No changes to save')->success()->send();
                } catch (DisplayException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();
                } catch (Throwable $e) {
                    Notification::make()->title('The configuration could not be saved')
                        ->body('Check the connection and the allowed score range in Sonarr or Radarr.')->danger()->send();
                }
            });
    }

    public function content(Schema $schema): Schema
    {
        $sources = (new Wizarr([]))->arrOperations();
        if (!$sources) {
            return $schema->components([Section::make('Connect Sonarr or Radarr')
                ->description('Add the server URL and API key under Paywarr → Settings → Connections.')]);
        }

        $sections = [];
        foreach ($sources as $provider => $source) {
            $entries = [];
            $error = implode(' ', $source['errors']);
            if ($error !== '') {
                $entries[] = TextEntry::make($provider . 'Errors')->label('Connection')->state($error);
            }

            $queue = [];
            foreach ($source['queue'] as $i => $item) {
                $queue[] = TextEntry::make($provider . 'Queue' . $i)
                    ->label($item['reason'])->state($item['title'])->helperText($item['detail']);
            }
            if ($queue || !in_array('Download queue unavailable.', $source['errors'], true)) {
                $description = $source['total'] > 100 ? 'Checked the first 100 queue records.' : null;
                $entries[] = Section::make('Download queue')->description($description)->compact()->schema($queue ?: [
                    TextEntry::make($provider . 'NoIssues')->hiddenLabel()->state('No queue issues reported.'),
                ]);
            }

            $disks = [];
            foreach ($source['disks'] as $path => $disk) {
                $forecast = match ($disk['days']) {
                    0 => 'Full',
                    null => 'No reliable estimate yet',
                    default => 'About ' . $disk['days'] . ' days until full at the current rate',
                };
                $disks[] = TextEntry::make($provider . 'Disk' . hash('sha256', $path))
                    ->label($disk['label'] !== '' ? $disk['label'] . ' · ' . $path : $path)
                    ->state(self::diskBytes($disk['free']) . ' free of ' . self::diskBytes($disk['total']))->helperText($forecast);
            }
            if ($disks) {
                $entries[] = Section::make('Storage')->description('Capacity estimates use daily disk measurements.')
                    ->compact()->schema($disks);
            }

            $sections[] = Section::make($provider)->schema($entries);
        }

        return $schema->components($sections);
    }

    private static function diskBytes(int $bytes): string
    {
        return $bytes >= 1000000000000
            ? number_format($bytes / 1000000000000, 2) . ' TB'
            : number_format($bytes / 1000000000, 2) . ' GB';
    }
}
