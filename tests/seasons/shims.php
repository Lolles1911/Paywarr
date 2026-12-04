<?php

// The few Paymenter and Laravel classes the extension uses, so it runs without Paymenter.

namespace App\Attributes {
    #[\Attribute(\Attribute::TARGET_CLASS)]
    class ExtensionMeta
    {
        public function __construct(...$args) {}
    }
}

namespace App\Classes\Extension {
    class Extension
    {
        public function __construct(public array $settings = []) {}

        public function config($key)
        {
            return $this->settings[$key] ?? null;
        }
    }
}

namespace Illuminate\Support\Facades {
    class Event
    {
        public static array $listeners = [];

        public static function listen($event, $callback): void
        {
            self::$listeners[$event][] = $callback;
        }
    }
}

namespace {
    $GLOBALS['locale'] = 'en';

    function app()
    {
        return new class {
            public function getLocale()
            {
                return $GLOBALS['locale'];
            }
        };
    }
}
