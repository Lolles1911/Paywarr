<?php

namespace Paymenter\Extensions\Others\PaywarrSeasons;

/** A door that cannot be opened; the reason as a short code (see ChristmasCalendar::refusal()). */
class CalendarRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
