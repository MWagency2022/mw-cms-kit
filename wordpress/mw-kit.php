<?php
/**
 * Plugin Name: MW CMS kit
 * Description: WordPress headless MW Agency : champs du site, pages, remplissage initial, droits du client, images WebP, durcissement.
 * Version: 1.0.0
 * Author: MW Agency
 *
 * Depose par le workflow "MW CMS" (MWagency2022/mw-cms-kit). Ne pas modifier
 * sur le serveur : la source de verite est le depot du kit.
 *
 * Le site public (front/, publie par deploy@v2) est voisin de WordPress (cms/).
 * Tout ce que l'extension lit vient de front/_mw/, genere a chaque build :
 *   config.json  pages du site (chemin, slug, libelle)
 *   acf.json     groupes de champs ACF (structure du site)
 *   content.json contenus de reference (ceux du projet Lovable)
 * Une modification de structure dans Lovable + redeploiement = champs a jour,
 * sans import : les nouveaux champs sont remplis, les autres jamais ecrases.
 */

if (!defined('ABSPATH')) {
	exit;
}

/* ---------------------------------------------------------------------
 * 0. Lecture de front/_mw/
 * ------------------------------------------------------------------- */
function mw_kit_front(): string {
	return defined('MW_KIT_FRONT') ? rtrim(MW_KIT_FRONT, '/') : dirname(rtrim(ABSPATH, '/')) . '/front';
}

function mw_kit_json(string $name): array {
	static $cache = [];
	if (!isset($cache[$name])) {
		$file = mw_kit_front() . '/_mw/' . $name;
		$data = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;
		$cache[$name] = is_array($data) ? $data : [];
	}
	return $cache[$name];
}

/** Pages du site : nom => [path, slug, label]. */
function mw_kit_pages(): array {
	$pages = mw_kit_json('config.json')['pages'] ?? [];
	return is_array($pages) ? $pages : [];
}

function mw_kit_page_id(string $slug): int {
	if ($slug === '') {
		return 0;
	}
	$page = get_page_by_path($slug, OBJECT, 'page');
	return $page ? (int) $page->ID : 0;
}

/** Page structurelle = page du site Lovable (supprimer = casser le site). */
function mw_kit_is_structural(int $post_id): bool {
	static $ids = null;
	if ($ids === null) {
		$ids = [];
		foreach (mw_kit_pages() as $page) {
			$id = mw_kit_page_id((string) ($page['slug'] ?? ''));
			if ($id) {
				$ids[$id] = true;
			}
		}
	}
	return isset($ids[$post_id]);
}

/* ---------------------------------------------------------------------
 * 1. Champs ACF (gratuit) : declares depuis acf.json, sans base ni import
 * ------------------------------------------------------------------- */
add_action('acf/init', function () {
	if (!function_exists('acf_add_local_field_group')) {
		return;
	}
	foreach (mw_kit_json('acf.json') as $group) {
		$id = mw_kit_page_id((string) ($group['mw_page_slug'] ?? ''));
		if (!$id || empty($group['key'])) {
			continue;
		}
		$group['location'] = [[['param' => 'page', 'operator' => '==', 'value' => (string) $id]]];
		acf_add_local_field_group($group);
	}
});

/* ---------------------------------------------------------------------
 * 2. Pages + remplissage initial
 *    Un champ jamais initialise (aucune valeur en base) recoit le contenu du
 *    site Lovable ; un champ existant, meme vide (vide volontairement par le
 *    client), n'est jamais modifie.
 * ------------------------------------------------------------------- */
function mw_kit_sync(bool $force = false): array {
	$content = mw_kit_json('content.json');
	$groups = mw_kit_json('acf.json');
	$pages = mw_kit_pages();
	if (!$content || !$groups || !$pages) {
		return ['erreur' => 'front/_mw/ introuvable ou incomplet (site deploye avec le kit ?)'];
	}
	$hash = md5((string) wp_json_encode([$content, $groups, $pages]));
	if (!$force && get_option('mw_kit_sync') === $hash) {
		return ['inchange' => true];
	}
	$report = ['pages_creees' => 0, 'champs_remplis' => 0, 'medias_importes' => 0];
	foreach ($pages as $name => $page) {
		$slug = (string) ($page['slug'] ?? '');
		$id = mw_kit_page_id($slug);
		if (!$id) {
			$id = wp_insert_post([
				'post_type' => 'page',
				'post_status' => 'publish',
				'post_title' => (string) ($page['label'] ?? $name),
				'post_name' => $slug,
			], true);
			if (is_wp_error($id) || !$id) {
				continue;
			}
			$report['pages_creees']++;
		}
		foreach ($groups as $group) {
			if (($group['mw_page'] ?? '') === $name) {
				mw_kit_fill((int) $id, $group['fields'] ?? [], $content[$name] ?? null, '', $report);
			}
		}
		mw_kit_seed_seo((int) $id, $content[$name]['seo'] ?? [], $report);
	}
	update_option('mw_kit_sync', $hash, false);
	return $report;
}

function mw_kit_fill(int $id, array $fields, $values, string $prefix, array &$report): void {
	foreach ($fields as $field) {
		$name = (string) ($field['name'] ?? '');
		$type = (string) ($field['type'] ?? '');
		if ($name === '' || $type === 'tab') {
			continue;
		}
		if (is_array($values) && array_is_list($values) && preg_match('/^item_(\d+)$/', $name, $m)) {
			$value = $values[(int) $m[1] - 1] ?? null; // liste du site = groupe item_1..item_N
		} else {
			$value = is_array($values) ? ($values[$name] ?? null) : null;
		}
		$key = $prefix . $name;
		if ($type === 'group') {
			if (!metadata_exists('post', $id, $key)) {
				update_post_meta($id, $key, '');
				update_post_meta($id, '_' . $key, $field['key']);
			}
			mw_kit_fill($id, $field['sub_fields'] ?? [], $value, $key . '_', $report);
			continue;
		}
		if ($value === null || metadata_exists('post', $id, $key)) {
			continue; // deja initialise : la valeur du client fait foi
		}
		if ($type === 'image') {
			$value = is_array($value) ? mw_kit_media((string) ($value['url'] ?? ''), (string) ($value['alt'] ?? ''), $report) : 0;
			if (!$value) {
				continue;
			}
		}
		if (!is_scalar($value)) {
			continue;
		}
		update_post_meta($id, $key, wp_slash((string) $value));
		update_post_meta($id, '_' . $key, $field['key']);
		$report['champs_remplis']++;
	}
}

/** SEO de la page = Yoast (un seul endroit). Jamais initialise : valeur de
 * l'ancien champ ACF s'il existe, sinon celle du site Lovable. */
function mw_kit_seed_seo(int $id, $seo, array &$report): void {
	$map = ['title' => ['_yoast_wpseo_title', 'seo_title'], 'description' => ['_yoast_wpseo_metadesc', 'seo_description']];
	foreach ($map as $k => [$meta, $old]) {
		if (metadata_exists('post', $id, $meta)) {
			continue;
		}
		$v = (string) get_post_meta($id, $old, true);
		if ($v === '' && is_array($seo)) {
			$v = (string) ($seo[$k] ?? '');
		}
		if ($v !== '') {
			update_post_meta($id, $meta, wp_slash($v));
			$report['champs_remplis']++;
		}
	}
}

/** Image du site (front/assets/...) -> mediatheque, une seule fois par fichier. */
function mw_kit_media(string $url, string $alt, array &$report): int {
	if (!preg_match('#^/[A-Za-z0-9/_.-]+\.(jpe?g|png|webp|gif|svg)$#i', $url) || strpos($url, '..') !== false) {
		return 0;
	}
	$map = get_option('mw_kit_media', []);
	$map = is_array($map) ? $map : [];
	if (!empty($map[$url]) && get_post((int) $map[$url])) {
		return (int) $map[$url];
	}
	$source = mw_kit_front() . $url;
	if (!is_file($source)) {
		return 0;
	}
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$tmp = wp_tempnam(basename($source));
	if (!$tmp || !copy($source, $tmp)) {
		return 0;
	}
	// nom lisible : retire l'empreinte ajoutee par le build (hero-AbC123xy.jpg -> hero.jpg)
	$name = preg_replace('/-[A-Za-z0-9_]{8}(\.[a-z0-9]+)$/i', '$1', basename($source));
	$attachment = media_handle_sideload(['name' => $name, 'tmp_name' => $tmp], 0);
	if (is_wp_error($attachment)) {
		@unlink($tmp);
		return 0;
	}
	if ($alt !== '') {
		update_post_meta($attachment, '_wp_attachment_image_alt', wp_slash($alt));
	}
	$map[$url] = (int) $attachment;
	update_option('mw_kit_media', $map, false);
	$report['medias_importes']++;
	return (int) $attachment;
}

/* Apres un redeploiement qui change la structure : synchronisation automatique
 * a la prochaine visite de l'administration (comparaison d'empreinte, rapide). */
add_action('admin_init', function () {
	if (current_user_can('edit_pages') && !wp_doing_ajax()) {
		mw_kit_sync();
	}
});

/* ---------------------------------------------------------------------
 * 2b. API REST pour la passerelle : SEO Yoast (pages, articles) et donnees
 *     d'article (titre, date, extrait, image a la une en taille "large")
 * ------------------------------------------------------------------- */
function mw_kit_seo(int $id): array {
	$post = get_post($id);
	$out = [];
	foreach (['title' => '_yoast_wpseo_title', 'description' => '_yoast_wpseo_metadesc'] as $k => $meta) {
		$v = (string) get_post_meta($id, $meta, true);
		if ($v !== '' && function_exists('wpseo_replace_vars')) {
			$v = (string) wpseo_replace_vars($v, $post);
		}
		$out[$k] = trim(html_entity_decode(wp_strip_all_tags($v), ENT_QUOTES, 'UTF-8'));
	}
	return $out;
}

function mw_kit_post(int $id): array {
	$image = [];
	$thumb = (int) get_post_thumbnail_id($id);
	$src = $thumb ? wp_get_attachment_image_src($thumb, 'large') : false;
	if ($src) {
		$image = ['url' => $src[0], 'alt' => (string) get_post_meta($thumb, '_wp_attachment_image_alt', true), 'width' => (int) $src[1], 'height' => (int) $src[2]];
	}
	return [
		'title' => html_entity_decode(get_the_title($id), ENT_QUOTES, 'UTF-8'),
		'date' => (string) get_the_date('', $id),
		'excerpt' => trim(html_entity_decode(wp_strip_all_tags(get_the_excerpt($id)), ENT_QUOTES, 'UTF-8')),
		'image' => $image,
	];
}

add_action('rest_api_init', function () {
	foreach (['page', 'post'] as $type) {
		register_rest_field($type, 'mw_seo', ['get_callback' => function ($p) {
			return mw_kit_seo((int) $p['id']);
		}]);
	}
	register_rest_field('post', 'mw', ['get_callback' => function ($p) {
		return mw_kit_post((int) $p['id']);
	}]);
});

/* Liens "Voir" de l'administration : adresses du site public. */
function mw_kit_blog_path(): string {
	$blog = mw_kit_json('config.json')['blog'] ?? null;
	return is_array($blog) && is_string($blog['path'] ?? null) ? $blog['path'] : '';
}
add_filter('post_link', function (string $url, $post): string {
	$path = mw_kit_blog_path();
	return ($path !== '' && $post->post_status === 'publish') ? mw_kit_public_url($path . $post->post_name . '/') : $url;
}, 10, 2);
add_filter('page_link', function (string $url, int $id): string {
	foreach (mw_kit_pages() as $page) {
		if (mw_kit_page_id((string) ($page['slug'] ?? '')) === $id) {
			return mw_kit_public_url((string) $page['path']);
		}
	}
	return $url;
}, 10, 2);

/* ---------------------------------------------------------------------
 * 3. Droits du client (roles natifs)
 *    - compte client (Editeur) : ni creation de pages, ni suppression des pages
 *      du site, ni changement d'adresse ou de statut ;
 *    - administrateurs : tous les droits ;
 *    - articles du blog : inchanges (Gutenberg).
 * ------------------------------------------------------------------- */
add_filter('register_post_type_args', function (array $args, string $type): array {
	if ($type === 'page') {
		$args['capabilities'] = ($args['capabilities'] ?? []) + ['create_posts' => 'manage_options'];
	}
	return $args;
}, 10, 2);

add_filter('map_meta_cap', function (array $caps, string $cap, int $user_id, array $args): array {
	// compte client uniquement : les administrateurs gardent tous leurs droits
	if (in_array($cap, ['delete_post', 'delete_page'], true) && !empty($args[0])
		&& !user_can($user_id, 'manage_options') && mw_kit_is_structural((int) $args[0])) {
		return ['do_not_allow'];
	}
	return $caps;
}, 10, 4);

add_filter('wp_insert_post_data', function (array $data, array $postarr): array {
	$id = (int) ($postarr['ID'] ?? 0);
	if ($id && mw_kit_is_structural($id) && !current_user_can('manage_options')) {
		$old = get_post($id);
		if ($old) {
			$data['post_name'] = $old->post_name;
			$data['post_status'] = $old->post_status;
			$data['post_password'] = $old->post_password;
		}
	}
	return $data;
}, 10, 2);

/* Pages du site : uniquement les champs (pas de double interface Gutenberg). */
add_filter('use_block_editor_for_post', function (bool $use, $post): bool {
	return ($post && mw_kit_is_structural((int) $post->ID)) ? false : $use;
}, 10, 2);
add_action('admin_init', function () {
	$id = (int) ($_GET['post'] ?? 0);
	if ($id && mw_kit_is_structural($id)) {
		remove_post_type_support('page', 'editor');
		remove_post_type_support('page', 'thumbnail');
		remove_post_type_support('page', 'excerpt');
		remove_post_type_support('page', 'comments');
	}
});

/* ---------------------------------------------------------------------
 * 3b. Cache du site vide a chaque modification (publication, depublication,
 *     suppression) : le site affiche immediatement l'etat de WordPress.
 * ------------------------------------------------------------------- */
function mw_kit_purge(): void {
	foreach ((array) glob(dirname(mw_kit_front()) . '/.mw-cache/*.json') as $f) {
		@unlink($f);
	}
}
foreach (['save_post', 'deleted_post', 'trashed_post', 'transition_post_status', 'edit_attachment', 'acf/save_post'] as $hook) {
	add_action($hook, 'mw_kit_purge');
}

/* ---------------------------------------------------------------------
 * 4. Images : tailles generees en WebP si le serveur le permet
 * ------------------------------------------------------------------- */
add_filter('image_editor_output_format', function (array $formats): array {
	static $webp = null;
	if ($webp === null) {
		$webp = false;
		$webp = wp_image_editor_supports(['mime_type' => 'image/webp']);
	}
	if ($webp) {
		$formats['image/jpeg'] = 'image/webp';
		$formats['image/png'] = 'image/webp';
	}
	return $formats;
});

/* ---------------------------------------------------------------------
 * 5. Headless : aucune page publique WordPress, durcissement
 * ------------------------------------------------------------------- */
function mw_kit_public_url(string $path = '/'): string {
	$home = defined('MW_PUBLIC_URL') ? MW_PUBLIC_URL : preg_replace('#/cms/?$#', '', home_url());
	return rtrim($home, '/') . '/' . ltrim($path, '/');
}

add_action('template_redirect', function () {
	if (is_user_logged_in() && (is_preview() || isset($_GET['preview']))) {
		return;
	}
	wp_redirect(mw_kit_public_url('/'), 301, 'MW Agency');
	exit;
}, 0);

add_filter('wp_robots', function (array $robots): array {
	$robots['noindex'] = true;
	$robots['nofollow'] = true;
	return $robots;
});
foreach (['login_init', 'admin_init'] as $hook) {
	add_action($hook, function () {
		header('X-Robots-Tag: noindex, nofollow', true);
	});
}

add_filter('xmlrpc_enabled', '__return_false');
add_filter('xmlrpc_methods', '__return_empty_array');
remove_action('wp_head', 'rsd_link');
remove_action('wp_head', 'wp_generator');
add_filter('the_generator', '__return_empty_string');
add_filter('login_errors', function () {
	return 'Identifiants incorrects.';
});
add_filter('comments_open', '__return_false', 20);
add_filter('pings_open', '__return_false', 20);

/* Pas d'enumeration des comptes via l'API REST pour les visiteurs anonymes. */
add_filter('rest_endpoints', function (array $endpoints): array {
	if (is_user_logged_in()) {
		return $endpoints;
	}
	foreach (array_keys($endpoints) as $route) {
		if (strpos($route, '/wp/v2/users') === 0) {
			unset($endpoints[$route]);
		}
	}
	return $endpoints;
});

if (defined('MW_MAIL_FROM')) {
	add_filter('wp_mail_from', function () {
		return MW_MAIL_FROM;
	});
	add_action('phpmailer_init', function ($phpmailer) {
		$phpmailer->Sender = MW_MAIL_FROM;
	});
}

/* Reglages initiaux, une seule fois. */
add_action('init', function () {
	if (wp_installing() || !is_blog_installed() || get_option('mw_kit_setup') === '1') {
		return;
	}
	update_option('permalink_structure', '/%postname%/');
	update_option('default_comment_status', 'closed');
	update_option('default_ping_status', 'closed');
	update_option('blog_public', '0');
	update_option('users_can_register', '0');
	update_option('timezone_string', 'Europe/Zurich');
	update_option('date_format', 'j F Y');
	flush_rewrite_rules(false);
	update_option('mw_kit_setup', '1');
}, 99);
