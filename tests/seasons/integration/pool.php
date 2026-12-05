<?php

// The gift pool, "Shuffle" and a Random door, for customer IT_USER (who opened doors 1, 2, 4 and 9):
// saving who and which gifts keeps the pool, Shuffle leaves opened and greeting-only doors alone,
// and a Random door gives one of the pool's gifts. Everything is put back afterwards.
use App\Models\Property;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Others\PaywarrSeasons\ChristmasCalendar;
use Paymenter\Extensions\Others\PaywarrSeasons\PaywarrSeasons;

$user = User::findOrFail((int) getenv('IT_USER'));
$year = (int) date('Y');
$rulesBefore = Property::where('model_type', 'paywarr-seasons')->where('model_id', 0)->where('key', ChristmasCalendar::RULES_KEY)->value('value');
$ready = ChristmasCalendar::plan($year);
$pool = [['type' => 'days', 'amount' => 2, 'weight' => 50], ['type' => 'code', 'amount' => 30, 'weight' => 50]];
$checks = [];

ChristmasCalendar::savePool($pool);
ChristmasCalendar::saveRules(['trial' => true] + ChristmasCalendar::rules());
$checks['saving who and which gifts keeps the pool'] = ChristmasCalendar::rules()['pool'] === $pool && ChristmasCalendar::rules()['trial'] === true;

$done = ChristmasCalendar::shufflePlan($year, false, true);
$plan = ChristmasCalendar::plan($year);
$checks['opened and greeting-only doors kept'] = $done === ['shuffled' => 17, 'kept' => 7]
    && array_intersect_key($plan, array_flip([1, 2, 3, 4, 8, 9, 15])) === array_intersect_key($ready, array_flip([1, 2, 3, 4, 8, 9, 15]));
$checks['the others drawn from the pool'] = array_values(array_unique(array_map(fn ($d) => in_array($d['type'], ['days', 'code'], true), array_diff_key($plan, array_flip([1, 2, 3, 4, 8, 9, 15]))))) === [true];

$done = ChristmasCalendar::shufflePlan($year, true, false);
$plan = ChristmasCalendar::plan($year);
$checks['Random doors, greetings too'] = $done['shuffled'] === 20 && $plan[10]['type'] === 'random' && $plan[3]['type'] === 'random' && $plan[1] === $ready[1];

DB::beginTransaction();
try {
    ChristmasCalendar::open($user, 10, new DateTimeImmutable($year . '-12-10 12:00', PaywarrSeasons::zone()));
    $got = ChristmasCalendar::opened($user, $year)[10] ?? [];
    $checks['a Random door gives a gift from the pool'] = in_array([$got['type'] ?? '', $got['amount'] ?? 0], [['days', 2], ['code', 30]], true) && !empty($got['surprise']);
} finally {
    DB::rollBack();
}

Property::where('model_type', 'paywarr-seasons')->where('key', 'like', ChristmasCalendar::PLAN_KEY . '%')->delete();
$rulesBefore === null
    ? Property::where('model_type', 'paywarr-seasons')->where('model_id', 0)->where('key', ChristmasCalendar::RULES_KEY)->delete()
    : Property::where('model_type', 'paywarr-seasons')->where('model_id', 0)->where('key', ChristmasCalendar::RULES_KEY)->update(['value' => $rulesBefore]);
$checks['put back'] = !isset(ChristmasCalendar::opened($user, $year)[10]) && ChristmasCalendar::plan($year) === $ready;
echo json_encode(array_keys(array_filter($checks, fn ($ok) => !$ok))), "\n";
