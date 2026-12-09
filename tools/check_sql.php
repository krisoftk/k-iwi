<?php
/**
 * Finds the SQL written by hand in the modules, and checks their named
 * queries (krsobjm/<module>/sql/, see OrmNamedQuery).
 *
 *   php tools/check_sql.php                    every module
 *   php tools/check_sql.php shop billing       these modules
 *   php tools/check_sql.php --strict ...       fails on any finding, not
 *                                              only in the strict modules
 *
 * What it reports, file:line, with the PHP code read token by token
 * (comments and texts are not code):
 *
 * - statements given to a connection: ->prepare(), ->exec(), ->query()
 *   with SQL (not $this->orm->query('orders o')), ->createTable(),
 *   ->deleteTable(), ->createSchema();
 * - connections opened by the module: new KPDO, new PDO, new mysqli,
 *   mysqli_*(), mysql_*(), odbc_*(), db2_*(), pg_*(), sqlite_*();
 * - connections taken from the framework: UtilityDB::getDBfromTable(),
 *   getDBfromModule(), get_connection_DB();
 * - named queries whose file is wrong: unknown keys, parameters not
 *   declared or not used, no text for a dialect.
 *
 * The policy of each module is the one of config.ini (sql.policy, see
 * SqlGuard). Exit code 1 when a strict module (or, with --strict, any
 * module) has a finding or a named query is wrong; 0 otherwise. The
 * installer module is the framework's and isn't checked.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

define('KIWI_AREA', 'cli');
require_once dirname(__DIR__) . '/krsobjl/system/globals.php';
require_once DIR_LIBRARY . 'common/application_management.php';
require_once DIR_LIBRARY . 'common/bootstrap.php';

$args = array_slice($argv, 1);
$strictAll = false;
$modules = array();

foreach ($args as $arg) {
	if ($arg === '--strict') {
		$strictAll = true;
	} elseif ($arg === '--help' || $arg === '-h') {
		fwrite(STDOUT, "Usage:\n  php tools/check_sql.php [--strict] [<module> ...]\n");
		exit(0);
	} elseif (preg_match('/^[A-Za-z0-9_]+$/', $arg)) {
		$modules[] = $arg;
	} else {
		fwrite(STDERR, "Not a module name: $arg\n");
		exit(1);
	}
}

$config = new Config();
$config->load('config');
SqlGuard::fromConfig($config);

if (!$modules) {
	foreach (scandir(DIR_MODULE) as $entry) {
		if ($entry[0] !== '.' && is_dir(DIR_MODULE . $entry) && $entry !== 'install') {
			$modules[] = $entry;
		}
	}
} else {
	foreach ($modules as $module) {
		if (!is_dir(DIR_MODULE . $module)) {
			fwrite(STDERR, "No module $module in krsobjm/\n");
			exit(1);
		}
	}
}

$failed = false;

foreach ($modules as $module) {
	$policy = SqlGuard::policyOf($module);
	$findings = array();
	$named = array();
	$wrong = array();

	foreach (php_files(DIR_MODULE . $module) as $file) {
		$relative = substr($file, strlen(DIR_BASE));

		if (strpos($relative, "krsobjm/$module/sql/") === 0) {
			$name = $module . '/' . basename($file, '.php');
			$named[] = $name;

			foreach (named_problems($name, $file) as $problem) {
				$wrong[] = "$relative: $problem";
			}

			continue;
		}

		foreach (find_sql($file) as $finding) {
			$findings[] = "$relative:{$finding[0]}  {$finding[1]}";
		}
	}

	echo "$module (policy $policy): " . count($findings) . " place(s) with SQL written by hand, " . count($named) . " named quer" . (count($named) === 1 ? 'y' : 'ies') . (count($wrong) ? ', ' . count($wrong) . ' wrong' : '') . "\n";

	foreach ($findings as $line) {
		echo "  $line\n";
	}

	foreach ($wrong as $line) {
		echo "  named query: $line\n";
	}

	if ($wrong || ($findings && ($strictAll || $policy === SqlGuard::STRICT))) {
		$failed = true;
	}
}

exit($failed ? 1 : 0);

// ---------------------------------------------------------------------- helpers

function php_files($dir) {
	$files = array();
	// a directory that can't be read is skipped
	$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);

	foreach ($iterator as $file) {
		if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
			$files[] = str_replace('\\', '/', $file->getPathname());
		}
	}

	sort($files);

	return $files;
}

// the problems of the file of a named query, without running it
function named_problems($name, $file) {
	try {
		$definition = include $file;
	} catch (Throwable $e) {
		return array(get_class($e) . ': ' . $e->getMessage());
	}

	return OrmNamedQuery::problems($name, $definition);
}

/**
 * array(array(line, what), ...): the places of $file with SQL written by
 * hand. Comments and whitespace are dropped first.
 */
function find_sql($file) {
	$tokens = array();

	foreach (token_get_all(file_get_contents($file)) as $token) {
		if (is_array($token) && in_array($token[0], array(T_COMMENT, T_DOC_COMMENT, T_WHITESPACE), true)) {
			continue;
		}

		$tokens[] = $token;
	}

	$found = array();
	$statements = array('prepare', 'exec', 'query', 'createtable', 'deletetable', 'createschema');
	$functions = '/^(mysqli_|mysql_|odbc_|db2_|pg_|sqlite_)/i';
	$connections = array('getdbfromtable', 'getdbfrommodule', 'get_connection_db');
	$objectOperators = array(T_OBJECT_OPERATOR);

	if (defined('T_NULLSAFE_OBJECT_OPERATOR')) {
		$objectOperators[] = T_NULLSAFE_OBJECT_OPERATOR;
	}

	$count = count($tokens);

	for ($i = 0; $i < $count; $i++) {
		$token = $tokens[$i];

		if (!is_array($token) || $token[0] !== T_STRING) {
			// new KPDO / PDO / mysqli
			if (is_array($token) && $token[0] === T_NEW && isset($tokens[$i + 1]) && is_array($tokens[$i + 1])) {
				$class = strtolower(ltrim($tokens[$i + 1][1], '\\'));

				if (in_array($class, array('kpdo', 'pdo', 'mysqli'), true)) {
					$found[] = array($token[2], 'new ' . $tokens[$i + 1][1] . ': a connection of its own');
				}
			}

			continue;
		}

		$name = strtolower($token[1]);
		$next = isset($tokens[$i + 1]) ? $tokens[$i + 1] : null;
		$prev = isset($tokens[$i - 1]) ? $tokens[$i - 1] : null;

		if ($next !== '(') {
			continue;
		}

		$method = is_array($prev) && in_array($prev[0], $objectOperators, true);
		$static = is_array($prev) && $prev[0] === T_DOUBLE_COLON;
		$declared = is_array($prev) && $prev[0] === T_FUNCTION;

		if ($method && in_array($name, $statements, true)) {
			// $this->prepare(): a method of the class itself (a controller's)
			if (is_array($tokens[$i - 2]) && $tokens[$i - 2][0] === T_VARIABLE && $tokens[$i - 2][1] === '$this') {
				continue;
			}

			if ($name === 'query' && !query_with_sql($tokens, $i)) {
				continue;
			}

			$found[] = array($token[2], '->' . $token[1] . '(): a statement written by hand');
			continue;
		}

		if ($static && in_array($name, $connections, true) && isset($tokens[$i - 2]) && is_array($tokens[$i - 2]) && strcasecmp($tokens[$i - 2][1], 'UtilityDB') === 0) {
			$found[] = array($token[2], 'UtilityDB::' . $token[1] . '(): a connection to write SQL on');
			continue;
		}

		if (!$method && !$static && !$declared && preg_match($functions, $name)) {
			$found[] = array($token[2], $token[1] . '(): a database function of PHP');
		}
	}

	return $found;
}

/**
 * ->query( at $i: SQL unless it's the ORM's (on $orm, $this->orm, or with
 * a first argument that is a plain text not starting like a statement:
 * 'orders o', or none at all).
 */
function query_with_sql(array $tokens, $i) {
	$receiver = isset($tokens[$i - 2]) ? $tokens[$i - 2] : null;

	if (is_array($receiver) && (($receiver[0] === T_STRING && strtolower($receiver[1]) === 'orm') || ($receiver[0] === T_VARIABLE && strtolower($receiver[1]) === '$orm'))) {
		return false;
	}

	$first = isset($tokens[$i + 2]) ? $tokens[$i + 2] : null;

	if ($first === ')') {
		return false;     // OrmTable::query()
	}

	if (is_array($first) && $first[0] === T_CONSTANT_ENCAPSED_STRING) {
		$text = substr($first[1], 1, -1);

		return (bool) preg_match('/^\s*\(*\s*(SELECT|INSERT|UPDATE|DELETE|REPLACE|WITH|CREATE|DROP|ALTER|TRUNCATE|SHOW|DESCRIBE|DESC|SET|CALL|MERGE|LOCK|UNLOCK|GRANT|RENAME|OPTIMIZE|ANALYZE)\b/i', $text);
	}

	return true;     // a variable, a "..." with variables: could be anything
}
?>
