<?php

namespace Paymenter\Extensions\Servers\Wizarr\Concerns;

use App\Exceptions\DisplayException;
use App\Helpers\ExtensionHelper;
use App\Models\Service;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Wizarr\ArrClient;
use Throwable;

trait DirectRequests
{
    private const DIRECT_REQUEST_PREFIX = 'paywarr_arr:';

    public function usesDirectRequests(array $settings): bool
    {
        return ($this->isOwn() || $this->isSilo()) && $this->truthy($settings['direct_arr_requests'] ?? false);
    }

    private function directRequestPlan(array $settings, array $properties): ?array
    {
        $plan = $this->seerrPlan($settings, $properties);
        if ($plan === null) {
            return null;
        }

        return $this->withExtraRequests(['limit' => $plan['limit'] ?? 5, 'days' => $plan['days'] ?? 7], $properties);
    }

    private function directArr(string $type): ?array
    {
        $provider = $type === 'movie' ? 'radarr' : 'sonarr';
        $url = rtrim(trim((string) $this->config($provider . '_url')), '/');
        $key = trim((string) $this->config($provider . '_api_key'));
        $root = trim((string) $this->config('radarr_request_root'));
        $profile = (int) $this->config('radarr_request_profile');
        if ($url === '' || $key === '' || ($type === 'movie' && ($root === '' || $profile <= 0))) {
            return null;
        }

        return ['client' => new ArrClient($url, $key, 10), 'server' => hash('sha256', $url), 'root' => $root, 'profile' => $profile];
    }

    private function directRequestSources($user): array
    {
        if (!$user || (!$this->directArr('movie') && !$this->directArr('episode'))) {
            return [];
        }

        $sources = [];
        foreach (Service::where('user_id', $user->id)->where('status', 'active')->with(['product.server', 'product.settings', 'properties', 'configs.configOption', 'configs.configValue'])->get() as $service) {
            if ($service->product?->server?->extension !== 'Wizarr') {
                continue;
            }
            $ext = $this->forServiceServer($service);
            $settings = ExtensionHelper::settingsToArray($service->product->settings);
            if ($ext->usesDirectRequests($settings) && !$ext->isTopUp($settings)
                && ($plan = $ext->directRequestPlan($settings, ExtensionHelper::getServiceProperties($service))) !== null) {
                $sources[(int) $service->id] = ['service' => $service, 'ext' => $ext, 'plan' => $plan];
            }
        }

        return $sources;
    }

    private function directRecords(array $properties, int $user): array
    {
        $records = [];
        foreach ($properties as $key => $value) {
            if (!str_starts_with((string) $key, self::DIRECT_REQUEST_PREFIX) || !is_string($value)) {
                continue;
            }
            $record = json_decode($value, true);
            if (is_array($record) && (int) ($record['user'] ?? 0) === $user) {
                $records[$key] = $record;
            }
        }
        uasort($records, fn ($a, $b) => $b['created'] <=> $a['created']);

        return $records;
    }

    private function directCredits(array $records, array $plan, string $type, int $now): ?int
    {
        if ($plan['limit'] === 0) {
            return null;
        }
        $start = $now - 86400 * $plan['days'];
        $spent = count(array_filter($records, fn ($row) => $row['type'] === $type && $row['state'] !== 'returned' && $row['created'] > $start));

        return max(0, $plan['limit'] - $spent);
    }

    private function saveDirectRequest(Service $service, string $key, array $record): void
    {
        $this->setProperty($service, $key, 'Direct request', json_encode($record, JSON_THROW_ON_ERROR));
    }

    /** Read availability before retrying a potentially successful write. */
    private function refreshDirectRequest(Service $service, string $key, array $record, array $arr, int $now): void
    {
        $client = $arr['client'];
        $movie = $record['type'] === 'movie';
        $item = $movie ? $client->movie($record['id']) : $client->episode($record['id']);
        if (!$movie && $item !== null && ((int) $item['seriesId'] !== $record['series']
            || (int) $item['seasonNumber'] !== $record['season'] || (int) $item['episodeNumber'] !== $record['episode'])) {
            $item = null;
        }

        $due = $record['due'];
        if ($due !== null && $item !== null) {
            $release = $this->directRelease($record['type'], $item);
            $record['due'] = max($due, $release + $record['wait_days'] * 86400);
        }

        if (!empty($item['hasFile'])) {
            $record['state'] = 'imported';
        } elseif ($record['due'] !== null && $record['due'] <= $now) {
            $record['state'] = 'returned';
        } elseif ($record['state'] === 'queued') {
            if ($movie) {
                $client->requestMovie($record['id'], $item, $arr['root'], $arr['profile']);
            } elseif ($item !== null) {
                $client->requestEpisode($item);
            } else {
                $record['state'] = 'returned';
                $this->saveDirectRequest($service, $key, $record);

                return;
            }
            $record['state'] = 'requested';
        } elseif ($due === $record['due']) {
            return;
        }

        $this->saveDirectRequest($service, $key, $record);
    }

    private function reconcileDirectRequests(Service $service, array $settings, array $properties): void
    {
        if ($service->status !== 'active' || $this->directRequestPlan($settings, $properties) === null
            || $this->directRecords($properties, (int) $service->user_id) === []) {
            return;
        }

        Cache::lock('paywarr:arr:' . $service->id, 75)->get(function () use ($service) {
            $service->refresh();
            $settings = ExtensionHelper::settingsToArray($service->product?->settings ?? []);
            $properties = ExtensionHelper::getServiceProperties($service);
            if ($service->status !== 'active' || !$this->usesDirectRequests($settings) || $this->directRequestPlan($settings, $properties) === null) {
                return;
            }
            $records = $this->directRecords($properties, (int) $service->user_id);
            $stopAt = microtime(true) + 25;
            $failedProviders = [];
            foreach (array_reverse($records, true) as $key => $record) {
                if (microtime(true) >= $stopAt) {
                    break;
                }
                if (!in_array($record['state'], ['queued', 'requested'], true)
                    || isset($failedProviders[$record['type']]) || !($arr = $this->directArr($record['type']))
                    || $record['server'] !== $arr['server']) {
                    continue;
                }
                try {
                    $this->refreshDirectRequest($service, $key, $record, $arr, time());
                } catch (Throwable $e) {
                    $failedProviders[$record['type']] = true;
                    Log::warning('Paywarr could not check a direct request for service ' . $service->id . '.', ['error' => $e->getMessage()]);
                }
            }
        });
    }

    public function directRequestsPage()
    {
        $user = Auth::user();
        $sources = $this->directRequestSources($user);
        abort_unless($sources !== [], 404);
        $number = static fn ($value) => is_scalar($value) && ctype_digit((string) $value) ? (int) $value : 0;
        $serviceId = $number(request()->query('service')) ?: array_key_first($sources);
        $source = $sources[$serviceId] ?? null;
        abort_unless($source !== null, 404);
        $ext = $source['ext'];
        $providers = array_filter(['movie' => $ext->directArr('movie'), 'episode' => $ext->directArr('episode')]);
        $type = request()->query('type');
        $type = is_string($type) && isset($providers[$type]) ? $type : array_key_first($providers);
        $client = $providers[$type]['client'];
        $view = request()->query('view') === 'mine' ? 'mine' : 'browse';
        $input = request()->query('q');
        $query = is_string($input) ? trim(mb_substr($input, 0, 100)) : '';
        $series = $type === 'episode' ? $number(request()->query('series')) : 0;
        $records = $ext->directRecords(ExtensionHelper::getServiceProperties($source['service']), (int) $user->id);
        $quota = $ext->directCredits($records, $source['plan'], $type, time());
        $pending = [];
        foreach ($records as $row) {
            if ($row['type'] === $type && $row['server'] === $providers[$type]['server'] && in_array($row['state'], ['queued', 'requested'], true)) {
                $pending[$row['series'] . ':' . $row['id']] = true;
            }
        }

        $results = [];
        $error = session('direct_error');
        try {
            if ($view === 'browse') {
                if ($series > 0 && $client->monitoredSeries($series)) {
                    $results = array_values(array_filter($client->episodes($series), fn (array $episode) => empty($episode['hasFile']) && (int) $episode['seasonNumber'] > 0));
                } elseif (mb_strlen($query) >= 2) {
                    $results = array_slice($type === 'movie' ? $client->movies($query) : $client->series($query), 0, 24);
                }
            }
        } catch (Throwable $e) {
            Log::warning('Paywarr could not load direct Requests.', ['error' => $e->getMessage()]);
            $error = self::t('Requests are temporarily unavailable. Try again in a moment.');
        }

        $topUpUrl = trim((string) $ext->config('more_requests_url'));
        if ($quota !== 0 || !preg_match('#^https?://#i', $topUpUrl) || !filter_var($topUpUrl, FILTER_VALIDATE_URL)) {
            $topUpUrl = '';
        }

        $history = $this->requestHistory(array_slice($records, 0, 100), request()->query('status'));

        return view('layouts.app', [
            'title' => self::t('Requests'),
            'slot' => new HtmlString(view('wizarr::client.direct-requests', [
                'sources' => $sources, 'serviceId' => $serviceId, 'types' => array_keys($providers),
                'type' => $type, 'query' => $query, 'series' => $series, 'results' => $results,
                'quota' => $quota, 'days' => $source['plan']['days'], 'view' => $view, 'pending' => $pending,
                'history' => $history, 'error' => $error, 'notice' => session('direct_notice'),
                'otherRequests' => $this->librarySources($user, null, true) !== [], 'css' => $this->requestsCss() . $this->requestWorkspaceCss(),
                'topUpUrl' => $topUpUrl,
            ])->render()),
        ]);
    }

    public function directRequestsSubmit()
    {
        $input = request()->validate([
            'service' => 'required|integer|min:1',
            'type' => 'required|in:movie,episode',
            'item' => 'required|integer|min:1',
            'series' => 'required_if:type,episode|nullable|integer|min:1',
            'q' => 'nullable|string|max:100',
        ]);
        $source = $this->directRequestSources(Auth::user())[(int) $input['service']] ?? null;
        abort_unless($source !== null, 404);
        $service = $source['service'];
        $ext = $source['ext'];
        $type = $input['type'];
        $arr = $ext->directArr($type);
        abort_unless($arr !== null, 404);
        $user = Auth::user();
        $id = (int) $input['item'];
        $series = $type === 'episode' ? (int) $input['series'] : 0;
        $back = redirect()->route('extensions.wizarr.requests.direct', [
            'service' => $service->id, 'type' => $type, 'series' => $series ?: null, 'q' => $input['q'] ?? null,
        ]);
        try {
            $notice = Cache::lock('paywarr:arr:' . $service->id, 75)->get(function () use ($service, $ext, $user, $id, $series, $type, $arr) {
                $service->refresh();
                $settings = ExtensionHelper::settingsToArray($service->product->settings);
                $properties = ExtensionHelper::getServiceProperties($service);
                $plan = $ext->directRequestPlan($settings, $properties);
                if ($service->status !== 'active' || (int) $service->user_id !== (int) $user->id || !$ext->usesDirectRequests($settings) || $plan === null) {
                    throw new DisplayException(self::t('This subscription no longer has access to Requests.'));
                }

                return $ext->placeDirectRequest($service, $properties, $plan, $arr, $type, $id, $series);
            });
            if ($notice === false) {
                return $back->with('direct_error', self::t('Another request is being processed. Try again in a moment.'));
            }
            $user->properties()->updateOrCreate(['key' => 'paywarr_first_request'], ['name' => 'Made a request', 'value' => (string) time()]);

            return $back->with('direct_notice', $notice);
        } catch (DisplayException $e) {
            return $back->with('direct_error', $e->getMessage());
        } catch (Throwable $e) {
            Log::warning('Paywarr could not submit a direct request for service ' . $service->id . '.', ['error' => $e->getMessage()]);

            return $back->with('direct_error', self::t('Requests are temporarily unavailable. Try again in a moment.'));
        }
    }

    private function placeDirectRequest(Service $service, array $properties, array $plan, array $arr, string $type, int $id, int $series): string
    {
        $now = time();
        $user = (int) $service->user_id;
        $records = $this->directRecords($properties, $user);
        foreach ($records as $record) {
            if ($record['type'] === $type && $record['id'] === $id && $record['server'] === $arr['server']
                && $record['series'] === $series && in_array($record['state'], ['queued', 'requested'], true)) {
                throw new DisplayException(self::t('This is already in My requests.'));
            }
        }
        if ($this->directCredits($records, $plan, $type, $now) === 0) {
            throw new DisplayException(self::t('You have no credits left for this type of request.'));
        }

        $client = $arr['client'];
        $movie = $type === 'movie';
        $item = $movie ? $client->movie($id) : $client->episode($id);
        if ($movie && $item === null) {
            foreach ($client->movies('tmdb:' . $id) as $result) {
                if ((int) ($result['tmdbId'] ?? 0) === $id) {
                    $item = $result;
                    break;
                }
            }
        }
        if ($item === null || (!$movie && ((int) $item['seriesId'] !== $series || (int) $item['seasonNumber'] <= 0
            || !($show = $client->monitoredSeries($series))))) {
            throw new DisplayException(self::t('This title is no longer available to request.'));
        }
        if (!empty($item['hasFile'])) {
            throw new DisplayException(self::t('This title has already been imported.'));
        }

        $days = (int) $this->config('request_refund_days');
        $title = (string) ($item['title'] ?? '');
        $record = [
            'type' => $type, 'id' => $id, 'series' => $series, 'server' => $arr['server'], 'user' => $user,
            'title' => $movie ? $title : $show['title'] . ' · ' . $title,
            'season' => (int) ($item['seasonNumber'] ?? 0), 'episode' => (int) ($item['episodeNumber'] ?? 0),
            'created' => $now, 'state' => 'queued',
            'due' => $plan['limit'] > 0 && $days > 0 && $days < $plan['days'] ? max($now, $this->directRelease($type, $item)) + 86400 * $days : null,
            'wait_days' => $days,
        ];
        $key = self::DIRECT_REQUEST_PREFIX . bin2hex(random_bytes(12));
        $this->saveDirectRequest($service, $key, $record);
        try {
            $this->refreshDirectRequest($service, $key, $record, $arr, $now);
        } catch (Throwable $e) {
            Log::warning('Paywarr queued a direct request for retry for service ' . $service->id . '.', ['error' => $e->getMessage()]);

            return self::t('Request queued. Paywarr will retry automatically.');
        }

        return self::t('Request saved. Follow its status under My requests.');
    }

    private function directRelease(string $type, array $item): int
    {
        $date = $type === 'movie' ? ($item['digitalRelease'] ?? $item['physicalRelease'] ?? '') : ($item['airDateUtc'] ?? '');

        return strtotime((string) $date) ?: 0;
    }
}
