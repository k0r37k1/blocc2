<?php

declare(strict_types=1);

use Blocc\Controllers\Admin\Context;
use Blocc\Controllers\AdminController;
use Blocc\Controllers\BlogController;
use Blocc\Core\AtomicFile;
use Blocc\Core\Hooks;
use Blocc\Core\Kernel;
use Blocc\Core\Mail;
use Blocc\Core\Modules;
use Blocc\Core\PageCache;
use Blocc\Core\Request;
use Blocc\Core\Response;
use Blocc\Core\Session;
use Blocc\Core\SiteUrl;
use Blocc\Core\Upload;
use Blocc\Models\Auth;
use Blocc\Models\Backup;
use Blocc\Models\CustomCode;
use Blocc\Models\LoginThrottle;
use Blocc\Models\MailSettings;
use Blocc\Models\Media;
use Blocc\Models\PageRepository;
use Blocc\Models\PostRepository;
use Blocc\Models\Security;
use Blocc\Models\Settings;
use Blocc\Models\Update;
use Blocc\Views\Markdown;
use Blocc\Views\Templates;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$config = require $root . '/config/site.php';
if (is_file($root . '/config/local.php')) {
    $config = array_replace($config, require $root . '/config/local.php');
}
// Vom Betreiber im Admin geänderte Werte (content/settings.json) liegen über den Standardwerten.
$settings = new Settings($root . '/content/settings.json', $config);
/** @var array{title: string, tagline: string, url: string, lang: string, timezone: string, per_page: int, debug: bool, theme: string, accent: string, accent_dark: string, footer_text: string, contact_email: string, author: string, bio: string, avatar: string, logo: string, logo_dark: string, website: string, github: string, linkedin: string, x: string, youtube: string, instagram: string, toc_min: int, related_count: int, reading_time: bool, sidebar: string, reading_width: int, font_size: int, body_font: string, show_search: bool, admin_auth?: bool} $config */
$config = array_replace($config, $settings->all());

// Adresse des Blogs: fest in config/local.php oder automatisch. Automatisch zählt die Adresse, unter der sich der Betreiber zuletzt angemeldet hat;
// der Host-Kopf fremder Besucher landet so nie im Seiten-Cache oder in Mails.
$fixedUrl = $config['url'];
$urlFile = $root . '/storage/url.txt';
$requestUrl = SiteUrl::fromRequest($_SERVER);
$knownUrl = is_file($urlFile) ? (string) file_get_contents($urlFile) : '';
$isAdminRequest = preg_match('#^/admin(/|$)#', (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH)) === 1;
if ($fixedUrl === '') {
    $config['url'] = $isAdminRequest || $knownUrl === '' ? $requestUrl : $knownUrl;
}
date_default_timezone_set($config['timezone']);

// Nie Fehlertexte in die Antwort (zerstört Header und leakt Pfade); stattdessen ins Log. Deprecations sind zur Laufzeit nicht handlungsrelevant.
header_remove('X-Powered-By'); // die PHP-Version geht niemanden etwas an
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting($config['debug'] ? E_ALL : E_ALL & ~E_DEPRECATED);
// Veraltet-Hinweise aus Bibliotheken fluten sonst das Protokoll (Phiki unter PHP 8.6: tausende je Beitrag mit Code); die aus eigenem Code bleiben.
$ownAddress = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
$security = new Security($root, blocking: $ownAddress, forwarded: isset($_SERVER['HTTP_X_FORWARDED_FOR']) || isset($_SERVER['HTTP_CF_CONNECTING_IP']));
$where = ($_SERVER['REQUEST_METHOD'] ?? 'GET') . ' ' . parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
set_error_handler(static function (int $level, string $message, string $file, int $line) use ($security, $where): bool {
    if (str_contains($file, '/vendor/')) {
        return $level === E_DEPRECATED;
    }
    if ($level !== E_DEPRECATED && (error_reporting() & $level) !== 0) { // mit @ unterdrückte zählen nicht
        $security->report('php', 'Warnung', $message, $file, $line, $where, time());
    }

    return false;
}, E_DEPRECATED | E_WARNING | E_USER_WARNING);
// Speicher voll oder Zeit abgelaufen: Das fängt kein catch.
register_shutdown_function(static function () use ($security, $where): void {
    $last = error_get_last();
    if ($last !== null && ($last['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR)) !== 0) {
        $security->report('php', 'Abbruch', explode("\n", $last['message'])[0], $last['file'], $last['line'], $where, time());
    }
});

// Zugang abschalten (config/local.php: 'admin_auth' => false) geht nur für localhost; sonst bleibt die Anmeldung Pflicht.
$isLocal = in_array(parse_url($config['url'], PHP_URL_HOST), ['localhost', '127.0.0.1'], true);
$authRequired = ($config['admin_auth'] ?? true) !== false || !$isLocal || $fixedUrl === ''; // nur mit fester Adresse: der Host-Kopf ist fälschbar
$posts = fn(): PostRepository => new PostRepository($root . '/content/posts');
$pages = fn(): PageRepository => new PageRepository($root . '/content/pages');
$media = fn(): Media => new Media(__DIR__ . '/uploads');
$custom = new CustomCode(__DIR__ . '/assets');
// Module (modules/<name>/module.php) melden ihre Erweiterungen an; ein kaputtes Modul wird übersprungen und ins Log geschrieben.
$modules = new Modules($root . '/modules', $root . '/storage/modules.json');
$hooks = new Hooks(static function (string $message, string $module, Throwable $e) use ($modules, $security): void {
    $modules->report($message, $module);
    $security->error($e, "Modul $module", time(), 'module');
});
$modules->load($hooks);
foreach (array_filter($modules->all(), is_string(...)) as $name => $error) {
    error_log("Modul $name: $error");
}
$pageCache = new PageCache($root . '/storage/cache/pages', version: $modules->version());
$mailbox = new MailSettings($root . '/storage/auth/mail.json');

$auth = fn(): Auth => new Auth($root . '/storage/auth/admin.json', new LoginThrottle($root . '/storage/auth/throttle.json'));

$app = fn(): BlogController => new BlogController(
    $posts(),
    $pages(),
    $media(),
    new Markdown(parse_url($config['url'], PHP_URL_HOST) ?: ''),
    Templates::engine($root . '/themes/classic', $root . '/storage/cache/latte', autoRefresh: $config['debug']),
    $config,
    hooks: $hooks,
    custom: $custom,
);

/** @var ArrayObject<int, Closure> $later läuft nach der Antwort */
$later = new ArrayObject();
$kernel = new Kernel(
    $pageCache,
    $app,
    cacheEnabled: !$config['debug'] && ($fixedUrl !== '' || $knownUrl !== ''),
    adminFactory: fn(): AdminController => new AdminController(new Context(
        $posts(),
        $pages(),
        new Markdown(parse_url($config['url'], PHP_URL_HOST) ?: ''),
        $media(),
        new Backup([
            'public/assets/eigen.css' => __DIR__ . '/assets/eigen.css',
            'public/assets/eigen.js' => __DIR__ . '/assets/eigen.js',
            'content/posts' => $root . '/content/posts',
            'content/pages' => $root . '/content/pages',
            'content/comments' => $root . '/content/comments',
            'content/settings.json' => $root . '/content/settings.json',
            'public/uploads' => __DIR__ . '/uploads',
        ]),
        $custom,
        $auth(),
        $pageCache,
        $settings,
        Templates::engine($root . '/app/Views/admin', $root . '/storage/cache/admin-latte', autoRefresh: $config['debug']),
        $config,
        $authRequired,
        preview: fn(string $slug): ?Response => $app()->preview($slug),
        hooks: $hooks,
        mail: fn(string $to, string $subject, string $text, ?array $smtp = null): ?string => Mail::send($to, $subject, $text, $config['url'], $smtp ?? $mailbox->get(), $isLocal ? $root . '/storage/mail.txt' : null),
        update: new Update($root),
        mailbox: $mailbox,
        modules: $modules->overview(),
        security: $security,
        later: $later->append(...),
    )),
    report: fn(Throwable $e) => $security->error($e, $where, time()),
);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($uri, PHP_URL_PATH);

if ($isAdminRequest) {
    $sessionDir = $root . '/storage/sessions'; // eigener Ordner: das gemeinsame /tmp von Shared Hosting ist kein guter Ort für Sessions
    is_dir($sessionDir) || mkdir($sessionDir, 0o700, true);
    session_save_path($sessionDir);
    session_name('blocc2');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/admin',
        'secure' => str_starts_with($config['url'], 'https://'),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    // PHP räumt sonst schon nach 24 Minuten auf, der Admin erlaubt 30 Minuten Leerlauf; manche Hosts räumen eigene Ordner gar nicht auf.
    ini_set('session.gc_maxlifetime', '1800');
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');
    session_start();

    $session = new Session($_SESSION);
    $response = $kernel->admin(new Request(
        $method,
        (string) $path,
        array_filter($_POST, is_string(...)),
        LoginThrottle::client($_SERVER['REMOTE_ADDR'] ?? ''),
        time(),
        $session,
        array_filter($_GET, is_string(...)),
        Upload::fromFiles($_FILES, is_uploaded_file(...)),
        cut: $method === 'POST' && $_POST === [] && $_FILES === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0,
        agent: (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
        device: is_string($_COOKIE['blocc2_device'] ?? null) ? $_COOKIE['blocc2_device'] : '',
    ));

    if ($fixedUrl === '' && ($session->data['admin'] ?? false) === true && $requestUrl !== $knownUrl) {
        AtomicFile::write($urlFile, $requestUrl);
        $pageCache->clear();
    }
    if ($session->device !== null) {
        setcookie('blocc2_device', $session->device, ['expires' => time() + 180 * 86400, 'path' => '/admin', 'secure' => str_starts_with($config['url'], 'https://'), 'httponly' => true, 'samesite' => 'Strict']);
    }
    if ($session->destroy) {
        $_SESSION = [];
        session_destroy();
    } else {
        if ($session->regenerate) {
            session_regenerate_id(true);
        }
        $_SESSION = $session->data;
    }
    session_write_close();
} else {
    // Formulare für Module nur von der eigenen Seite; Browser nennen die Herkunft im Kopf, den fremde Websites nicht fälschen können.
    $foreign = $method !== 'POST' || !in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin', ['same-origin', 'none'], true);
    $form = $foreign ? null : new Request($method, (string) $path, array_filter($_POST, is_string(...)), LoginThrottle::client($_SERVER['REMOTE_ADDR'] ?? ''), time(), new Session());
    if ($method === 'POST' && $path === '/fehler') { // JavaScript-Fehler, geschickt von theme.js
        $form === null || $security->browserError($form->post['message'] ?? '', $form->post['file'] ?? '', (int) ($form->post['line'] ?? 0), $form->post['page'] ?? '', $form->ip, $form->now);
        $response = new Response(204, '');
    } else {
        $response = $security->guard(
            $uri,
            LoginThrottle::client($_SERVER['REMOTE_ADDR'] ?? ''),
            time(),
            in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '', ['cross-site', 'same-site'], true),
            fn(): Response => $kernel->handle($method, $uri, $_SERVER['HTTP_IF_NONE_MATCH'] ?? null, $form),
        );
    }
}

http_response_code($response->status);
foreach ($response->headers as $name => $value) {
    header("$name: $value");
}
if ($response->file !== null && ($handle = fopen($response->file, 'rb')) !== false) {
    unlink($response->file); // offen bleibt sie lesbar, und auch nach einem Abbruch liegt nichts herum
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    set_time_limit(0);
    fpassthru($handle);
} else {
    echo $response->body;
}

// Die Antwort ist fertig. Wo der Server es kann, wartet der Besucher auf das Folgende nicht mehr.
ignore_user_abort(true);
match (true) {
    function_exists('fastcgi_finish_request') => fastcgi_finish_request(),
    function_exists('litespeed_finish_request') => litespeed_finish_request(),
    default => flush(),
};
foreach ($later as $do) {
    $do();
}
foreach (array_filter($modules->all(), is_string(...)) as $name => $error) {
    $security->report('module', "Modul $name lädt nicht", $error, "modules/$name/module.php", 0, 'Laden der Module', time());
}
if (!is_dir($root . '/tests')) { // nicht im Entwicklungsordner: Der Tageslauf legt Dateien an
    $security->daily(time());
}
$ownUrl = $fixedUrl !== '' ? $fixedUrl : $knownUrl; // nie die Adresse aus dieser Anfrage: Der Host-Kopf ist fälschbar
$to = $ownUrl === '' ? '' : $auth()->identity()['email'];
if ($to !== '') { // ohne Adresse warten die Mails, bis der Betreiber seinen Login festgelegt hat
    $security->deliver(fn(string $subject, string $text): ?string => Mail::send($to, "$subject: {$config['title']}", "Hallo,\n\n" . lcfirst($text) . "\n\nZum Dashboard: $ownUrl/admin/security", $ownUrl, $mailbox->get(), $isLocal ? $root . '/storage/mail.txt' : null), time());
}
