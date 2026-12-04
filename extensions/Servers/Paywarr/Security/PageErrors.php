<?php

namespace Paymenter\Extensions\Servers\Wizarr\Security;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Throwable;

/**
 * Remembers the pages that answered 500 in the last day (method, route, the
 * kind of error), so Paywarr can warn on Discord and under Paywarr → Checks
 * when the shop is failing (Wizarr::reportPageErrors()). Before 2.13.0 a shop
 * that answered 500 everywhere was only noticed when someone looked.
 *
 * Nothing secret is kept: the route's pattern instead of the address
 * (reset-password/{token}, not the token), no query strings, no database
 * details, and values after key/token/secret/password are masked. The full
 * error stays in Paymenter's log only.
 */
class PageErrors
{
    public const KEEP_SECONDS = 86400;

    private const CACHE_KEY = 'paywarr:page-errors';

    private const MAX_KEPT = 50;

    private static bool $registered = false;

    /** The error reported while the current request was handled. */
    private static ?string $reported = null;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        try {
            $handler = app(ExceptionHandler::class);
            if (method_exists($handler, 'reportable')) {
                // Only notes it; Laravel still logs it as before.
                $handler->reportable(function (Throwable $e) {
                    self::$reported = self::describe($e);
                });
            }
            Event::listen(RequestHandled::class, fn (RequestHandled $event) => self::handled($event->request, $event->response));
        } catch (Throwable) {
            // Never in the way of the shop.
        }
    }

    public static function handled($request, $response): void
    {
        try {
            if ((int) $response->getStatusCode() === 500) {
                $route = $request->route();
                $path = is_object($route) && method_exists($route, 'uri') ? (string) $route->uri() : self::maskPath((string) $request->path());
                self::record(strtoupper((string) $request->method()), '/' . ltrim($path, '/'), self::$reported ?? 'No error was reported');
            }
        } catch (Throwable) {
            // A cache that can't be written: nothing to remember.
        } finally {
            self::$reported = null;
        }
    }

    public static function record(string $method, string $path, string $error, ?int $now = null): void
    {
        $now ??= time();
        $kept = self::recent(self::KEEP_SECONDS, $now);
        $kept[] = ['at' => $now, 'method' => mb_substr($method, 0, 10), 'path' => mb_substr($path, 0, 120), 'error' => mb_substr($error, 0, 240)];
        Cache::put(self::CACHE_KEY, array_slice($kept, -self::MAX_KEPT), self::KEEP_SECONDS);
    }

    /**
     * The pages that answered 500 in the last $seconds, oldest first.
     *
     * @return array<int, array{at: int, method: string, path: string, error: string}>
     */
    public static function recent(int $seconds, ?int $now = null): array
    {
        $now ??= time();
        try {
            $kept = Cache::get(self::CACHE_KEY, []);
        } catch (Throwable) {
            return [];
        }

        return array_values(array_filter(is_array($kept) ? $kept : [], fn ($e) => is_array($e) && (int) ($e['at'] ?? 0) > $now - $seconds));
    }

    /** "ErrorClass: message", without anything secret. */
    public static function describe(Throwable $e): string
    {
        $class = (new \ReflectionClass($e))->getShortName();
        if ($e instanceof \PDOException || is_a($e, 'Illuminate\Database\QueryException')) {
            return $class . ': a database error (the details are in the log)';
        }
        $message = trim((string) preg_replace('/\s+/', ' ', $e->getMessage()));
        // user:password@ in addresses, query strings, and values after secret-sounding names.
        $message = (string) preg_replace('#//[^/\s@]+@#', '//***@', $message);
        $message = (string) preg_replace('#(https?://[^\s?"\']+)\?[^\s"\']*#i', '$1?***', $message);
        $message = (string) preg_replace('/((?:api[_-]?key|key|token|secret|password|passwd|authorization|bearer|cookie|signature)\w*["\']?\s*[:=]?\s*)("[^"]*"|\'[^\']*\'|[^\s,;)]+)/i', '$1***', $message);
        if (mb_strlen($message) > 200) {
            $message = mb_substr($message, 0, 197) . '...';
        }

        return $class . ($message !== '' ? ': ' . $message : '');
    }

    /** A path without a route: long segments (codes, tokens) are hidden. */
    private static function maskPath(string $path): string
    {
        return implode('/', array_map(fn ($part) => mb_strlen($part) >= 16 ? '***' : $part, explode('/', $path)));
    }
}
