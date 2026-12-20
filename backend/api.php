<?php

declare(strict_types=1);

use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

require __DIR__ . '/hub.php';
ini_set('display_errors', '0');

function respond(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function logout(): void
{
    $_SESSION = [];
    $cookie = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 3600,
        'path' => $cookie['path'],
        'secure' => $cookie['secure'],
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_destroy();
}

function database(): PDO
{
    $db = new PDO(
        getenv('DB_DSN') ?: ($_ENV['DB_DSN'] ?? $_SERVER['DB_DSN'] ?? 'mysql:host=database;dbname=fahrplan;charset=utf8mb4'),
        getenv('DB_USER') ?: ($_ENV['DB_USER'] ?? $_SERVER['DB_USER'] ?? 'fahrplan'),
        getenv('DB_PASSWORD') ?: ($_ENV['DB_PASSWORD'] ?? $_SERVER['DB_PASSWORD'] ?? 'fahrplan'),
        [PDO::ATTR_EMULATE_PREPARES => false],
    );
    $db->exec('CREATE TABLE IF NOT EXISTS SWIPED_EVENTS (
        USER_ID CHAR(36) CHARACTER SET ascii NOT NULL,
        EVENT_ID CHAR(36) CHARACTER SET ascii NOT NULL,
        PRIMARY KEY (USER_ID, EVENT_ID)
    ) ENGINE=InnoDB');
    return $db;
}

function saveSwipe(PDO $db, Hub $hub, string $userId, string $eventId, string $decision): void
{
    // Serialize the same user/event across browser sessions while leaving other swipes independent.
    $lockName = hash('sha256', 'fahrplan-swiper:' . $userId . ':' . $eventId);
    $lock = $db->prepare('SELECT GET_LOCK(?, 12)');
    $lock->execute([$lockName]);
    if ((int) $lock->fetchColumn() !== 1) {
        throw new ApiError(503, 'Dieser Talk wird gerade gespeichert. Versuche es erneut.');
    }

    try {
        $seen = $db->prepare('SELECT 1 FROM SWIPED_EVENTS WHERE USER_ID = ? AND EVENT_ID = ?');
        $seen->execute([$userId, $eventId]);
        if ($seen->fetchColumn()) {
            return;
        }
        if ($decision === 'like') {
            $hub->favorite($eventId);
        }
        $insert = $db->prepare('INSERT INTO SWIPED_EVENTS (USER_ID, EVENT_ID) VALUES (?, ?)');
        $insert->execute([$userId, $eventId]);
    } finally {
        $release = $db->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
    }
}

function seenEvents(string $userId): array
{
    $seen = database()->prepare('SELECT EVENT_ID FROM SWIPED_EVENTS WHERE USER_ID = ?');
    $seen->execute([$userId]);
    return array_fill_keys($seen->fetchAll(PDO::FETCH_COLUMN), true);
}

function serveBanner(string $url): never
{
    session_write_close();
    $image = '';
    $handle = curl_init($url);
    curl_setopt_array($handle, [
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$image): int {
            if (strlen($image) + strlen($chunk) > 8 * 1024 * 1024) {
                return 0;
            }
            $image .= $chunk;
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($handle);
    $type = strtolower(trim(explode(';', (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE))[0]));
    if (!$ok || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200
        || !in_array($type, ['image/png', 'image/jpeg', 'image/webp', 'image/gif', 'image/avif', 'image/svg+xml'], true)) {
        throw new ApiError(404, 'Das Banner ist nicht verfügbar.');
    }
    header("Content-Security-Policy: sandbox; default-src 'none'; style-src 'unsafe-inline'");
    header('Content-Type: ' . $type);
    echo $image;
    exit;
}

function apiRoutes(): RouteCollection
{
    $routes = new RouteCollection();
    $routes->add('session_status', new Route('/api/session', [
        '_controller' => 'sessionStatus',
        '_public' => true,
    ], methods: ['GET']));
    $routes->add('session_login', new Route('/api/session', [
        '_controller' => 'sessionLogin',
        '_public' => true,
    ], methods: ['POST']));
    $routes->add('session_logout', new Route('/api/session', [
        '_controller' => 'sessionLogout',
        '_public' => true,
    ], methods: ['DELETE']));
    $routes->add('categories', new Route('/api/categories', ['_controller' => 'listCategories'], methods: ['GET']));
    $routes->add('talks', new Route('/api/talks', ['_controller' => 'listTalks'], methods: ['GET']));
    $routes->add('swipes', new Route('/api/swipes', ['_controller' => 'recordSwipe'], methods: ['POST']));
    $routes->add('banner', new Route('/api/banner', ['_controller' => 'getBanner'], methods: ['GET']));
    return $routes;
}

function sessionStatus(): never
{
    respond(['authenticated' => isset($_SESSION['token'])]);
}

function sessionLogin(array $body): never
{
    $token = is_string($body['token'] ?? null) ? trim($body['token']) : '';
    if (!preg_match('/^[\x21-\x7e]{1,4096}$/D', $token)) {
        throw new ApiError(400, 'Gib einen gültigen Hub-API-Token ein.');
    }
    $userId = (new Hub($token))->authenticate();
    session_regenerate_id(true);
    $_SESSION = ['userId' => $userId, 'token' => $token, 'events' => []];
    sessionStatus();
}

function sessionLogout(): never
{
    logout();
    sessionStatus();
}

function getBanner(): never
{
    $id = $_GET['id'] ?? null;
    if (!Hub::isId($id) || !isset($_SESSION['events'][$id])) {
        throw new ApiError(404, 'Das Banner ist nicht verfügbar.');
    }
    serveBanner($_SESSION['events'][$id]);
}

function listCategories(): never
{
    $hub = new Hub($_SESSION['token']);
    $seen = seenEvents($_SESSION['userId']);
    $categories = [];
    $tagEvents = [];
    foreach (Hub::KINDS as $kind) {
        $events = $hub->events($kind);
        $categories[] = [
            'kind' => $kind,
            'total' => count($events),
            'seen' => count(array_intersect_key($events, $seen)),
        ];
        foreach ($events as $id => $event) {
            foreach ($event['tags'] ?? [] as $tag) {
                if (is_string($tag) && trim($tag) !== '') {
                    $tagEvents[$tag][$id] = true;
                }
            }
        }
    }
    $tags = [];
    foreach ($tagEvents as $tag => $events) {
        $tags[] = [
            'tag' => (string) $tag,
            'total' => count($events),
            'seen' => count(array_intersect_key($events, $seen)),
        ];
    }
    usort($tags, fn (array $a, array $b) =>
        ($a['seen'] === $a['total']) <=> ($b['seen'] === $b['total'])
        ?: $b['total'] <=> $a['total']
        ?: strnatcasecmp($a['tag'], $b['tag']));
    respond(['categories' => $categories, 'tags' => $tags]);
}

function listTalks(): never
{
    $kind = $_GET['kind'] ?? 'official';
    $tag = $_GET['tag'] ?? null;
    if (!is_string($kind) || !in_array($kind, Hub::KINDS, true)
        || ($tag !== null && (!is_string($tag) || trim($tag) === '' || isset($_GET['kind'])))) {
        throw new ApiError(400, 'Wähle eine gültige Kategorie aus.');
    }
    $hub = new Hub($_SESSION['token']);
    $talks = [];
    foreach ($tag === null ? [$kind] : Hub::KINDS as $selectedKind) {
        $talks += $hub->talks($selectedKind, $tag);
    }
    $unseen = array_diff_key($talks, seenEvents($_SESSION['userId']));
    $_SESSION['events'] = array_replace($_SESSION['events'], array_column($talks, 'imageUrl', 'id'));
    foreach ($unseen as &$talk) {
        $talk['imageUrl'] = $talk['imageUrl'] ? '/api/banner?id=' . $talk['id'] : null;
    }
    unset($talk);
    respond(['talks' => array_values($unseen), 'total' => count($talks)]);
}

function recordSwipe(array $body): never
{
    $eventId = $body['eventId'] ?? null;
    $decision = $body['decision'] ?? null;
    if (!Hub::isId($eventId) || !in_array($decision, ['like', 'pass'], true)) {
        throw new ApiError(400, 'Wähle einen gültigen Talk und eine Entscheidung aus.');
    }
    if (!array_key_exists($eventId, $_SESSION['events'])) {
        throw new ApiError(404, 'Der Talk ist nicht in deiner Liste. Lade die Talk-Liste neu.');
    }
    saveSwipe(database(), new Hub($_SESSION['token']), $_SESSION['userId'], $eventId, $decision);
    respond(['saved' => true]);
}

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

try {
    require __DIR__ . '/vendor/autoload.php';
    Dotenv\Dotenv::createImmutable([dirname(__DIR__), __DIR__])->safeLoad();

    $method = $_SERVER['REQUEST_METHOD'];
    $context = new RequestContext();
    $context->setMethod($method);
    $matcher = new UrlMatcher(apiRoutes(), $context);
    $route = $matcher->match(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
    if (!in_array($method, ['GET', 'HEAD'], true) && ($_SERVER['HTTP_X_FAHRPLAN'] ?? null) !== '1') {
        throw new ApiError(403, 'Diese Anfrage wurde abgelehnt.');
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', '86400');
    session_name('FAHRPLAN_SESSION');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    $arguments = [];
    if ($method === 'POST') {
        $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
        if ($type !== 'application/json') {
            throw new ApiError(415, 'Die Anfrage muss JSON enthalten.');
        }
        $raw = file_get_contents('php://input', length: 8193);
        if (strlen($raw) > 8192) {
            throw new ApiError(413, 'Die Anfrage ist zu groß.');
        }
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            throw new ApiError(400, 'Die Anfrage enthält ungültiges JSON.');
        }
        $arguments = [$body];
    }

    if (!($route['_public'] ?? false) && !isset($_SESSION['token'], $_SESSION['userId'])) {
        throw new ApiError(401, 'Melde dich mit deinem Hub-API-Token an.');
    }
    $route['_controller'](...$arguments);
} catch (ResourceNotFoundException $error) {
    respond(['message' => 'Diese Funktion ist nicht verfügbar.'], 404);
} catch (MethodNotAllowedException $error) {
    header('Allow: ' . implode(', ', $error->getAllowedMethods()));
    respond(['message' => 'Diese Methode ist nicht erlaubt.'], 405);
} catch (ApiError $error) {
    if ($error->status === 401 && session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['token'])) {
        logout();
    }
    respond(['message' => $error->getMessage()], $error->status);
} catch (Throwable $error) {
    error_log('Fahrplan Swiper: ' . $error::class . ' in ' . basename($error->getFile()) . ':' . $error->getLine());
    respond(['message' => 'Die Anfrage konnte gerade nicht verarbeitet werden. Versuche es erneut.'], 500);
}
