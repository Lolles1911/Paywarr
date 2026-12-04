<?php

namespace Paymenter\Extensions\Servers\Wizarr;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Plex directly, next to Wizarr: the owner's server and plex.tv, for Paywarr
 * → Plex (find the server, test it, compare its shares with the customers and
 * create and remove shares). The token always goes in a
 * header, never in an address, a log or an error.
 */
class PlexClient
{
    public const PORTS = [32400, 32401];

    public function __construct(
        private readonly string $url,
        private readonly string $token,
        private readonly string $clientId,
        private readonly string $plexTv = 'https://plex.tv',
        private readonly string $clients = 'https://clients.plex.tv',
        private readonly int $timeout = 15,
    ) {}

    /** @return array<string, string> what plex.tv wants to know about the app asking */
    public static function headers(string $clientId, ?string $token = null): array
    {
        return array_filter([
            'X-Plex-Product' => 'Paywarr',
            'X-Plex-Client-Identifier' => $clientId,
            'X-Plex-Platform' => 'Web',
            'X-Plex-Device-Name' => 'Paywarr',
            'X-Plex-Token' => $token,
            'Accept' => 'application/json',
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** The server: name, version and machine ID; and the owner's plex.tv name. */
    public function test(): array
    {
        $response = self::request('GET', rtrim($this->url, '/') . '/', self::headers($this->clientId, $this->token), [], 'the Plex server', $this->timeout);
        self::checkResponse($response, 'the Plex server');
        $root = self::serverIdentity($response);
        if (empty($root['machineIdentifier'])) {
            throw new RuntimeException('The address answered, but not like Plex does. Check the address.');
        }
        $owner = $this->json($this->plexTv . '/api/v2/user', 'plex.tv');

        return [
            'name' => mb_substr((string) ($root['friendlyName'] ?? 'Plex'), 0, 80),
            'version' => mb_substr((string) ($root['version'] ?? ''), 0, 40),
            'machine' => (string) $root['machineIdentifier'],
            'owner' => mb_substr((string) ($owner['username'] ?? $owner['title'] ?? ''), 0, 80),
        ];
    }

    /**
     * The accepted shares of the server with $machine: who it is shared with.
     *
     * @return list<array{share_id: string, user_id: string, username: string, email: string, all_libraries: bool, libraries: int, library_ids: list<int>}>
     */
    public function shares(string $machine): array
    {
        $rows = [];
        foreach ($this->json($this->clients . '/api/v2/shared_servers/owned/accepted', 'plex.tv') as $share) {
            if (!is_array($share) || ($share['machineIdentifier'] ?? null) !== $machine || !isset($share['id'])) {
                continue;
            }
            $invited = is_array($share['invited'] ?? null) ? $share['invited'] : [];
            $rows[] = [
                'share_id' => (string) $share['id'],
                'user_id' => (string) ($share['invitedId'] ?? $invited['id'] ?? ''),
                'username' => mb_substr((string) ($invited['username'] ?? $invited['title'] ?? ''), 0, 80),
                'email' => mb_strtolower(mb_substr((string) ($invited['email'] ?? $share['invitedEmail'] ?? ''), 0, 190)),
                'all_libraries' => !empty($share['allLibraries']),
                'libraries' => is_array($share['libraries'] ?? null) ? count($share['libraries']) : 0,
                'library_ids' => array_values(array_filter(array_map(fn ($l) => is_array($l) ? (int) ($l['id'] ?? 0) : 0, is_array($share['libraries'] ?? null) ? $share['libraries'] : []))),
            ];
        }

        return $rows;
    }

    /** Removes one share (the person keeps their Plex account). */
    public function unshare(string $shareId): void
    {
        if (!ctype_digit($shareId)) {
            throw new RuntimeException('That is not a Plex share.');
        }
        $this->send('DELETE', $this->clients . '/api/v2/shared_servers/' . $shareId, 'plex.tv');
    }

    /** Plex's global library IDs, as required by the sharing API. */
    public function shareLibraries(string $machine): array
    {
        $server = $this->json($this->plexTv . '/api/v2/servers/' . rawurlencode($machine), 'plex.tv');
        $rows = [];
        foreach ($server['librarySections'] ?? [] as $section) {
            $id = (int) ($section['id'] ?? 0);
            if ($id > 0 && !empty($section['title'])) {
                $rows[] = ['id' => $id, 'name' => (string) $section['title'], 'server_id' => OwnClient::SERVER_ID, 'server_name' => 'Plex'];
            }
        }

        return $rows;
    }

    /** Creates one share and returns the share ID, distinct from the Plex account ID. */
    public function inviteShare(string $machine, string $email, array $libraryIds): string
    {
        // An empty array means every library to Plex. Every invitation instead
        // carries the explicit IDs selected in Paywarr.
        if (!$libraryIds || array_diff($libraryIds, array_column($this->shareLibraries($machine), 'id'))) {
            throw new WizarrException('One or more invited Plex libraries are no longer available.', 422);
        }
        $url = $this->plexTv . '/api/servers/' . rawurlencode($machine) . '/shared_servers';
        $headers = self::headers($this->clientId, $this->token);
        $headers['Accept'] = 'application/xml';
        $response = self::request('POST', $url, $headers, ['json' => [
            'server_id' => $machine,
            'shared_server' => ['library_section_ids' => $libraryIds, 'invited_email' => $email],
            'sharing_settings' => ['allowSync' => '0', 'allowCameraUpload' => '0', 'allowChannels' => '0'],
        ]], 'plex.tv', $this->timeout);
        if (in_array($response->status(), [409, 422], true)) {
            throw new WizarrException('Plex could not invite this account. Check the email and whether it already has access.', 409);
        }
        self::checkResponse($response, 'plex.tv');
        $xml = simplexml_load_string($response->body(), options: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $share = $xml === false ? null : ($xml->getName() === 'SharedServer' ? $xml : $xml->SharedServer[0]);
        $id = (string) ($share['id'] ?? '');
        if (!ctype_digit($id)) {
            throw new WizarrException('Plex did not return a share ID. Check the Plex sharing list before trying again.');
        }

        return $id;
    }

    public function revokeShare(string $shareId): void
    {
        try {
            $this->unshare($shareId);
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
        }
    }

    /* ---------- signing in and finding the server ---------- */

    /**
     * Starts "Sign in with Plex": a PIN the owner approves on app.plex.tv,
     * which then sends them back to $back (an https or http address).
     *
     * @return array{id: string, code: string, url: string}
     */
    public static function startPin(string $clientId, string $plexTv = 'https://plex.tv', ?string $back = null): array
    {
        $pin = self::call('POST', $plexTv . '/api/v2/pins', self::headers($clientId), ['strong' => 'true'], 'plex.tv');
        if (empty($pin['id']) || empty($pin['code'])) {
            throw new RuntimeException('plex.tv did not answer as expected. Please try again.');
        }
        $query = http_build_query(array_filter(['clientID' => $clientId, 'code' => $pin['code'], 'context' => ['device' => ['product' => 'Paywarr']],
            'forwardUrl' => $back !== null && preg_match('~^https?://[^\s]+$~', $back) ? $back : null]));

        return ['id' => (string) $pin['id'], 'code' => (string) $pin['code'], 'url' => 'https://app.plex.tv/auth#?' . $query];
    }

    /** The token once the PIN is approved, else null. */
    public static function pinToken(string $clientId, string $id, string $code, string $plexTv = 'https://plex.tv'): ?string
    {
        if (!ctype_digit($id)) {
            return null;
        }
        $pin = self::call('GET', $plexTv . '/api/v2/pins/' . $id, self::headers($clientId), ['code' => $code], 'plex.tv');
        $token = $pin['authToken'] ?? null;

        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * The servers the token's account owns, every address plex.tv knows for
     * them tried from here; reachable ones first, local, then fastest.
     *
     * @return list<array{name: string, uri: string, local: bool, ok: bool, ms: int|null, version: string}>
     */
    public static function serversOf(string $clientId, string $token, string $plexTv = 'https://plex.tv'): array
    {
        $rows = [];
        foreach (self::call('GET', $plexTv . '/api/v2/resources', self::headers($clientId, $token), ['includeHttps' => 1, 'includeRelay' => 0], 'plex.tv') as $resource) {
            if (!is_array($resource) || !str_contains((string) ($resource['provides'] ?? ''), 'server') || empty($resource['owned'])) {
                continue;
            }
            foreach ($resource['connections'] ?? [] as $connection) {
                $uri = is_array($connection) ? (string) ($connection['uri'] ?? '') : '';
                if (empty($connection['relay']) && preg_match('~^https?://[^/@\s]+$~', $uri)) {
                    $rows[$uri] = ['name' => mb_substr((string) ($resource['name'] ?? 'Plex'), 0, 60), 'uri' => $uri, 'local' => !empty($connection['local']),
                        'version' => mb_substr((string) ($resource['productVersion'] ?? ''), 0, 40)];
                }
            }
        }
        $answers = self::probe(array_keys($rows), 4);
        $rows = array_map(fn (array $row) => $row + ['ok' => isset($answers[$row['uri']]), 'ms' => $answers[$row['uri']]['ms'] ?? null], array_values($rows));
        usort($rows, fn ($a, $b) => [!$a['ok'], !$a['local'], $a['ms'] ?? PHP_INT_MAX] <=> [!$b['ok'], !$b['local'], $b['ms'] ?? PHP_INT_MAX]);

        return $rows;
    }

    /** "192.168.1" from a private IPv4 address or network, else null (never a public one). */
    public static function network(?string $value): ?string
    {
        $value = trim((string) $value);
        if (preg_match('/^(\d{1,3}\.\d{1,3}\.\d{1,3})(\.\d{1,3})?$/', $value, $m) !== 1) {
            return null;
        }
        $ip = $m[1] . '.1';

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE) === false ? $m[1] : null;
    }

    /** Plex servers on a private /24 network (asked for /identity only, which needs no token). @return list<array{uri: string, version: string}> */
    public static function scan(string $network): array
    {
        if (self::network($network) === null) {
            return [];
        }
        $targets = [];
        foreach (range(1, 254) as $last) {
            foreach (self::PORTS as $port) {
                $targets[] = 'http://' . $network . '.' . $last . ':' . $port;
            }
        }
        $found = [];
        foreach (array_chunk($targets, 254) as $chunk) {
            foreach (self::probe($chunk, 2) as $uri => $answer) {
                $found[] = ['uri' => $uri, 'version' => $answer['version']];
            }
        }

        return $found;
    }

    /** @param list<string> $uris @return array<string, array{version: string, ms: int}> */
    private static function probe(array $uris, int $timeout): array
    {
        if ($uris === []) {
            return [];
        }
        $answers = Http::pool(fn (Pool $pool) => array_map(
            fn (string $uri) => $pool->as($uri)->connectTimeout(min(2, $timeout))->timeout($timeout)->withoutRedirecting()->accept('application/json')->get($uri . '/identity'),
            $uris,
        ));
        $found = [];
        foreach ($answers as $uri => $answer) {
            if ($answer instanceof Response && $answer->successful()) {
                $info = self::serverIdentity($answer);
                if (!empty($info['machineIdentifier'])) {
                    $found[(string) $uri] = ['version' => mb_substr((string) ($info['version'] ?? ''), 0, 40),
                        'ms' => (int) round(((float) ($answer->handlerStats()['total_time'] ?? 0)) * 1000)];
                }
            }
        }

        return $found;
    }

    /** Some Plex servers return XML even when the request prefers JSON. */
    private static function serverIdentity(Response $response): array
    {
        $data = $response->json();
        if (is_array($data['MediaContainer'] ?? null)) {
            return $data['MediaContainer'];
        }
        $body = ltrim($response->body());
        if (!str_starts_with($body, '<') || !function_exists('simplexml_load_string')) {
            return [];
        }
        $xml = simplexml_load_string($body, options: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($xml === false || $xml->getName() !== 'MediaContainer') {
            return [];
        }

        return [
            'machineIdentifier' => (string) $xml['machineIdentifier'],
            'friendlyName' => (string) $xml['friendlyName'],
            'version' => (string) $xml['version'],
        ];
    }

    /* ---------- HTTP ---------- */

    private function json(string $url, string $what): array
    {
        return self::call('GET', $url, self::headers($this->clientId, $this->token), [], $what, $this->timeout);
    }

    private function send(string $method, string $url, string $what): void
    {
        self::call($method, $url, self::headers($this->clientId, $this->token), [], $what, $this->timeout);
    }

    private static function call(string $method, string $url, array $headers, array $query, string $what, int $timeout = 15): array
    {
        $response = self::request($method, $url, $headers, $query === [] ? [] : ['query' => $query], $what, $timeout);
        self::checkResponse($response, $what);
        $data = $response->json();

        return is_array($data) ? $data : [];
    }

    private static function request(string $method, string $url, array $headers, array $options, string $what, int $timeout): Response
    {
        try {
            $request = Http::withHeaders($headers)->timeout($timeout)->connectTimeout(min(5, $timeout))->withoutRedirecting();

            return $method === 'GET' ? $request->get($url, $options['query'] ?? []) : $request->send($method, $url, $options);
        } catch (Throwable) {
            throw new RuntimeException('Could not reach ' . $what . '.');
        }
    }

    private static function checkResponse(Response $response, string $what): void
    {
        if (in_array($response->status(), [401, 403], true)) {
            throw new RuntimeException(ucfirst($what) . ' did not accept the Plex token. Sign in with Plex again.', $response->status());
        }
        if (!$response->successful()) {
            throw new RuntimeException(ucfirst($what) . ' answered with an error (' . $response->status() . ').', $response->status());
        }
    }
}
