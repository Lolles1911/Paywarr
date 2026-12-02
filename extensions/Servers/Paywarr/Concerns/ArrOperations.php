<?php

namespace Paymenter\Extensions\Servers\Wizarr\Concerns;

use App\Exceptions\DisplayException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\Wizarr\ArrClient;
use Throwable;

trait ArrOperations
{
    private function arrOperationsSources(): array
    {
        $sources = [];
        foreach (['sonarr', 'radarr'] as $name) {
            $connection = $this->anyServer($name . '_url');
            $url = trim((string) $connection->config($name . '_url'));
            $key = trim((string) $connection->config($name . '_api_key'));
            if ($url !== '' && $key !== '') {
                $sources[$name] = ['client' => new ArrClient($url, $key, 5), 'id' => hash('sha256', rtrim($url, '/'))];
            }
        }

        return $sources;
    }

    public function arrConnectionNames(): array
    {
        $names = array_keys($this->arrOperationsSources());

        return array_combine($names, array_map('ucfirst', $names));
    }

    public function arrConfigurationOptions(string $provider, string $type): array
    {
        $client = $this->arrOperationsSources()[$provider]['client'] ?? null;
        if (!$client) {
            return [];
        }
        try {
            $options = [];
            foreach ($client->configuration($type) as $item) {
                if (!is_array($item) || !is_int($item['id'] ?? null) || !is_string($item['name'] ?? null)) {
                    continue;
                }
                $setting = $type === 'profile'
                    ? 'Minimum score ' . ($item['minFormatScore'] ?? 'unknown')
                    : (empty($item['includeCustomFormatWhenRenaming']) ? 'Omitted from file names' : 'Included in file names');
                $options[$item['id']] = $item['name'] . ' · ' . $setting;
            }

            return $options;
        } catch (Throwable $e) {
            return [];
        }
    }

    public function updateArrConfiguration(string $provider, string $type, int $record, array $changes, int $actor): bool
    {
        $client = $this->arrOperationsSources()[$provider]['client'] ?? null;
        if (!$client || $record < 1 || !in_array($type, ['profile', 'format'], true)) {
            throw new DisplayException('Choose an existing Arr configuration.');
        }
        if (isset($changes['name']) && (!is_string($changes['name']) || trim($changes['name']) === '' || mb_strlen($changes['name']) > 100)) {
            throw new DisplayException('Enter a name between 1 and 100 characters.');
        }
        if (isset($changes['minFormatScore']) && (!is_int($changes['minFormatScore']) || abs($changes['minFormatScore']) > 100000)) {
            throw new DisplayException('Enter a minimum score between −100000 and 100000.');
        }
        if (isset($changes['includeCustomFormatWhenRenaming']) && !is_bool($changes['includeCustomFormatWhenRenaming'])) {
            throw new DisplayException('Choose whether to use the format in file names.');
        }

        return Cache::lock('paywarr:arr-configuration:' . $provider . ':' . $type . ':' . $record, 30)
            ->block(5, function () use ($client, $provider, $type, $record, $changes, $actor): bool {
                $diff = $client->updateConfiguration($type, $record, $changes);
                if (!$diff) {
                    return false;
                }
                Log::info('Paywarr: Arr configuration updated', [
                    'provider' => $provider, 'type' => $type, 'record' => $record, 'user_id' => $actor, ...$diff,
                ]);

                return true;
            });
    }

    public function arrOperations(): array
    {
        $operations = [];
        foreach ($this->arrOperationsSources() as $name => ['client' => $client, 'id' => $id]) {
            $source = Cache::remember('paywarr:arr-operations:' . $name . ':' . $id, 60, function () use ($client): array {
                $result = ['queue' => [], 'total' => 0, 'disks' => [], 'errors' => []];
                try {
                    $queue = $client->queue();
                    $result['queue'] = $queue['records'];
                    $result['total'] = $queue['total'];
                } catch (Throwable $e) {
                    $result['errors'][] = 'Download queue unavailable.';
                }
                try {
                    $result['disks'] = self::arrDisks($client->diskSpace());
                } catch (Throwable $e) {
                    $result['errors'][] = 'Disk space unavailable.';
                }

                return $result;
            });
            $observations = self::storeGet('arr-queue:' . $name . ':' . $id, []);
            $source['queue'] = self::arrQueueIssues($source['queue'], $observations, time());
            $history = self::storeGet('arr-disks:' . $name . ':' . $id, []);
            foreach ($source['disks'] as $path => &$disk) {
                $samples = array_column(array_column($history, 'disks'), $path);
                $disk['days'] = self::arrDaysUntilFull($samples, $disk, time());
            }
            unset($disk);
            $operations[ucfirst($name)] = $source;
        }

        return $operations;
    }

    /** Record queue progress hourly and disk capacity once per successful UTC day. */
    public function sampleArrOperations(?int $now = null): void
    {
        $now ??= time();
        $day = gmdate('Y-m-d', $now);
        foreach ($this->arrOperationsSources() as $name => ['client' => $client, 'id' => $id]) {
            $queueKey = 'arr-queue:' . $name . ':' . $id;
            try {
                $previous = self::storeGet($queueKey, []);
                $samples = self::arrQueueObservations($client->queue()['records'], $previous, $now);
                if ($samples || $previous) {
                    self::storePut($queueKey, $samples);
                }
            } catch (Throwable $e) {
                Log::info('Paywarr: download queue sample unavailable for ' . ucfirst($name) . '.');
            }

            $key = 'arr-disks:' . $name . ':' . $id;
            try {
                $history = self::storeGet($key, []);
                if (isset($history[$day])) {
                    continue;
                }
                $disks = self::arrDisks($client->diskSpace(), $now);
                if ($disks) {
                    $history[$day] = ['disks' => $disks];
                    self::storePut($key, array_slice($history, -30, null, true));
                }
            } catch (Throwable $e) {
                Log::info('Paywarr: disk space sample unavailable for ' . ucfirst($name) . '.');
            }
        }
    }

    private static function downloadingBytes(array $row): ?int
    {
        $size = $row['sizeleft'] ?? $row['sizeLeft'] ?? null;

        return strtolower((string) ($row['status'] ?? '')) === 'downloading' && is_numeric($size) && $size > 0 ? (int) $size : null;
    }

    private static function queueDownloadKey(array $row): ?string
    {
        $downloadId = (string) ($row['downloadId'] ?? '');

        return $downloadId !== '' ? hash('sha256', $downloadId) : null;
    }

    public static function arrQueueObservations(array $records, array $previous, int $now): array
    {
        $observations = [];
        foreach ($records as $row) {
            if (!is_array($row) || ($key = self::queueDownloadKey($row)) === null
                || ($remaining = self::downloadingBytes($row)) === null) {
                continue;
            }
            $prior = $previous[$key] ?? null;
            $same = $prior && $prior['remaining'] === $remaining && $prior['last'] >= $now - 5400;
            $observations[$key] = ['remaining' => $remaining, 'first' => $same ? $prior['first'] : $now, 'last' => $now];
        }

        return $observations;
    }

    public static function arrQueueIssues(array $records, array $observations = [], ?int $now = null): array
    {
        $now ??= time();
        $issues = [];
        foreach ($records as $row) {
            if (!is_array($row)) {
                continue;
            }
            $status = strtolower((string) ($row['status'] ?? ''));
            $tracked = strtolower((string) ($row['trackedDownloadStatus'] ?? ''));
            $state = strtolower((string) ($row['trackedDownloadState'] ?? ''));
            $observation = $observations[self::queueDownloadKey($row)] ?? null;
            $stalled = $observation && $observation['last'] >= $now - 5400
                && $observation['last'] - $observation['first'] >= 7200
                && $observation['remaining'] === self::downloadingBytes($row);
            $reason = match (true) {
                $state === 'importblocked' => 'Import blocked',
                $state === 'failed', $state === 'failedpending', $status === 'failed' => 'Download failed',
                $status === 'downloadclientunavailable' => 'Download client unavailable',
                $tracked === 'error', $tracked === 'warning', $status === 'warning' => 'Needs attention',
                $status === 'paused' => 'Paused',
                $stalled => 'No progress across two hours of checks',
                default => null,
            };
            if ($reason === null) {
                continue;
            }
            $messages = array_filter([(string) ($row['errorMessage'] ?? '')]);
            foreach ((array) ($row['statusMessages'] ?? []) as $message) {
                if (is_array($message)) {
                    $messages = [...$messages, ...array_filter((array) ($message['messages'] ?? []), 'is_string')];
                }
            }
            $issues[] = [
                'title' => mb_substr((string) ($row['title'] ?? ''), 0, 200),
                'reason' => $reason,
                'detail' => mb_substr(implode(' · ', array_unique($messages)), 0, 500),
            ];
        }

        return $issues;
    }

    private static function arrDisks(array $rows, ?int $now = null): array
    {
        $disks = [];
        foreach ($rows as $disk) {
            if (!is_array($disk) || !is_string($disk['path'] ?? null) || $disk['path'] === ''
                || !is_int($disk['freeSpace'] ?? null) || !is_int($disk['totalSpace'] ?? null)
                || $disk['freeSpace'] < 0 || $disk['totalSpace'] <= 0 || $disk['freeSpace'] > $disk['totalSpace']) {
                continue;
            }
            $disks[$disk['path']] = [
                'label' => (string) ($disk['label'] ?? ''),
                'free' => $disk['freeSpace'],
                'total' => $disk['totalSpace'],
                'at' => $now ?? time(),
            ];
        }

        return $disks;
    }

    /** Linear estimate from recent measurements since the last capacity change. */
    public static function arrDaysUntilFull(array $samples, array $current, int $now): ?int
    {
        if ($current['free'] === 0) {
            return 0;
        }
        usort($samples, fn (array $a, array $b) => $b['at'] <=> $a['at']);
        $oldest = $current;
        $days = [];
        foreach ($samples as $sample) {
            if ($sample['total'] !== $current['total'] || $sample['at'] < $now - 14 * 86400) {
                break;
            }
            if ($sample['at'] < $now) {
                $days[gmdate('Y-m-d', $sample['at'])] = true;
                $oldest = $sample;
            }
        }
        $elapsed = $now - $oldest['at'];
        $consumed = $oldest['free'] - $current['free'];
        if (count($days) < 3 || $elapsed < 2 * 86400 || $consumed <= 0) {
            return null;
        }
        $estimate = (int) ceil(($current['free'] / $consumed) * ($elapsed / 86400));

        return $estimate <= 365 ? $estimate : null;
    }
}
