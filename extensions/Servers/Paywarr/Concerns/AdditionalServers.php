<?php

namespace Paymenter\Extensions\Servers\Wizarr\Concerns;

use App\Models\Server;
use Paymenter\Extensions\Servers\Wizarr\WizarrException;

/** One product can include additional direct Paymenter server connections. */
trait AdditionalServers
{
    // Local IDs of a direct media backend start at 1. Keep existing grants intact.
    private const ADDITIONAL_SERVER_OFFSET = 1_000_000_000;

    private ?array $directConnections = null;

    protected function additionalServerRecords(): iterable
    {
        return Server::where('extension', 'Wizarr')->with('settings')->orderBy('name')->get();
    }

    /** @return array<int, array{name: string, ext: static}> */
    private function additionalConnections(): array
    {
        if ($this->directConnections !== null) {
            return $this->directConnections;
        }

        $connections = [];
        $seen = [$this->connectionIdentity() => true];
        foreach ($this->additionalServerRecords() as $server) {
            $ext = new static(self::serverSettings($server));
            if ((!$ext->isOwn() && !$ext->isSilo()) || isset($seen[$ext->connectionIdentity()])) {
                continue;
            }
            $seen[$ext->connectionIdentity()] = true;
            $connections[(int) $server->id] = ['name' => (string) $server->name, 'ext' => $ext];
        }

        return $this->directConnections = $connections;
    }

    private function connectionIdentity(): string
    {
        $kind = $this->isOwn() ? (string) ($this->config('media_type') ?: 'jellyfin') : $this->backendKind();

        return $kind . '|' . strtolower(rtrim(trim((string) $this->config('host')), '/'));
    }

    private function isAdditionalGrant(string $grant): bool
    {
        return (int) $grant > self::ADDITIONAL_SERVER_OFFSET && ($this->isOwn() || $this->isSilo());
    }

    private function additionalConnection(string $grant): array
    {
        $id = (int) $grant - self::ADDITIONAL_SERVER_OFFSET;
        $connection = $this->additionalConnections()[$id] ?? null;
        if ($connection === null) {
            throw new WizarrException('Paywarr server #' . $id . ' is unavailable. Restore its direct connection to manage existing access.');
        }

        return $connection;
    }

    private function grantConnection(): static
    {
        return $this->isAdditionalGrant($this->grant) ? $this->additionalConnection($this->grant)['ext'] : $this;
    }

    private function additionalGrantIds(array $settings): array
    {
        if (!$this->isOwn() && !$this->isSilo()) {
            return [];
        }

        return array_map(fn (int $id) => self::ADDITIONAL_SERVER_OFFSET + $id, $this->idList($settings['additional_server_ids'] ?? null));
    }

    private function additionalServerFields(array $values): array
    {
        if (!$this->isOwn() && !$this->isSilo()) {
            return [];
        }
        $connections = $this->additionalConnections();
        $selected = $this->idList($values['additional_server_ids'] ?? null);
        if (!$connections && !$selected) {
            return [];
        }

        $libraries = [];
        foreach ($selected as $id) {
            if (!isset($connections[$id])) {
                continue;
            }
            $connection = $connections[$id];
            try {
                foreach ($connection['ext']->client()->libraries() as $library) {
                    $libraries[] = ['value' => $id . ':' . $library['id'], 'label' => $connection['name'] . ': ' . $library['name']];
                }
            } catch (\Throwable) {
                return [$this->additionalServersField($connections), [
                    'name' => 'additional_library_ids', 'label' => 'Libraries on additional servers', 'type' => 'text',
                    'description' => 'A server could not list its libraries. Keep the saved selections as server ID:library ID, separated by commas.',
                ]];
            }
        }

        return [$this->additionalServersField($connections), [
            'name' => 'additional_library_ids',
            'label' => 'Libraries on additional servers',
            'type' => 'select', 'multiple' => true, 'database_type' => 'array', 'default' => [], 'options' => $libraries,
            'description' => 'Choose the included libraries on each additional server. A server with no selections uses its default libraries.',
        ]];
    }

    private function additionalServersField(array $connections): array
    {
        $options = [];
        foreach ($connections as $id => $connection) {
            $options[] = ['value' => (string) $id, 'label' => $connection['name']];
        }

        return [
            'name' => 'additional_server_ids', 'label' => 'Additional media servers',
            'type' => 'select', 'multiple' => true, 'database_type' => 'array', 'live' => true, 'options' => $options,
            'description' => 'Optional. Each selected server gets its own invitation.',
        ];
    }

    private function requestServerFields(array $values): array
    {
        $options = [['value' => 'primary', 'label' => 'Main media server']];
        $connections = $this->additionalConnections();
        foreach ($this->idList($values['additional_server_ids'] ?? null) as $id) {
            $connection = $connections[$id] ?? null;
            if ($connection && $connection['ext']->supportsAdditionalRequests()) {
                $options[] = ['value' => (string) $id, 'label' => $connection['name']];
            }
        }

        return [[
            'name' => 'request_server_ids', 'label' => 'Media servers for Requests',
            'type' => 'select', 'multiple' => true, 'database_type' => 'array', 'default' => ['primary'], 'options' => $options,
            'description' => 'Requests included and paid packages apply to the selected servers. Additional Plex, Jellyfin and Emby servers need a Seerr selected under Servers.',
        ]];
    }

    public function usesProductInvitationExpiry(array $values): bool
    {
        if (!$this->isSilo()) {
            return true;
        }

        $connections = $this->additionalConnections();
        foreach ($this->idList($values['additional_server_ids'] ?? null) as $id) {
            if (isset($connections[$id]) && !$connections[$id]['ext']->isSilo()) {
                return true;
            }
        }

        return false;
    }

    public function hasSelectedAdditionalServers(array $values): bool
    {
        return (bool) $this->idList($values['additional_server_ids'] ?? null);
    }

    private function additionalLibraryIds(array $settings): array
    {
        $id = (int) $this->grant - self::ADDITIONAL_SERVER_OFFSET;
        $raw = $settings['additional_library_ids'] ?? [];
        if (is_string($raw)) {
            $raw = json_decode($raw, true) ?? preg_split('/[\s,;]+/', $raw);
        }
        $ids = [];
        foreach (is_array($raw) ? $raw : [] as $value) {
            if (is_string($value) && preg_match('/^(\d+):(\d+)$/', $value, $parts) && (int) $parts[1] === $id) {
                $ids[] = (int) $parts[2];
            }
        }
        if ($ids && array_diff($ids, array_column($this->client()->libraries(), 'id'))) {
            throw new WizarrException('One or more selected libraries are unavailable on ' . $this->grantServerName() . '. Update the product’s library selection.');
        }

        return array_values(array_unique($ids));
    }

    private function assertGrantConnection(array $properties): void
    {
        $stored = (string) ($this->grantView($properties)[self::PROP_SERVER_CONNECTION] ?? '');
        if ($stored !== '' && !hash_equals($stored, hash('sha256', $this->grantConnection()->connectionIdentity()))) {
            throw new WizarrException('This media server’s connection changed. Restore the previous connection before managing its invitations or users.');
        }
    }
}
