<?php

namespace Paymenter\Extensions\Others\PaywarrSeasons\Admin\Pages;

use App\Models\Extension;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Others\PaywarrSeasons\Admin\EventListPage;
use Paymenter\Extensions\Others\PaywarrSeasons\Events;
use Paymenter\Extensions\Others\PaywarrSeasons\PaywarrSeasons;

/**
 * Paywarr: Mail and offers → Effects: an effect planned for a period (confetti
 * on the front page for the shop's birthday), after which the usual one comes
 * back by itself; and "Preview" of the effect on a date, at a phone's or a
 * computer's width, with an amount.
 */
class SeasonsEffects extends EventListPage
{
    protected static string|\BackedEnum|null $navigationIcon = 'ri-sparkling-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Paywarr: Mail and offers';

    protected static ?int $navigationSort = 1292;

    protected static ?string $navigationLabel = 'Effects';

    protected static ?string $title = 'Effects';

    protected static ?string $slug = 'paywarr-seasons-effects';

    public const WIDTHS = ['390' => 'Phone (390 px)', '820' => 'Tablet (820 px)', '1280' => 'Computer (1280 px)'];

    /** What "Preview" shows: date, effect ('' = that date's), amount ('' = the setting's), width; null: nothing. */
    public ?array $preview = null;

    protected static function kind(): string
    {
        return 'effect';
    }

    protected static function noun(): string
    {
        return 'planned effect';
    }

    public function getSubheading(): ?string
    {
        return 'An effect planned for a period comes before the usual one (Extensions → Paywarr Seasons → Effect), also when that is Off, and can show on other pages. When it ends, the usual effect is back by itself. When periods overlap, the one that started last shows. Visitors can still turn effects off, and those who ask their device for less motion never see them.';
    }

    protected function blank(): array
    {
        return ['effect' => 'newyear', 'pages' => 'home'];
    }

    protected function fields(?array $record): array
    {
        return [
            TextInput::make('name')->label('Name (for you)')->maxLength(80)->placeholder('Our birthday'),
            Select::make('effect')->label('Effect')->options(PaywarrSeasons::EFFECTS)->required(),
            Select::make('pages')->label('Pages')->options(Events::PAGES)->selectablePlaceholder(false),
        ];
    }

    protected function columns(): array
    {
        return [
            TextColumn::make('name')->label('Name')->state(fn (array $record) => ($record['name'] ?? '') ?: '—'),
            TextColumn::make('effect')->label('Effect')->formatStateUsing(fn ($state) => PaywarrSeasons::EFFECTS[$state] ?? $state),
            TextColumn::make('pages')->label('Pages')->formatStateUsing(fn ($state) => Events::PAGES[$state] ?? Events::PAGES['setting'])->default('setting'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            ...parent::getHeaderActions(),
            Action::make('preview')->label('Preview')->icon('ri-eye-line')->color('gray')
                ->fillForm(fn () => $this->preview ?? ['date' => Events::local(time(), 'Y-m-d'), 'effect' => 'date', 'amount' => 'setting', 'width' => '390'])
                ->schema([
                    DatePicker::make('date')->label('Date')->required()->helperText('The effect that date has: a planned one, else the settings.'),
                    Select::make('effect')->label('Effect')->options(['date' => 'The one that date has'] + PaywarrSeasons::EFFECTS)->selectablePlaceholder(false),
                    Select::make('amount')->label('Amount')->options(['setting' => 'As in the settings', 'calm' => 'Calm', 'normal' => 'Normal', 'lots' => 'Lots'])->selectablePlaceholder(false),
                    Select::make('width')->label('Width')->options(self::WIDTHS)->required(),
                ])
                ->modalSubmitActionLabel('Show')
                ->action(function (array $data) {
                    $this->preview = [
                        'date' => substr((string) $data['date'], 0, 10),
                        'effect' => array_key_exists((string) ($data['effect'] ?? ''), PaywarrSeasons::EFFECTS) ? (string) $data['effect'] : 'date',
                        'amount' => in_array($data['amount'] ?? '', ['calm', 'normal', 'lots'], true) ? (string) $data['amount'] : 'setting',
                        'width' => array_key_exists((string) $data['width'], self::WIDTHS) ? (string) $data['width'] : '390',
                    ];
                }),
            Action::make('hide')->label('Hide preview')->icon('ri-close-line')->color('gray')->link()
                ->visible(fn () => $this->preview !== null)
                ->action(fn () => $this->preview = null),
        ];
    }

    protected function above(): array
    {
        return [
            Section::make(fn () => 'Preview')
                ->visible(fn () => $this->preview !== null)
                ->schema([Html::make(fn () => new HtmlString($this->previewHtml()))]),
        ];
    }

    private function previewHtml(): string
    {
        $p = (array) $this->preview;
        $extension = Extension::where('extension', 'PaywarrSeasons')->first();
        $src = route('paywarr-seasons.preview', array_filter(['date' => $p['date'] ?? '', 'effect' => $p['effect'] ?? '', 'amount' => $p['amount'] ?? ''], fn ($v) => !in_array($v, ['', 'date', 'setting'], true)));
        $width = (int) ($p['width'] ?? 390);
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

        return ($extension && !$extension->enabled ? '<p style="margin-bottom:.6rem">Paywarr Seasons is turned off in Extensions, so customers see nothing now.</p>' : '')
            . '<p style="margin-bottom:.6rem;opacity:.8">' . $e(self::WIDTHS[(string) $width] ?? $width . ' px') . '. Shown here even when your device asks for less motion or you turned effects off; customers with those choices never see it.</p>'
            . '<div style="overflow-x:auto"><iframe title="Effect preview" src="' . $e($src) . '" style="width:' . $width . 'px;max-width:none;height:560px;border:1px solid rgba(127,127,127,.35);border-radius:14px;background:#12101c" loading="lazy"></iframe></div>';
    }
}
