<?php
/**
 * Command line entry point: runs a route of the site as a user, without a
 * web server and without HTTP.
 *
 *   php tools/cli.php <route> --user=<username> [name=value ...]
 *   php tools/cli.php help
 *
 * Examples:
 *   php tools/cli.php common/scheduler --user=system
 *   php tools/cli.php mymodule/export/run --user=system year=2026
 *
 * - <route> is the same string as ?route= in the browser; every name=value
 *   becomes a GET parameter of the request.
 * - The run acts as --user, with that user's permissions: the route goes
 *   through the same checks as on the site (deny by default, programs and
 *   access levels). The user must exist and be enabled; no password is
 *   asked, because whoever can run PHP on the server can already read
 *   the settings in config/.
 * - Only the site's routes: the admin and the installer have their own
 *   entry points and their routes don't exist here.
 * - No session is started or stored (SessionMemory), no cookie is sent.
 * - The page is written to standard output; errors go to standard error and
 *   to the framework's log as on the site (setting.error_log). Exit code 0
 *   on success, 1 if the route answered with an HTTP error code (401, 403,
 *   404...) or the command is wrong.
 *
 * Run it as the web server's user (e.g. "crontab -u www-data"): the files it
 * writes (logs, uploads, exports) must stay readable and writable for the
 * site too.
 */

// Only from the command line: tools/ isn't reachable from the web
// (.htaccess and outside the DocumentRoot), this is the second lock.
if (PHP_SAPI !== 'cli' || isset($_SERVER['REQUEST_METHOD'])) {
	http_response_code(404);
	exit;
}

// this file, for whoever needs to start another run (the scheduler)
define('KIWI_CLI', __FILE__);

define('KIWI_AREA', 'cli');
require_once(dirname(__DIR__) . '/krsobjl/system/globals.php');

if (!KIWI_INSTALLED) {
	fwrite(STDERR, "K-iwi is not installed yet (config/installed.ini is missing).\n");
	exit(1);
}

function cli_usage($status) {
	fwrite($status ? STDERR : STDOUT, "Usage:\n"
		. "  php tools/cli.php <route> --user=<username> [name=value ...]\n"
		. "  php tools/cli.php help\n\n"
		. "Runs a route of the site as the given user, with that user's permissions.\n"
		. "Every name=value becomes a GET parameter of the request.\n");
	exit($status);
}

// ------------------------------------------------------------------ arguments

$route = null;
$username = null;
$params = array();

foreach (array_slice($argv, 1) as $arg) {
	if ($arg === 'help' || $arg === '--help' || $arg === '-h') {
		cli_usage(0);
	} elseif (strpos($arg, '--user=') === 0) {
		$username = substr($arg, 7);
	} elseif (strpos($arg, '-') === 0) {
		fwrite(STDERR, "Unknown option: $arg\n\n");
		cli_usage(1);
	} elseif ($route === null && strpos($arg, '=') === false) {
		$route = $arg;
	} elseif (strpos($arg, '=') > 0) {
		list($name, $value) = explode('=', $arg, 2);

		$params[$name] = $value;
	} else {
		fwrite(STDERR, "Unexpected argument: $arg\n\n");
		cli_usage(1);
	}
}

if ($route === null || $route === '') {
	fwrite(STDERR, "The route is missing.\n\n");
	cli_usage(1);
}

if ($username === null || $username === '') {
	fwrite(STDERR, "The user is missing (--user=<username>).\n\n");
	cli_usage(1);
}

// The request as the framework expects it: a GET with ?route= and the
// parameters (route last, so a parameter can't replace it)
$_GET = $params;
$_GET['route'] = $route;
$_POST = array();
$_REQUEST = $_GET;
$_COOKIE = array();
$_FILES = array();
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['QUERY_STRING'] = http_build_query($_GET);

// Everything the route writes stays in the buffer until the end: the HTTP
// status it sets can still be read (PHP refuses it once output has started)
ob_start();

// ------------------------------------------------------------------ bootstrap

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

// Errors: always on standard error (whoever runs it sees them), and in the
// framework's log as on the site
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

	fwrite(STDERR, 'PHP ' . $error . ':  ' . $errstr . ' in ' . $errfile . ' on line ' . $errline . "\n");

	if ($config->get('setting.error_log')) {
		$log->write('PHP ' . $error . ':  ' . $errstr . ' in ' . $errfile . ' on line ' . $errline . ' (cli)');
	}

	return true;
}

set_error_handler('error_handler');

// Request
$request = new Request();
$registry->set('request', $request);

// Response
$response = new Response();
$registry->set('response', $response);

// Session: in memory only
$session = new SessionMemory();
$registry->set('session', $session);

// Auth
$auth = new Auth($registry);
$registry->set('auth', $auth);

// Document
$registry->set('document', new Document());

// User
$user = new User($registry);
$registry->set('user', $user);

if (!$user->loginForCli($username)) {
	ob_end_clean();
	fwrite(STDERR, "Unknown or disabled user: $username\n");
	exit(1);
}

// Language: the user's, otherwise setting.language (as on the site)
$loader->model('common/language');

$languages = $registry->get('model_common_language')->getLanguages();

$default_language = Language::choose($languages, array($config->get('setting.language')));
$user_language = Language::choose($languages, array($user->getLanguage(), $default_language['code']));

$config->set('config_language_id', $user_language['id']);
$config->set('config_language', $user_language['code']);

$language = new Language($user_language, $default_language);
$language->loadMain('standard');
$registry->set('language', $language);

// Front Controller, with the site's own access checks
$controller = new Front($registry);
$controller->addPreAction(new Action('standard/home/login'));

// Dispatch
$controller->dispatch(new Action($request->get['route']), new Action('error/not_found'));

// Output
$response->output();

$status = http_response_code();

ob_end_flush();

if ($status && $status >= 400) {
	fwrite(STDERR, "\nThe route answered with HTTP status $status.\n");
	exit(1);
}

exit(0);
?>
