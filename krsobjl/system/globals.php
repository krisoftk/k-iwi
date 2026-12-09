<?php
/**
 * Paths and URLs of the installation: the only place that defines them,
 * for every entry point. Nothing here is written by the installer.
 *
 * - Filesystem paths come from where this file is (<root>/krsobjl/system/),
 *   so the installation can be moved or copied without editing anything.
 * - URLs come from config/installed.ini, written by the installer, never from
 *   the request: the Host header is chosen by whoever sends the request, and
 *   links and redirects built from it could point anywhere.
 *
 * The entry point says which area it is before including this file:
 *
 *   define('KIWI_AREA', 'admin');   // 'site' (default), 'admin', 'cli', 'install'
 *
 * KIWI_INSTALLED tells whether the installation is done (false: the entry
 * points send to the installer). The installer defines its URLs itself,
 * from the request it's opened with.
 */

// version of the framework, shown in the admin's footer (one place for
// every entry point: change it with each release)
define('VERSION', '2.0.0-beta.1');

if (!defined('KIWI_AREA')) {
	define('KIWI_AREA', 'site');
}

// ------------------------------------------------------------------ paths

define('DIR_BASE', rtrim(str_replace('\\', '/', dirname(__DIR__, 2)), '/') . '/');

define('DIR_LIBRARY',    DIR_BASE . 'krsobjl/');
define('DIR_MODULE',     DIR_BASE . 'krsobjm/');
define('DIR_PUBLIC',     DIR_BASE . 'krsobjp/');
define('DIR_JAVASCRIPT', DIR_PUBLIC . 'js/');
define('DIR_CSS',        DIR_PUBLIC . 'css/');
define('DIR_LOGS',       DIR_BASE . 'logs/');
define('DIR_CONFIG',     DIR_BASE . 'config/');
define('DIR_SESSIONS',   DIR_BASE . 'sessions/');

switch (KIWI_AREA) {
	case 'admin':
		define('DIR_TEMPLATE', DIR_MODULE . 'admin/view/themes/');
		define('DIR_THEMES', DIR_PUBLIC . 'themes/admin/');
		define('INDEX', 'admin.php');
		break;
	case 'install':
		define('DIR_TEMPLATE', DIR_MODULE . 'install/view/themes/');
		define('DIR_THEMES', DIR_PUBLIC . 'themes/');
		define('INDEX', 'install/index.php');
		break;
	default:
		define('DIR_TEMPLATE', DIR_MODULE . 'standard/view/themes/');
		define('DIR_THEMES', DIR_PUBLIC . 'themes/');
		define('INDEX', 'index.php');
		break;
}

// ------------------------------------------------------------------ installation

/**
 * The URLs of the public folder (krsobjp/, the DocumentRoot), http and https:
 * from config/installed.ini, or from the krsobjp/globals.php that the
 * installers before 2.0 wrote, until tools/upgrade.php replaces it with
 * installed.ini. null if the installation isn't done.
 */
function kiwi_installation_urls() {
	$http = $https = '';

	if (is_file(DIR_CONFIG . 'installed.ini')) {
		$ini = parse_ini_file(DIR_CONFIG . 'installed.ini');

		if ($ini) {
			$http = isset($ini['installation.url_http']) ? (string) $ini['installation.url_http'] : '';
			$https = isset($ini['installation.url_https']) ? (string) $ini['installation.url_https'] : '';
		}
	} elseif (is_file(DIR_PUBLIC . 'globals.php')) {
		// read as text, not included: it would define every constant again
		$legacy = (string) file_get_contents(DIR_PUBLIC . 'globals.php');

		if (preg_match("/define\('HTTP_SERVER',\s*'([^']*)'\)/", $legacy, $match)) {
			$http = $match[1];
		}

		if (preg_match("/define\('HTTPS_SERVER',\s*'([^']*)'\)/", $legacy, $match)) {
			$https = $match[1];
		}
	}

	if (!kiwi_valid_base_url($http)) {
		return null;
	}

	if (!kiwi_valid_base_url($https)) {
		$https = preg_replace('#^http://#i', 'https://', $http);
	}

	return array('http' => kiwi_slash($http), 'https' => kiwi_slash($https));
}

// an absolute http(s) URL: host (and port) of letters, digits, dots and
// dashes, a path of plain URL characters, no query or fragment. Nothing that
// could break config/installed.ini or a header.
function kiwi_valid_base_url($url) {
	return (bool) preg_match('#^https?://[a-z0-9.-]+(:[0-9]{1,5})?(/[a-z0-9._~%/-]*)?$#i', (string) $url);
}

function kiwi_slash($url) {
	return rtrim($url, '/') . '/';
}

if (KIWI_AREA !== 'install') {
	$kiwi_urls = kiwi_installation_urls();

	define('KIWI_INSTALLED', $kiwi_urls !== null);

	if ($kiwi_urls === null) {
		$kiwi_urls = array('http' => '', 'https' => '');
	}

	$kiwi_themes = 'themes/' . (KIWI_AREA === 'admin' ? 'admin/' : '');

	define('HTTP_SERVER',  $kiwi_urls['http']);
	define('HTTP_PUBLIC',  $kiwi_urls['http']);
	define('HTTP_THEMES',  $kiwi_urls['http'] . $kiwi_themes);
	define('HTTPS_SERVER', $kiwi_urls['https']);
	define('HTTPS_PUBLIC', $kiwi_urls['https']);
	define('HTTPS_THEMES', $kiwi_urls['https'] . $kiwi_themes);

	unset($kiwi_urls, $kiwi_themes);
}
?>
