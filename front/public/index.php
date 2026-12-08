<?php
/**
 * MW Agency - passerelle de contenus WordPress (site Lovable prerendu).
 *
 * Pour chaque page : gabarit prerendu (_mw/<page>.tpl, jetons @@mw:chemin@@)
 * + champs ACF lus par l'API REST native de WordPress (pages publiees,
 * non protegees, lues sans authentification), valides champ par champ et
 * echappes. Cache court (cache_seconds) ; WordPress indisponible : dernier
 * contenu valide. Champ absent ou invalide : valeur de reference du build
 * (_mw/content.json). Gabarit inutilisable : page statique du build.
 *
 * Reglages (generes par le build depuis mw-cms/mw-cms.json) : _mw/config.json.
 * Aucun secret, aucune base de donnees.
 */
declare(strict_types=1);

const MW_NON_EDITABLE = ['canonical', 'ctaTo', 'linkTo', 'to'];
const MW_MAX_LEN = 5000;

$cfg   = mw_json(__DIR__ . '/_mw/config.json');
$pages = []; // chemin public => nom logique
foreach (($cfg['pages'] ?? []) as $name => $p) {
    if (is_array($p) && is_string($p['path'] ?? null)) {
        $pages[$p['path']] = (string) $name;
    }
}

$uri   = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path  = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');
$query = (string) (parse_url($uri, PHP_URL_QUERY) ?? '');

// Adresses canoniques : /index.html -> /, /prestations -> /prestations/
$canon = null;
if (preg_match('#^(.*/)index\.html?$#', $path, $m)) {
    $canon = $m[1];
} elseif (!isset($pages[$path]) && isset($pages[$path . '/'])) {
    $canon = $path . '/';
}
if ($canon !== null && isset($pages[$canon])) {
    header('Location: ' . $canon . ($query !== '' ? '?' . $query : ''), true, 301);
    exit;
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');

if (!isset($pages[$path])) {
    http_response_code(404);
    mw_static(is_file(__DIR__ . '/_mw/404.tpl') ? '_mw/404.tpl' : '404.html');
    exit;
}

$html = mw_render($pages[$path], $cfg);
if ($html === null) {
    mw_static($path === '/' ? 'index.html' : trim($path, '/') . '.html');
} else {
    echo $html;
}
exit;

// --------------------------------------------------------------------- outils

function mw_static(string $file): void
{
    $p = __DIR__ . '/' . $file;
    if (strpos($file, '..') === false && is_file($p)) {
        readfile($p);
    } else {
        echo '<!DOCTYPE html><html lang="fr"><meta charset="utf-8"><title>Page introuvable</title><p><a href="/">Accueil</a></p></html>';
    }
}

/** Lit un fichier JSON ; tableau vide si absent, trop gros ou invalide. */
function mw_json(string $file): array
{
    if (!is_file($file) || !is_readable($file) || filesize($file) > 2097152) {
        return [];
    }
    $raw = file_get_contents($file);
    $data = $raw === false ? null : json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function mw_write_json(string $file, array $data): void
{
    $tmp = $file . '.tmp' . getmypid();
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json !== false && @file_put_contents($tmp, $json, LOCK_EX) !== false) {
        @rename($tmp, $file);
    }
    @unlink($tmp);
}

// --------------------------------------------------------------- WordPress

/** Champs ACF publies par page (nom logique => acf), avec cache et secours. */
function mw_wordpress(array $cfg): array
{
    $dir   = dirname(__DIR__) . '/.mw-cache';
    $file  = $dir . '/wordpress.json';
    $ttl   = max(0, (int) ($cfg['cache_seconds'] ?? 2));
    $cache = mw_json($file);
    $data  = is_array($cache['data'] ?? null) ? $cache['data'] : null;

    if ($data !== null && time() - (int) ($cache['checked'] ?? 0) < $ttl) {
        return $data;
    }
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        return $data ?? [];
    }
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    }
    // Une seule lecture de WordPress a la fois ; les autres visites servent le cache
    $lock = @fopen($dir . '/wordpress.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        return $data ?? [];
    }
    $fresh = mw_fetch($cfg);
    if ($fresh !== null) {
        $data = $fresh;
    }
    if ($data !== null) {
        // en cas d'echec : dernier contenu valide conserve, nouvel essai apres cache_seconds
        mw_write_json($file, ['checked' => time(), 'ok' => $fresh !== null, 'data' => $data]);
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    return $data ?? [];
}

/** Lecture anonyme de l'API REST : null si WordPress ne repond pas correctement. */
function mw_fetch(array $cfg): ?array
{
    $base = rtrim((string) ($cfg['wordpress'] ?? ''), '/');
    if (!preg_match('#^https?://[A-Za-z0-9.-]+(:\d+)?(/[A-Za-z0-9._/-]*)?$#', $base)) {
        return null;
    }
    $slugs = [];
    foreach (($cfg['pages'] ?? []) as $name => $p) {
        if (is_array($p) && is_string($p['slug'] ?? null)) {
            $slugs[$p['slug']] = (string) $name;
        }
    }
    if (!$slugs) {
        return null;
    }
    $url = $base . '/wp-json/wp/v2/pages?' . http_build_query([
        'slug'       => implode(',', array_keys($slugs)),
        'per_page'   => 100,
        '_fields'    => 'slug,status,content.protected,acf',
        'acf_format' => 'standard',
    ]);
    $body = mw_http_get($url);
    $list = $body === null ? null : json_decode($body, true);
    if (!is_array($list) || !array_is_list($list)) {
        return null;
    }
    $out = [];
    foreach ($list as $p) {
        // Publie et non protege par mot de passe, sinon jamais utilise
        if (!is_array($p) || ($p['status'] ?? '') !== 'publish'
            || !is_array($p['content'] ?? null) || ($p['content']['protected'] ?? true) !== false) {
            continue;
        }
        $name = $slugs[(string) ($p['slug'] ?? '')] ?? null;
        if ($name !== null && is_array($p['acf'] ?? null)) {
            $out[$name] = $p['acf'];
        }
    }
    return $out;
}

function mw_http_get(string $url): ?string
{
    $max = 2097152;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT        => 3,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
            CURLOPT_USERAGENT      => 'MW-Passerelle/1.0',
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return (is_string($body) && $code === 200 && strlen($body) <= $max) ? $body : null;
    }
    $ctx = stream_context_create(['http' => [
        'timeout' => 3, 'follow_location' => 0, 'ignore_errors' => true,
        'header' => "Accept: application/json\r\nUser-Agent: MW-Passerelle/1.0\r\n",
    ]]);
    $body = @file_get_contents($url, false, $ctx, 0, $max + 1);
    $status = $http_response_header[0] ?? '';
    return (is_string($body) && preg_match('#^HTTP/\S+ 200\b#', $status) && strlen($body) <= $max) ? $body : null;
}

/** Champs ACF -> structure du site (listes item_N, images ACF, URL relatives). */
function mw_from_acf($ref, $acf, string $origin)
{
    if (!is_array($ref)) {
        return $acf;
    }
    if (isset($ref['url'])) { // image
        if (!is_array($acf) || !is_string($acf['url'] ?? null)) {
            return null;
        }
        $url = $acf['url'];
        if ($origin !== '' && strpos($url, $origin . '/') === 0) {
            $url = substr($url, strlen($origin));
        }
        $alt = trim((string) ($acf['alt'] ?? ''));
        return [
            'url'    => $url,
            'alt'    => $alt !== '' ? $alt : (string) ($acf['title'] ?? ''),
            'width'  => $acf['width'] ?? null,
            'height' => $acf['height'] ?? null,
        ];
    }
    if (!is_array($acf)) {
        return null;
    }
    $out = [];
    if (array_is_list($ref)) {
        foreach ($ref as $i => $v) {
            $out[$i] = mw_from_acf($v, $acf['item_' . ($i + 1)] ?? ($acf[$i] ?? null), $origin);
        }
        return $out;
    }
    foreach ($ref as $k => $v) {
        $out[$k] = mw_from_acf($v, $acf[$k] ?? null, $origin);
    }
    return $out;
}

// ------------------------------------------------------------------- rendu

function mw_render(string $page, array $cfg): ?string
{
    $snapshot = mw_json(__DIR__ . '/_mw/content.json');
    $tplFile  = __DIR__ . '/_mw/' . $page . '.tpl';
    if (!isset($snapshot[$page]) || !preg_match('/^[a-z0-9_-]+$/i', $page) || !is_file($tplFile)) {
        return null;
    }
    $tpl = file_get_contents($tplFile);
    if ($tpl === false || stripos($tpl, '</head>') === false) {
        return null;
    }

    $wp = mw_wordpress($cfg);
    $origin = '';
    if (preg_match('#^(https?://[^/]+)#', (string) ($cfg['wordpress'] ?? ''), $m)) {
        $origin = $m[1];
    }
    $content = [];
    foreach ($snapshot as $name => $tree) {
        $content[$name] = mw_merge($tree, mw_from_acf($tree, $wp[$name] ?? null, $origin), (string) $name);
    }

    $map = [];
    mw_tokens($content, '', $map);
    $out = strtr($tpl, $map);
    if (strpos($out, '@@mw:') !== false) {
        return null; // gabarit et contenu desynchronises : page statique
    }
    try {
        $json = json_encode(
            $content,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
    } catch (JsonException $e) {
        return null;
    }
    $script = '<script>window.__MW_CONTENT__=' . $json . ';</script>';
    $pos = stripos($out, '</head>');
    return substr($out, 0, $pos) . $script . substr($out, $pos);
}

/** Valeur WordPress si elle a le meme type et passe la validation, sinon reference. */
function mw_merge($ref, $wp, string $key)
{
    if (is_array($ref)) {
        // Image : une URL refusee invalide toute l'image (alt et dimensions avec)
        if (isset($ref['url']) && (!is_array($wp) || mw_merge($ref['url'], $wp['url'] ?? null, 'url') === $ref['url'])) {
            return $ref;
        }
        $out = [];
        $isList = array_is_list($ref);
        foreach ($ref as $k => $v) {
            $sub = is_array($wp) && array_key_exists($k, $wp) ? $wp[$k] : null;
            $childKey = $isList ? $key : (string) $k;
            $out[$k] = (!$isList && in_array($k, MW_NON_EDITABLE, true)) ? $v : mw_merge($v, $sub, $childKey);
        }
        return $out;
    }
    if (is_int($ref)) {
        return (is_int($wp) && $wp > 0 && $wp <= 20000) ? $wp : $ref;
    }
    if (!is_string($ref) || !is_string($wp)) {
        return $ref;
    }
    // texte : UTF-8 valide, sans caracteres de controle, longueur bornee
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $wp);
    if (!is_string($v)) {
        return $ref;
    }
    $v = trim($v);
    if ($v === '' || mb_strlen($v, 'UTF-8') > MW_MAX_LEN) {
        return $ref;
    }
    if ($key === 'url') {
        $ok = preg_match('#^/(assets|cms/wp-content/uploads)/[A-Za-z0-9._/%-]+\.(jpe?g|png|webp|gif|avif)$#i', $v)
            && strpos($v, '..') === false;
        return $ok ? $v : $ref;
    }
    if ($key === 'buttonHref' || $key === 'href') {
        $ok = preg_match('#^mailto:[^\s<>"@]+@[^\s<>"@]+$#i', $v)
            || preg_match('#^tel:\+?[0-9 ().-]{4,30}$#', $v)
            || preg_match('#^https://[^\s<>"]+$#i', $v)
            || preg_match('#^/(?!/)[^\s<>"]*$#', $v);
        return $ok ? $v : $ref;
    }
    return $v;
}

/** Jetons @@mw:chemin@@ -> valeurs echappees pour le HTML (texte et attributs). */
function mw_tokens(array $node, string $prefix, array &$map): void
{
    foreach ($node as $k => $v) {
        $p = $prefix === '' ? (string) $k : $prefix . '.' . $k;
        if (is_array($v)) {
            mw_tokens($v, $p, $map);
        } else {
            $map['@@mw:' . $p . '@@'] = htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
    }
}
