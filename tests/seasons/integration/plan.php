<?php

// Plans per year: the plan from before plans per year carries on, next year's is made ready
// without touching this year's, and a year without its own plan uses the newest earlier one.
use App\Models\Property;
use Paymenter\Extensions\Others\PaywarrSeasons\ChristmasCalendar;

$year = (int) ChristmasCalendar::now()->format('Y');
$door = fn (int $y, int $d) => ChristmasCalendar::plan($y)[$d]['text'];
Property::updateOrCreate(['model_type' => 'paywarr-seasons', 'model_id' => 0, 'key' => ChristmasCalendar::PLAN_KEY],
    ['name' => 'old plan', 'value' => json_encode([3 => ['type' => 'note', 'amount' => 0, 'text' => 'Before plans per year']])]);
$checks = ['old plan kept' => $door($year, 3) === 'Before plans per year'];
ChristmasCalendar::saveDoor(3, ['type' => 'note', 'amount' => 0, 'text' => 'Next year'], $year + 1);
$checks['next year saved'] = $door($year + 1, 3) === 'Next year';
$checks['this year untouched'] = $door($year, 3) === 'Before plans per year';
$checks['carried on'] = $door($year + 2, 3) === 'Next year';
ChristmasCalendar::copyPlan($year + 1, $year);
$checks['copied'] = $door($year, 3) === 'Next year' && $door($year, 1) === ChristmasCalendar::plan($year + 1)[1]['text'];
ChristmasCalendar::useReadyPlan($year);
$checks['ready again'] = $door($year, 3) !== 'Next year' && $door($year + 1, 3) === 'Next year';
Property::where('model_type', 'paywarr-seasons')->where('key', 'like', ChristmasCalendar::PLAN_KEY . '%')->delete();
echo json_encode(array_keys(array_filter($checks, fn ($ok) => !$ok))), "\n";
