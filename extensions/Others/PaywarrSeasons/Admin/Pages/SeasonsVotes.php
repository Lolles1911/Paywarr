<?php

namespace Paymenter\Extensions\Others\PaywarrSeasons\Admin\Pages;

use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Tables\Columns\TextColumn;
use Paymenter\Extensions\Others\PaywarrSeasons\Admin\EventListPage;
use Paymenter\Extensions\Others\PaywarrSeasons\Events;
use Paymenter\Extensions\Others\PaywarrSeasons\EventStore;

/**
 * Paywarr: Mail and offers → Votes: a question with 2 to 6 answers on the
 * customer's dashboard in its period; each signed-in customer (by default
 * only those with an active subscription) votes once, and the result shows
 * when the vote closes, for the days chosen. Here the votes so far.
 */
class SeasonsVotes extends EventListPage
{
    protected static string|\BackedEnum|null $navigationIcon = 'ri-bar-chart-horizontal-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Paywarr: Mail and offers';

    protected static ?int $navigationSort = 1293;

    protected static ?string $navigationLabel = 'Votes';

    protected static ?string $title = 'Votes';

    protected static ?string $slug = 'paywarr-seasons-votes';

    protected static function kind(): string
    {
        return 'vote';
    }

    protected static function noun(): string
    {
        return 'vote';
    }

    public function getSubheading(): ?string
    {
        return 'A question on the customer\'s dashboard (where the Christmas calendar\'s card is). Each customer votes once; customers see the result when the vote has closed. The answers can\'t be changed once someone has voted.';
    }

    protected function blank(): array
    {
        return ['subscribers' => true, 'results_days' => 14, 'options' => ['', '']];
    }

    protected function changeable(array $record): bool
    {
        return EventStore::counts((string) $record['id']) === [];
    }

    protected function fields(?array $record): array
    {
        $locked = $record !== null && !$this->changeable($record);

        return [
            TextInput::make('question')->label('Question')->required()->maxLength(140)->disabled($locked)->placeholder('Which costume should the waffle wear this winter?'),
            Textarea::make('text')->label('A few words (optional)')->rows(2)->maxLength(400)->disabled($locked),
            Repeater::make('options')->label('Answers')->simple(TextInput::make('option')->required()->maxLength(80))
                ->minItems(2)->maxItems(Events::MAX_OPTIONS)->required()->disabled($locked)
                ->helperText($locked ? 'Someone has voted, so the question and answers stay as they are. The times can change.' : '2 to ' . Events::MAX_OPTIONS . ' answers.'),
            Toggle::make('subscribers')->label('Only customers with an active subscription')->disabled($locked)
                ->helperText('Off: everyone with an account can vote.'),
            TextInput::make('results_days')->label('Days the result shows after it closes')->numeric()->integer()->minValue(0)->maxValue(60)->required()->disabled($locked),
        ];
    }

    protected function columns(): array
    {
        return [
            TextColumn::make('question')->label('Question')->wrap()
                ->description(fn (array $record) => ($record['subscribers'] ?? true) ? 'Customers with a subscription' : 'Everyone with an account'),
            TextColumn::make('options')->label('Votes so far')->state(function (array $record) {
                $result = Events::tally((array) $record['options'], EventStore::counts((string) $record['id']));

                return $result['total'] . ' vote(s): ' . implode(', ', array_map(fn ($row) => $row['option'] . ' ' . $row['votes'] . ' (' . $row['percent'] . '%)', $result['rows']));
            })->wrap(),
        ];
    }
}
