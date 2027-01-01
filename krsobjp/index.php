<?php
/**
 * Copyright (c) 2014 Krisoft S.r.l..
 * All rights reserved. This program and the accompanying materials
 * are made available under the terms of the GNU Public License v3.0
 * which accompanies this distribution, and is available at
 * http://www.gnu.org/licenses/gpl.html
 * 
 * Contributors:
 *     Krisoft S.r.l. - initial API and implementation
 */


// Paths and URLs (URLs from config/installed.ini, written by the installer)
define('KIWI_AREA', 'site');
require_once(dirname(__DIR__) . '/krsobjl/system/globals.php');

// Install
if (!KIWI_INSTALLED) {
	header('Location: install/index.php');
	exit;
}

// Application Management
require_once(DIR_LIBRARY . 'common/application_management.php');
set_exception_handler('exception_handler');
register_shutdown_function('shutdown_handler');

// Startup
require_once(DIR_LIBRARY . 'common/bootstrap.php');

// Registry
$registry = new Registry();

// Loader
$loader = new Loader($registry);
$registry->set('load', $loader);

// Config
$config = new Config();
$registry->set('config', $config);

$config->load('config');

// Behind a reverse proxy listed in setting.trusted_proxies: real client
// address and https from its X-Forwarded-* headers (before Request,
// the session and anything else reads $_SERVER)
apply_trusted_proxies($config->get('setting.trusted_proxies'));

// Database (database.sql_mode, if set, for every MySQL connection)
KPDO::setSqlMode($config->get('database.sql_mode'));
$db = new KPDO($config->get('database.driver'), $config->get('database.host'), $config->get('database.port'), $config->get('database.user'), $config->get('database.password'), $config->get('database.name'));
$registry->set('db', $db);

// Schema: the registered tables and their columns ($this->schema), read on first use
$registry->set('schema', new SchemaRepository($registry));

// ORM: the rows of the registered tables ($this->orm), on top of the schema
$registry->set('orm', new Orm($registry));

// Settings
$config->set('config_url', HTTP_SERVER);
$config->set('config_ssl', HTTPS_SERVER);

// The admin's own host (setting.admin_host) serves only the admin: a page of
// the site there would share the admin's origin again
if (is_admin_host($config->get('setting.admin_host'))) {
	http_response_code(404);
	exit;
}

// Url
$url = new Url($config->get('config_url'), $config->get('setting.use_ssl') ? $config->get('config_ssl') : $config->get('config_url'));
$registry->set('url', $url);

// Log
$log = new Log($config->get('setting.file_log'));
$registry->set('log', $log);

// SQL written by hand in the modules: sql.policy of config.ini (see SqlGuard)
SqlGuard::fromConfig($config, function ($message) use ($log) {
	$log->write($message);
});

function error_handler($errno, $errstr, $errfile, $errline) {
	if (!error_reporting()) {
		return true;
	}
	
	global $log, $config;

	switch ($errno) {
		case E_NOTICE:
		case E_USER_NOTICE:
			$error = 'Notice';
			break;
		case E_WARNING:
		case E_USER_WARNING:
			$error = 'Warning';
			break;
		case E_ERROR:
		case E_USER_ERROR:
			$error = 'Fatal Error';
			break;
		case E_DEPRECATED:
		case E_USER_DEPRECATED:
			$error = 'Deprecated';
			break;
		default:
			$error = 'Unknown';
		break;
	}

	if ($config->get('setting.error_display')) {
		echo '<b>' . $error . '</b>: ' . $errstr . ' in <b>' . $errfile . '</b> on line <b>' . $errline . '</b>';
	}

	if ($config->get('setting.error_log')) {
		$log->write('PHP ' . $error . ':  ' . $errstr . ' in ' . $errfile . ' on line ' . $errline);
	}

	return true;
}

// Error Handler
set_error_handler('error_handler');

// Request
$request = new Request();
$registry->set('request', $request);

// Response
$response = new Response();
$response->addHeader('Content-Type: text/html; charset=utf-8');

// Security headers, sent right away so they also apply to redirects
// (which exit before Response::output): no MIME sniffing, pages can't be
// framed by other sites (clickjacking) and the Referer only towards this
// site, because the admin URLs contain the session token.
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');

// A Content-Security-Policy limited to what doesn't need the inline
// scripts and onclick attributes to go (the pages and the generated modules
// use them everywhere): no <base> pointing elsewhere, no plugins, forms only
// towards this site, framing only by this site.
header("Content-Security-Policy: base-uri 'self'; object-src 'none'; form-action 'self'; frame-ancestors 'self'");

// HSTS: once the browser has seen it over https, it never uses plain http
// for this site again (no downgrade on a hostile network). Only with
// setting.use_ssl on and on an https request, so a site without a
// certificate isn't locked out.
if ($config->get('setting.use_ssl') && isset($_SERVER['HTTPS']) && in_array(strtolower($_SERVER['HTTPS']), array('on', '1'))) {
	header('Strict-Transport-Security: max-age=31536000');
}
$response->setCompression($config->get(('setting.compression')));
$registry->set('response', $response);

// Session
if ($config->get('setting.use_session_db') == '1') {
	$session = new SessionDB($config->get('setting.timeout'));
} else {
	$session = new SessionCookie($config->get('setting.timeout'));
}
$registry->set('session', $session);

// Auth
$auth = new Auth($registry);
$registry->set('auth', $auth);

// Document
$registry->set('document', new Document());

// User
$user = new User($registry);
$registry->set('user', $user);

// API key (machine-to-machine calls: module APIs, the scheduler's cron).
// Authenticates this request only, without touching the session.
if (isset($request->server['HTTP_X_API_KEY'])) {
	$user->loginByApiKey($request->server['HTTP_X_API_KEY']);
} elseif (isset($request->post['api_key'])) {
	$user->loginByApiKey($request->post['api_key']);
} elseif (isset($request->get['api_key'])) {
	// Not in the URL: it would end up in the web server's access logs,
	// in proxies and in the browser history. A key sent there is treated as
	// an invalid one (401), so whoever still uses it notices.
	$user->loginByApiKey('');
}

// Language: the one chosen by the user (krs_users.LANGUAGE), otherwise
// setting.language from config.ini. The config.ini language is also the
// fallback for the files and phrases the user's language lacks (in this
// module or in another one). The browser doesn't count: the language belongs to the user.
$loader->model('common/language');

$languages = $registry->get('model_common_language')->getLanguages();

$default_language = Language::choose($languages, array($config->get('setting.language')));
$user_language = Language::choose($languages, array($user->getLanguage(), $default_language['code']));

$config->set('config_language_id', $user_language['id']);
$config->set('config_language', $user_language['code']);

$language = new Language($user_language, $default_language);
$language->loadMain('standard');
$registry->set('language', $language);

// Front Controller
$controller = new Front($registry);

// Login required everywhere except the pages leading to the login
$controller->addPreAction(new Action('standard/home/login'));

// Check session status
if (!$auth->auth_check_user_and_timeout()) {
	
	if(!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
		$action = new Action('error/timeout/kajax');
	} else {
		$action = new Action('error/timeout');
	}

} else {
	$session->data['time_start'] = time();
	
	// Router
	if (isset($request->get['route'])) {
		if (isset($request->get['pattern'])) {
			// "Direct" programs of the menu (krs_progs.PATTERN): files included
			// as they are. The route comes from outside, so only a file inside
			// DIR_MODULE is included, matching a registered direct program the
			// user has permission on, as in the menu: without these checks
			// anyone could read any file of the server (e.g.
			// ../config/config.ini) or run other people's programs.
			$direct = realpath(DIR_MODULE . $request->get['route']);

			if ($user->isLogged() && $direct && strpos($direct, realpath(DIR_MODULE) . DIRECTORY_SEPARATOR) === 0) {
				$loader->model('standard/menu');

				$prog = $registry->get('model_standard_menu')->find_direct_prog($request->get['route']);

				// a POST also needs the CSRF token, as in the pre-action
				// (otherwise it goes on below and the pre-action refuses it)
				$csrf_ok = $request->server['REQUEST_METHOD'] !== 'POST' || $user->isApiAuthenticated() || csrf_valid($session, $request);

				if ($prog && $user->hasPermission($prog['ID']) && $csrf_ok) {
					include $direct;
					exit;
				}
			}

			// otherwise the normal path follows: the pre-action sends to the
			// login whoever isn't authenticated, the rest ends in not_found
			$action = new Action($request->get['route']);
		} else {
			// Action
			$action = new Action($request->get['route']);
		}
	} else {
		// Action
		$action = new Action('standard/home');
	}
}

// Dispatch
$controller->dispatch($action, new Action('error/not_found'));

// Output
$response->output();
?>