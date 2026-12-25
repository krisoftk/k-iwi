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


// Paths (krsobjl/system/globals.php); the URLs are defined below, from this
// request: the installer is the only place that takes them from it
define('KIWI_AREA', 'install');
require_once(dirname(__DIR__, 2) . '/krsobjl/system/globals.php');

// Already installed? On an existing installation the installer would insert
// the base data again and rewrite config/installed.ini. Same criterion as the
// other entry points: config/installed.ini (or the krsobjp/globals.php of the
// versions before 2.0) holds the address of the installation.
if (kiwi_installation_urls() !== null) {
	http_response_code(403);
	header('Content-Type: text/plain; charset=utf-8');
	echo "K-iwi is already installed.\n\nTo reinstall from scratch, delete config/installed.ini (and krsobjp/globals.php, krsobjp/admin/globals.php if they exist) and empty the database.";
	exit;
}

ini_set('display_errors', 1);
error_reporting(E_ALL);

// HTTP
// URL of the public folder (krsobjp), which is the recommended DocumentRoot:
// "/install/index.php" -> "/", but it also works if the installation is
// reachable as "/something/krsobjp/install/index.php". SCRIPT_NAME and not
// PHP_SELF: a path after index.php ("/install/index.php/x") would end up in
// the address written to config/installed.ini.
define('PUBLIC_PATH', rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME']))), '/') . '/');
define('HTTP_SERVER', 'http://' . $_SERVER['HTTP_HOST'] . PUBLIC_PATH);
define('HTTPS_SERVER', 'https://' . $_SERVER['HTTP_HOST'] . PUBLIC_PATH);

// Application Management
require_once(DIR_LIBRARY . 'common/application_management.php');

// Startup
require_once(DIR_LIBRARY . 'common/bootstrap.php');

// Registry
$registry = new Registry();

// Loader
$loader = new Loader($registry);
$registry->set('load', $loader);

$loader->library('system/install');

// Config: config.ini (defaults) and config/local.ini if a previous attempt
// left one; the form starts from these values
$config = new Config();
$registry->set('config', $config);

$config->load('config');

// Database: opened by the installer with the values of its form
KPDO::setSqlMode($config->get('database.sql_mode'));

// Request
$request = new Request();
$registry->set('request', $request);

// Response
$response = new Response();
$response->addHeader('Content-Type: text/html; charset=UTF-8');
$registry->set('response', $response);

// Document
$document = new Document();
$registry->set('document', $document);

// Front Controller
$controller = new Front($registry);

// Router
if (isset($request->get['route'])) {
	$action = new Action($request->get['route']);
} else {
	$action = new Action('install/step_1');
}

// Dispatch
$controller->dispatch($action, new Action('not_found'));

// Output
$response->output();
?>