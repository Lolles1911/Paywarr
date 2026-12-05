<?php

// Opens door IT_DOOR for customer IT_USER on December 10 of this year, at the moment IT_AT
// (so several of these start at once). IT_FAIL: saving the door's record fails.
use App\Models\Property;
use App\Models\User;
use Paymenter\Extensions\Others\PaywarrSeasons\CalendarRefused;
use Paymenter\Extensions\Others\PaywarrSeasons\ChristmasCalendar;
use Paymenter\Extensions\Others\PaywarrSeasons\PaywarrSeasons;

$user = User::findOrFail((int) getenv('IT_USER'));
if (getenv('IT_FAIL')) {
    Property::saving(function ($property) {
        if (str_starts_with((string) $property->key, ChristmasCalendar::OPENED_KEY . '2')) {
            throw new RuntimeException('Failing on purpose between the gift and the record.');
        }
    });
}
if ((float) getenv('IT_AT') > 0) {
    time_sleep_until((float) getenv('IT_AT'));
}
try {
    ChristmasCalendar::open($user, (int) getenv('IT_DOOR'), new DateTimeImmutable(date('Y') . '-12-10 12:00', PaywarrSeasons::zone()));
    echo "opened\n";
} catch (CalendarRefused $e) {
    echo 'refused:' . $e->reason . "\n";
} catch (Throwable $e) {
    echo 'error:' . class_basename($e) . "\n";
}
