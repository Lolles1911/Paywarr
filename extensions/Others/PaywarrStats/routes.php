<?php

use Illuminate\Support\Facades\Route;
use Paymenter\Extensions\Others\PaywarrStats\PaywarrStats;

// Loaded from PaywarrStats::boot(). The customer's own statistics.
Route::middleware(['web', 'auth'])->get('/stats', [PaywarrStats::class, 'page'])->name('extensions.paywarr-stats');

// "See all": the customer's own plays, with search, filters and pages.
Route::middleware(['web', 'auth', 'throttle:60,1,paywarr-stats-history'])->get('/stats/history', [PaywarrStats::class, 'historyPage'])->name('extensions.paywarr-stats.history');

// "Check my playback": how the customer's own streams play right now (read fresh, so rate limited).
Route::middleware(['web', 'auth', 'throttle:20,1,paywarr-stats-playback'])->get('/stats/playback', [PaywarrStats::class, 'playbackPage'])->name('extensions.paywarr-stats.playback');

// A poster from the customer's own "Recently watched", fetched from Tracearr
// (which may only be reachable inside your network). By number, never by URL.
Route::middleware(['web', 'auth', 'throttle:120,1,paywarr-stats-poster'])->get('/stats/poster/{number}', [PaywarrStats::class, 'poster'])
    ->whereNumber('number')
    ->name('extensions.paywarr-stats.poster');

// The administrators' overview (PaywarrStats::isAdmin() checks "View viewing data" and "View Services").
Route::middleware(['web', 'auth'])->get('/stats/admin', [PaywarrStats::class, 'adminPage'])->name('extensions.paywarr-stats.admin');
Route::middleware(['web', 'auth', 'throttle:240,1,paywarr-stats-admin-poster'])->get('/stats/admin/poster/{number}', [PaywarrStats::class, 'adminPoster'])
    ->whereNumber('number')
    ->name('extensions.paywarr-stats.admin.poster');
