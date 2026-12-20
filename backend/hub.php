<?php

declare(strict_types=1);

final class ApiError extends RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}

final class Hub
{
    public const KINDS = ['official', 'assembly', 'sos'];
    private const PREFIX = '/congress/2026';
    private const WEB_BASE = 'https://events.ccc.de/congress/2026/hub/de/';
    private const SCOPES = ['openid', 'read_public', 'read_favorites', 'write_favorites'];

    public function __construct(private readonly string $token)
    {
    }

    public static function isId(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD', $value) === 1;
    }

    public function authenticate(): string
    {
        $data = $this->request('/auth/me/')['data'] ?? [];
        $token = $data['token'] ?? null;
        if (!is_array($token)) {
            throw new ApiError(401, 'Der Hub hat den API-Token abgelehnt.');
        }
        $missing = array_diff(self::SCOPES, (array) ($token['scopes'] ?? []));
        if ($missing) {
            throw new ApiError(403, 'Dem Token fehlen Berechtigungen: ' . implode(', ', $missing) . '.');
        }
        $userId = $data['user']['id'] ?? null;
        if (!self::isId($userId)) {
            throw new ApiError(502, 'Der Hub hat keine gültige Nutzer-ID geliefert.');
        }
        return strtolower($userId);
    }

    public function events(string $kind): array
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new ApiError(400, 'Wähle eine gültige Kategorie aus.');
        }

        $events = [];
        foreach ($this->pages('/events/', ['kind' => $kind]) as $event) {
            if (!self::isId($event['id'] ?? null)) {
                error_log('Fahrplan Swiper: Event ohne gültige ID übersprungen (' . $kind . ').');
                continue;
            }
            $events[strtolower($event['id'])] = $event;
        }
        return $events;
    }

    public function talks(string $kind = 'official', ?string $tag = null): array
    {
        $events = $this->events($kind);
        if ($tag !== null) {
            $events = array_filter($events, fn (array $event) => in_array($tag, $event['tags'] ?? [], true));
        }
        $tracks = [];
        if (array_filter($events, fn (array $event) => isset($event['track_id']))) {
            foreach ($this->pages('/conference/tracks/') as $track) {
                if (isset($track['id'])) {
                    $tracks[$track['id']] = $track['name'];
                }
            }
        }

        $rooms = [];
        if (array_filter($events, fn (array $event) => isset($event['room_id']))) {
            foreach ($this->pages('/rooms/') as $room) {
                if (isset($room['id'])) {
                    $rooms[strtolower($room['id'])] = $room;
                }
            }
        }

        $assemblies = [];
        if (array_filter($events, fn (array $event) => isset($event['assembly_id']))
            || ($kind === 'assembly' && array_filter($rooms, fn (array $room) => isset($room['assembly_id'])))) {
            foreach ($this->pages('/assemblies/') as $assembly) {
                if (isset($assembly['id'])) {
                    $assemblies[strtolower($assembly['id'])] = $assembly;
                }
            }
        }

        $profileCodes = $this->speakerProfileCodes($events);
        $talks = [];
        foreach ($events as $id => $event) {
            $room = $rooms[strtolower($event['room_id'] ?? '')] ?? [];
            $assembly = $assemblies[strtolower($event['assembly_id'] ?? '')] ?? [];
            if ($kind === 'assembly' && (!isset($assembly['name']) || $assembly['name'] === 'Assembly-Event')) {
                // Assembly events can be associated with their actual assembly through their room.
                $assembly = $assemblies[strtolower($room['assembly_id'] ?? '')] ?? [];
            }
            if (($assembly['name'] ?? null) === 'Assembly-Event') {
                $assembly = [];
            }
            $talks[$id] = [
                'id' => $id,
                'title' => $event['name'],
                'eventUrl' => self::hubUrl('event', $event['slug'] ?? null),
                'track' => $tracks[$event['track_id'] ?? ''] ?? null,
                'room' => $room['name'] ?? ($event['location'] ?? null),
                'roomUrl' => self::hubUrl('room', $room['slug'] ?? null),
                'assembly' => $assembly['name'] ?? null,
                'assemblyUrl' => self::hubUrl('assembly', $assembly['slug'] ?? null),
                'abstract' => $event['abstract'] ?? null,
                'description' => $event['description']['preferred'] ?? null,
                'tags' => $event['tags'] ?? [],
                'speakers' => array_map(static fn (array $speaker) => [
                    'username' => $speaker['username'] ?? null,
                    'displayName' => $speaker['display_name'],
                    'profileUrl' => self::hubUrl('profile', $profileCodes[strtolower($speaker['guid'] ?? '')] ?? null),
                ], $event['speakers'] ?? []),
                'imageUrl' => self::bannerUrl($event['banner_image']['url'] ?? null),
            ];
        }
        return $talks;
    }

    private function speakerProfileCodes(array $events): array
    {
        $guids = [];
        foreach ($events as $event) {
            foreach ($event['speakers'] ?? [] as $speaker) {
                if (self::isId($speaker['guid'] ?? null)) {
                    $guids[strtolower($speaker['guid'])] = true;
                }
            }
        }

        $codes = [];
        foreach (array_chunk(array_keys($guids), 50) as $batch) {
            foreach ($this->pages('/profiles/', ['guid' => $batch]) as $profile) {
                foreach (array_merge([$profile['guid'] ?? null], $profile['guids'] ?? []) as $guid) {
                    if (self::isId($guid)) {
                        $codes[strtolower($guid)] = $profile['code'] ?? null;
                    }
                }
            }
        }
        return $codes;
    }

    private static function hubUrl(string $section, ?string $identifier): ?string
    {
        return $identifier ? self::WEB_BASE . $section . '/' . rawurlencode($identifier) . '/' : null;
    }

    public function favorite(string $eventId): void
    {
        $path = '/events/' . $eventId . '/';
        try {
            $this->request($path . 'favorite/', 'POST');
        } catch (ApiError $error) {
            if ($error->status !== 409 || ($this->request($path)['data']['favorited'] ?? false) !== true) {
                throw $error;
            }
        }
    }

    private function pages(string $path, array $query = []): array
    {
        $rows = [];
        $filters = [];
        foreach ($query as $name => $values) {
            foreach ((array) $values as $value) {
                $filters[] = rawurlencode($name) . '=' . rawurlencode((string) $value);
            }
        }
        for ($page = 1; ; $page++) {
            $parameters = array_merge($filters, ['pageSize=100', 'page=' . $page]);
            $result = $this->request($path . '?' . implode('&', $parameters));
            $batch = $result['data'] ?? null;
            $size = $result['pagination']['page_size'] ?? null;
            $total = $result['pagination']['total'] ?? null;
            if (!is_array($batch) || !is_int($size) || $size < 1 || !is_int($total)) {
                throw new ApiError(502, 'Der Hub hat eine unvollständige Liste geliefert.');
            }
            array_push($rows, ...$batch);
            if ($page * $size >= $total) {
                return $rows;
            }
            if (!$batch) {
                throw new ApiError(502, 'Der Hub hat eine unvollständige Liste geliefert.');
            }
        }
    }

    private function request(string $path, string $method = 'GET'): array
    {
        $origin = getenv('HUB_API_ORIGIN') ?: 'https://api.events.ccc.de';
        $handle = curl_init(rtrim($origin, '/') . self::PREFIX . $path);
        $headers = ['Authorization: Bearer ' . $this->token, 'Accept: application/json', 'Accept-Language: de,en;q=0.8'];
        if ($method === 'POST') {
            $headers[] = 'Content-Length: 0';
        }
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 10,
        ]);
        $body = curl_exec($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if ($status === 401) {
            throw new ApiError(401, 'Der API-Token ist ungültig oder abgelaufen. Melde dich erneut an.');
        }
        if ($status === 403) {
            throw new ApiError(403, 'Der Hub hat den Zugriff verweigert. Prüfe die Berechtigungen deines Tokens.');
        }
        if ($status === 409) {
            throw new ApiError(409, 'Der Hub konnte den Favoriten derzeit nicht speichern.');
        }
        if ($method === 'POST' && $status === 404) {
            throw new ApiError(404, 'Der Talk ist im Hub nicht mehr verfügbar. Lade die Talk-Liste neu.');
        }
        if ($body === false || $status < 200 || $status >= 300) {
            throw new ApiError(502, 'Der Hub ist gerade nicht erreichbar. Versuche es erneut.');
        }
        if ($method === 'POST') {
            return [];
        }
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new ApiError(502, 'Der Hub hat keine gültige Antwort geliefert.');
        }
        return $data;
    }

    private static function bannerUrl(?string $url): ?string
    {
        if (!$url) {
            return null;
        }
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            $path = parse_url($url, PHP_URL_PATH);
            $origin = str_contains($path ?: '', '/usercontent/')
                ? 'https://usercontent.events.ccc.de'
                : 'https://events.ccc.de';
            $url = $origin . $url;
        }
        $parts = parse_url($url);
        if (($parts['scheme'] ?? null) !== 'https'
            || !in_array($parts['host'] ?? null, [
                'events.ccc.de', 'api.events.ccc.de', 'content.events.ccc.de', 'usercontent.events.ccc.de',
            ], true)
            || isset($parts['user']) || isset($parts['port']) || str_contains($url, '\\')) {
            return null;
        }
        return $url;
    }
}
