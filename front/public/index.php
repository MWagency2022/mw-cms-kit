<?php
/**
 * MW Agency - passerelle de contenus WordPress (site Lovable prerendu).
 *
 * Pour chaque page : gabarit prerendu (_mw/<page>.tpl, jetons @@mw:chemin@@)
 * + champs ACF lus par l'API REST native de WordPress (pages publiees,
 * non protegees, lues sans authentification), valides champ par champ et
 * echappes. Cache court (cache_seconds, relu apres l'envoi de la page :
 * aucun visiteur n'attend WordPress) ; WordPress indisponible : dernier
 * contenu valide. Champ absent ou invalide : valeur de reference du build
 * (_mw/content.json). Gabarit inutilisable : page statique du build.
 *
 * Blog (facultatif) : liste = page du site dont la cle `posts` recoit les
 * articles publies ; article = /<blog>/<slug>/ rendu avec _mw/post.tpl
 * (contenu Gutenberg). SEO des pages et articles : Yoast (champ REST mw_seo).
 *
 * Reglages (generes par le build depuis mw-cms/mw-cms.json) : _mw/config.json.
 * Aucun secret, aucune base de donnees.
 */
declare(strict_types=1);

const MW_NON_EDITABLE = ['canonical', 'ctaTo', 'linkTo', 'to'];
const MW_MAX_LEN = 5000;
const MW_KEEP_IF_EMPTY = ['url', 'href', 'buttonHref'];
const MW_MAX_HTML = 500000;
const MW_POSTS = 24;

$cfg   = mw_json(__DIR__ . '/_mw/config.json');
$pages = []; // chemin public => nom logique
foreach (($cfg['pages'] ?? []) as $name => $p) {
    if (is_array($p) && is_string($p['path'] ?? null)) {
        $pages[$p['path']] = (string) $name;
    }
}

$blog  = is_array($cfg['blog'] ?? null) && is_string($cfg['blog']['path'] ?? null) ? $cfg['blog'] : null;

$uri   = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path  = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');
$query = (string) (parse_url($uri, PHP_URL_QUERY) ?? '');

// Adresses canoniques : /index.html -> /, /prestations -> /prestations/
$canon = null;
if (preg_match('#^(.*/)index\.html?$#', $path, $m)) {
    $canon = $m[1];
} elseif (!isset($pages[$path]) && (isset($pages[$path . '/']) || ($blog && mw_post_slug($blog, $path . '/') !== null))) {
    $canon = $path . '/';
}
if ($canon !== null && (isset($pages[$canon]) || ($blog && mw_post_slug($blog, $canon) !== null))) {
    header('Location: ' . $canon . ($query !== '' ? '?' . $query : ''), true, 301);
    exit;
}

if ($path === '/sitemap.xml') {
    mw_sitemap($cfg, $blog);
    exit;
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');

$slug = $blog ? mw_post_slug($blog, $path) : null;
if ($slug !== null && !isset($pages[$path])) {
    $html = mw_render('post', $cfg, $slug);
    if ($html !== null) {
        echo mw_srcset($html);
        exit;
    }
}
if (!isset($pages[$path])) {
    http_response_code(404);
    mw_static(is_file(__DIR__ . '/_mw/404.tpl') ? '_mw/404.tpl' : '404.html');
    exit;
}

$html = mw_render($pages[$path], $cfg);
if ($html === null) {
    mw_static($path === '/' ? 'index.html' : trim($path, '/') . '.html');
} else {
    echo mw_srcset($html);
}
exit;

/**
 * Images WordPress : srcset des tailles deja generees (meme image, meme cadrage),
 * pour que mobile et tablette chargent une image adaptee. Design inchange.
 */
function mw_srcset(string $html): string
{
    $re = '/cms/wp-content/uploads/[A-Za-z0-9._/%-]+';
    // image : srcset + sizes
    $html = (string) preg_replace_callback('#<img\\b(?![^>]*\\bsrcset=)([^>]*?)\\bsrc="(' . $re . ')"([^>]*)>#', function ($m) {
        $a = mw_srcset_attrs($m[2], 'srcset', 'sizes');
        return $a === '' ? $m[0] : '<img' . $m[1] . 'src="' . $m[2] . '"' . $a . $m[3] . '>';
    }, $html);
    // prechargement genere par React pour l'image prioritaire : memes tailles
    return (string) preg_replace_callback('#<link\\b(?![^>]*\\bimagesrcset=)([^>]*\\bas="image"[^>]*?)\\bhref="(' . $re . ')"([^>]*)>#', function ($m) {
        $a = mw_srcset_attrs($m[2], 'imageSrcSet', 'imageSizes');
        return $a === '' ? $m[0] : '<link' . $m[1] . 'href="' . $m[2] . '"' . $a . $m[3] . '>';
    }, $html);
}

/** Attributs srcset/sizes des tailles WordPress existantes d'une image ('' si aucune). */
function mw_srcset_attrs(string $src, string $setAttr, string $sizesAttr): string
{
    static $memo = [];
    if (isset($memo[$src])) {
        [$set, $chosen] = $memo[$src];
    } else {
        [$set, $chosen] = $memo[$src] = mw_srcset_list($src);
    }
    if (count($set) < 2) {
        return '';
    }
    return ' ' . $setAttr . '="' . htmlspecialchars(implode(', ', $set), ENT_QUOTES) . '" ' . $sizesAttr
        . '="(max-width: ' . $chosen . 'px) 100vw, ' . $chosen . 'px"';
}

function mw_srcset_list(string $src): array
{
    if (strpos($src, '..') !== false || !preg_match('#^(.*/)([^/]+?)(?:-(\\d+)x(\\d+))?\\.(webp|jpe?g|png)$#i', $src, $p)) {
        return [[], 0];
    }
    [$dir, $base] = [$p[1], $p[2]];
    $chosen = 0;
    $ratio = 0;
    $found = [];
    foreach ((array) glob(dirname(__DIR__) . '/cms' . substr($dir, 4) . $base . '*') as $file) {
        $name = basename((string) $file);
        if (!preg_match('#^' . preg_quote($base, '#') . '(?:-(\\d+)x(\\d+))?\\.(webp|jpe?g|png)$#i', $name, $f)) {
            continue;
        }
        if (($f[1] ?? '') !== '') {
            [$w, $h] = [(int) $f[1], (int) $f[2]];
        } else {
            $size = @getimagesize((string) $file);
            if (!$size) {
                continue;
            }
            [$w, $h] = [(int) $size[0], (int) $size[1]];
        }
        if ($dir . $name === $src) {
            $chosen = $w;
            $ratio = $h > 0 ? $w / $h : 0;
        }
        // webp prefere a largeur egale
        if (!isset($found[$w]) || strtolower((string) $f[3]) === 'webp') {
            $found[$w] = [$dir . $name, $h];
        }
    }
    $set = [];
    if ($chosen > 0 && $ratio > 0) {
        ksort($found);
        foreach ($found as $w => [$url, $h]) {
            if ($w <= $chosen && $w >= 300 && $h > 0 && abs($w / $h - $ratio) < 0.02) {
                $set[] = $url . ' ' . $w . 'w';
            }
        }
    }
    return [$set, $chosen];
}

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

/** Slug d'article si $path = <blog>/<slug>/, sinon null. */
function mw_post_slug(array $blog, string $path): ?string
{
    $re = '#^' . preg_quote((string) $blog['path'], '#') . '([a-z0-9][a-z0-9-]{0,190})/$#';
    return preg_match($re, $path, $m) ? $m[1] : null;
}

/** sitemap.xml du build + articles publies du blog. */
function mw_sitemap(array $cfg, ?array $blog): void
{
    $xml = is_file(__DIR__ . '/sitemap.xml') ? (string) file_get_contents(__DIR__ . '/sitemap.xml') : '';
    if ($xml === '' || stripos($xml, '</urlset>') === false) {
        http_response_code(404);
        exit;
    }
    // site et WordPress partagent le domaine (emplacement unique)
    if ($blog && preg_match('#^(https://[^/]+)#', (string) ($cfg['wordpress'] ?? ''), $m)) {
        $example = $m[1] . (string) ($blog['post'] ?? '');
        $xml = (string) preg_replace('#<url>\s*<loc>' . preg_quote($example, '#') . '</loc>.*?</url>#s', '', $xml);
        $add = '';
        foreach ((mw_wordpress($cfg)['_posts'] ?? []) as $p) {
            $slug = (string) ($p['slug'] ?? '');
            if (preg_match('/^[a-z0-9][a-z0-9-]{0,190}$/', $slug)) {
                $add .= '<url><loc>' . htmlspecialchars($m[1] . $blog['path'] . $slug . '/', ENT_XML1) . '</loc></url>';
            }
        }
        $pos = strripos($xml, '</urlset>');
        $xml = substr($xml, 0, $pos) . $add . substr($xml, $pos);
    }
    header('Content-Type: application/xml; charset=utf-8');
    header('Cache-Control: no-cache, must-revalidate');
    echo $xml;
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

/** Champs ACF publies par page (nom logique => acf) + articles (_posts), avec cache et secours. */
function mw_wordpress(array $cfg): array
{
    return mw_cached($cfg, 'wordpress', function () use ($cfg) {
        return mw_fetch($cfg);
    });
}

/** Lecture WordPress mise en cache (cache_seconds) ; echec : dernier contenu valide. */
function mw_cached(array $cfg, string $name, callable $fetch): array
{
    $dir   = dirname(__DIR__) . '/.mw-cache';
    $file  = $dir . '/' . $name . '.json';
    $ttl   = max(0, (int) ($cfg['cache_seconds'] ?? 2));
    $cache = mw_json($file);
    $data  = is_array($cache['data'] ?? null) ? $cache['data'] : null;

    if ($data !== null && time() - (int) ($cache['checked'] ?? 0) < $ttl) {
        return $data;
    }
    if ($data !== null) {
        // cache expire : reponse immediate avec le dernier contenu, WordPress relu apres l'envoi
        mw_after_response(function () use ($cfg, $name, $fetch) {
            mw_refresh($cfg, $name, $fetch);
        });
        return $data;
    }
    return mw_refresh($cfg, $name, $fetch) ?? [];
}

/** Taches executees apres l'envoi de la page au visiteur (PHP-FPM). */
function mw_after_response(callable $task): void
{
    static $tasks = null;
    if ($tasks === null) {
        $tasks = [];
        register_shutdown_function(function () use (&$tasks) {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            foreach ($tasks as $t) {
                $t();
            }
        });
    }
    $tasks[] = $task;
}

/** Relit WordPress et met le cache a jour ; null si rien de valide. */
function mw_refresh(array $cfg, string $name, callable $fetch): ?array
{
    $dir   = dirname(__DIR__) . '/.mw-cache';
    $file  = $dir . '/' . $name . '.json';
    $cache = mw_json($file);
    $data  = is_array($cache['data'] ?? null) ? $cache['data'] : null;
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        return $data;
    }
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    }
    // Une seule lecture de WordPress a la fois ; les autres visites servent le cache
    $lock = @fopen($dir . '/' . $name . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        return $data;
    }
    $fresh = $fetch();
    if ($fresh !== null) {
        $data = $fresh;
    }
    if ($data !== null) {
        // en cas d'echec : dernier contenu valide conserve, nouvel essai apres cache_seconds
        mw_write_json($file, ['checked' => time(), 'ok' => $fresh !== null, 'data' => $data]);
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    return $data;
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
        '_fields'    => 'slug,status,content.protected,acf,mw_seo',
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
        if ($name !== null) {
            $out[$name] = is_array($p['acf'] ?? null) ? $p['acf'] : [];
            if (is_array($p['mw_seo'] ?? null)) {
                $out[$name]['seo'] = $p['mw_seo']; // SEO = Yoast
            }
        }
    }
    if (is_array($cfg['blog'] ?? null)) {
        $body = mw_http_get($base . '/wp-json/wp/v2/posts?' . http_build_query([
            'per_page' => MW_POSTS, '_fields' => 'slug,status,content.protected,mw',
        ]));
        $posts = $body === null ? null : json_decode($body, true);
        if (!is_array($posts) || !array_is_list($posts)) {
            return null;
        }
        $out['_posts'] = array_values(array_filter($posts, 'mw_public_post'));
    }
    return $out;
}

function mw_public_post($p): bool
{
    return is_array($p) && ($p['status'] ?? '') === 'publish' && is_array($p['content'] ?? null)
        && ($p['content']['protected'] ?? true) === false;
}

/** Un article publie (cache par slug) ; null s'il n'existe pas. */
function mw_post(array $cfg, string $slug): ?array
{
    $base = rtrim((string) ($cfg['wordpress'] ?? ''), '/');
    $got = mw_cached($cfg, 'post-' . $slug, function () use ($base, $slug) {
        $body = mw_http_get($base . '/wp-json/wp/v2/posts?' . http_build_query([
            'slug' => $slug, '_fields' => 'slug,status,content,mw,mw_seo',
        ]));
        $list = $body === null ? null : json_decode($body, true);
        if (!is_array($list) || !array_is_list($list)) {
            return null;
        }
        return ['post' => mw_public_post($list[0] ?? null) ? $list[0] : null];
    });
    return is_array($got['post'] ?? null) ? $got['post'] : null;
}

/** Article WordPress -> structure d'un element de liste ou de l'article du site. */
function mw_post_source(array $p, string $blogPath): array
{
    $mw = is_array($p['mw'] ?? null) ? $p['mw'] : [];
    $seo = is_array($p['mw_seo'] ?? null) ? $p['mw_seo'] : [];
    $title = (string) ($mw['title'] ?? '');
    $excerpt = (string) ($mw['excerpt'] ?? '');
    return [
        'title'   => $title,
        'date'    => (string) ($mw['date'] ?? ''),
        'excerpt' => $excerpt,
        'href'    => $blogPath . (string) ($p['slug'] ?? '') . '/',
        'image'   => is_array($mw['image'] ?? null) ? $mw['image'] : null,
        'html'    => (string) ($p['content']['rendered'] ?? ''),
        'seo'     => [
            'title'       => ($seo['title'] ?? '') !== '' ? $seo['title'] : $title,
            'description' => ($seo['description'] ?? '') !== '' ? $seo['description'] : $excerpt,
        ],
    ];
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
        // taille WordPress (WebP) la plus petite couvrant la taille d'origine du site
        $url = $acf['url'];
        $w = $acf['width'] ?? null;
        $h = $acf['height'] ?? null;
        $want = (int) ($ref['width'] ?? 0);
        $best = PHP_INT_MAX;
        foreach ((is_array($acf['sizes'] ?? null) ? $acf['sizes'] : []) as $size => $src) {
            $sw = (int) ($acf['sizes'][$size . '-width'] ?? 0);
            if (is_string($src) && !str_ends_with((string) $size, '-width') && !str_ends_with((string) $size, '-height')
                && $sw >= $want && $sw < $best && $sw < (int) $w) {
                $best = $sw;
                $url = $src;
                $w = $sw;
                $h = (int) ($acf['sizes'][$size . '-height'] ?? $h);
            }
        }
        if ($origin !== '' && strpos($url, $origin . '/') === 0) {
            $url = substr($url, strlen($origin));
        }
        $alt = trim((string) ($acf['alt'] ?? ''));
        return [
            'url'    => $url,
            'alt'    => $alt !== '' ? $alt : (string) ($acf['title'] ?? ''),
            'width'  => $w,
            'height' => $h,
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

function mw_render(string $page, array $cfg, ?string $slug = null): ?string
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

    $blog = is_array($cfg['blog'] ?? null) ? $cfg['blog'] : null;
    $list = $blog ? (string) ($blog['page'] ?? '') : '';
    if ($blog && is_array($snapshot[$list]['posts'][0] ?? null)) {
        $ref = $snapshot[$list]['posts'][0];
        $content[$list]['posts'] = [];
        foreach (($wp['_posts'] ?? []) as $p) {
            $src = mw_post_source($p, (string) $blog['path']);
            $content[$list]['posts'][] = mw_merge($ref, mw_from_acf($ref, $src, $origin), 'posts');
        }
        $tpl = mw_repeat($tpl, $list . '.posts', count($content[$list]['posts']));
    }
    if ($page === 'post') {
        $p = ($blog && $slug !== null && is_array($snapshot['post'] ?? null)) ? mw_post($cfg, $slug) : null;
        if ($p === null) {
            return null;
        }
        $ref = $snapshot['post'];
        $content['post'] = mw_merge($ref, mw_from_acf($ref, mw_post_source($p, (string) $blog['path']), $origin), 'post');
        // adresse canonique de l'article (et og:url) : non modifiable, ecrite en clair dans le gabarit
        if (preg_match('#^(https://[^/]+)#', (string) ($cfg['wordpress'] ?? ''), $m) && is_string($blog['post'] ?? null)) {
            $tpl = str_replace($m[1] . $blog['post'], $m[1] . $blog['path'] . $slug . '/', $tpl);
            $content['post']['seo']['canonical'] = $m[1] . $blog['path'] . $slug . '/';
        }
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
    if ($key === 'html') {
        return ($v !== '' && strlen($v) <= MW_MAX_HTML) ? $v : $ref;
    }
    if ($v === '') {
        // champ volontairement vide dans WordPress : respecte (sauf adresses)
        return in_array($key, MW_KEEP_IF_EMPTY, true) ? $ref : '';
    }
    if (mb_strlen($v, 'UTF-8') > MW_MAX_LEN) {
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

/** Liste du blog : l'element data-mw-repeat de l'exemple est repete pour chaque article. */
function mw_repeat(string $tpl, string $key, int $n): string
{
    $first = true;
    $re = '#<([a-z][a-z0-9]*)\b[^>]*\sdata-mw-repeat\b[^>]*>.*?</\1>#s';
    return (string) preg_replace_callback($re, function ($m) use (&$first, $key, $n) {
        if (strpos($m[0], '@@mw:' . $key . '.') === false) {
            return $m[0];
        }
        if (!$first) {
            return ''; // autres exemples
        }
        $first = false;
        $out = '';
        for ($i = 0; $i < $n; $i++) {
            $out .= preg_replace('#@@mw:' . preg_quote($key, '#') . '\.\d+\.#', '@@mw:' . $key . '.' . $i . '.', $m[0]);
        }
        return $out;
    }, $tpl);
}

/** Jetons @@mw:chemin@@ -> valeurs echappees pour le HTML (texte et attributs) ; `html` = contenu Gutenberg. */
function mw_tokens(array $node, string $prefix, array &$map): void
{
    foreach ($node as $k => $v) {
        $p = $prefix === '' ? (string) $k : $prefix . '.' . $k;
        if (is_array($v)) {
            mw_tokens($v, $p, $map);
        } else {
            $map['@@mw:' . $p . '@@'] = $k === 'html' ? (string) $v
                : htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
    }
}
