<?php
/**
 * Upgrades the database of a K-iwi installation made before 1.0 to the 1.0
 * schema, in place.
 *
 *   php tools/upgrade.php --database=<name>            report only
 *   php tools/upgrade.php --database=<name> --apply    report and upgrade
 *
 * Options:
 *   --repoint=<name>  the krs_databases rows naming database <name> are made
 *                     to name --database. A copy of a database keeps the
 *                     name of the original there, so the framework running
 *                     on the copy would read and write the original.
 *   --all-tables      converts to utf8mb4 the tables of the modules too, not
 *                     only the krs_ ones.
 *   --sync-programs=<module>[,<module>...]
 *                     registers the programs that the installer of the module
 *                     (installation/install.php) lists and the database
 *                     lacks. They are given to no group: that's a choice to
 *                     make in Admin > User Groups.
 *
 * It also writes config/installed.ini, the address of the installation
 * that K-iwi 2.0 reads, from the krsobjp/globals.php of the old installer,
 * and adds the metadata columns of 2.0 (krs_fields.REF_TABLE, REF_FIELD,
 * VALIDATION; IS_READ_ONLY, ALIAS and IS_ACTIVE of krs_tables and
 * krs_databases; krs_databases.DIALECT; krs_types.BASE_VALIDATION;
 * krs_databases.PASSWORD made
 * 255 characters long), and the
 * krs_users_ip_rules table of the per-user IP access (an existing one, made
 * by K-iwi 2, is only registered and its rules are applied from then on).
 *
 * The IDs of users, groups, programs and menus stay the same, so the tables
 * of the modules that refer to them keep working, and so do the passwords:
 * the 1.0 login recognises the old salted sha1 hashes and turns them into
 * bcrypt. The tables of the modules are not touched, except for the charset
 * with --all-tables.
 *
 * Host, user and password come from the settings (config/config.ini and
 * config/local.ini); database.name is not used, the database is always the
 * one given. Run it on a copy first, and take a backup before running it on
 * the real one. Every step checks before acting, so it can be run again.
 *
 * The report never shows what the tables hold: only counts and the names of
 * tables, columns, modules and programs.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

define('KIWI_AREA', 'cli');
require_once dirname(__DIR__) . '/krsobjl/system/globals.php';
require_once DIR_LIBRARY . 'common/application_management.php';
require_once DIR_LIBRARY . 'common/bootstrap.php';

$options = getopt('', array('database:', 'apply', 'repoint:', 'all-tables', 'sync-programs:', 'help'));

if (isset($options['help']) || empty($options['database'])) {
	fwrite(STDERR, "Usage:\n  php tools/upgrade.php --database=<name> [--apply] [--repoint=<name>] [--all-tables] [--sync-programs=<module>[,<module>]]\n");
	exit(1);
}

$schema = (string) $options['database'];
$apply = isset($options['apply']);
$repoint = isset($options['repoint']) ? (string) $options['repoint'] : null;
$allTables = isset($options['all-tables']);
$syncModules = isset($options['sync-programs']) ? array_filter(explode(',', implode(',', (array) $options['sync-programs']))) : array();

foreach ($syncModules as $module) {
	if (!preg_match('/^[A-Za-z0-9_]+$/', $module)) {
		fwrite(STDERR, "Module names may contain only letters, digits and _.\n");
		exit(1);
	}
}

if (!preg_match('/^[A-Za-z0-9_$]+$/', $schema) || ($repoint !== null && !preg_match('/^[A-Za-z0-9_$]+$/', $repoint))) {
	fwrite(STDERR, "Database names may contain only letters, digits, _ and \$.\n");
	exit(1);
}

$config = new Config();
$config->load('config');

KPDO::setSqlMode($config->get('database.sql_mode'));

$db = new KPDO($config->get('database.driver'), $config->get('database.host'), $config->get('database.port'), $config->get('database.user'), $config->get('database.password'), $schema);

$warnings = 0;
$errors = 0;
$changes = 0;

function section($title) {
	echo "\n== $title\n";
}

function ok($message) {
	echo "  ok    $message\n";
}

function warn($message) {
	global $warnings;

	$warnings++;
	echo "  WARN  $message\n";
}

function fail($message) {
	global $errors;

	$errors++;
	echo "  ERROR $message\n";
}

// what --apply does, or has just done
function change($message) {
	global $apply, $changes;

	$changes++;
	echo ($apply ? "  done  " : "  todo  ") . $message . "\n";
}

// a literal for the statements that can't take parameters (ALTER TABLE);
// the driver never runs with NO_BACKSLASH_ESCAPES
function sql_string($value) {
	return "'" . str_replace(array('\\', "'"), array('\\\\', "''"), $value) . "'";
}

function q($name) {
	return '`' . str_replace('`', '``', $name) . '`';
}

function rows($db, $sql, $params = array()) {
	$stmt = $db->prepare($sql);

	foreach ($params as $name => $value) {
		$params[$name] = $value;
		$stmt->bindParam($name, $params[$name], is_int($value) ? KPDO::TYPE_INTEGER : KPDO::TYPE_VARCHAR);
	}

	$stmt->execute();

	return $stmt->fetchAll(KPDO::FETCH_ASSOC) ?: array();
}

function value($db, $sql, $params = array()) {
	$rows = rows($db, $sql, $params);

	return $rows ? reset($rows[0]) : null;
}

function table_exists($db, $table) {
	global $schema;

	return (bool) value($db, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = :table", array(':schema' => $schema, ':table' => $table));
}

function column_exists($db, $table, $column) {
	global $schema;

	return (bool) value($db, "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = :table AND COLUMN_NAME = :column", array(':schema' => $schema, ':table' => $table, ':column' => $column));
}

function count_rows($db, $table, $where = '1') {
	return (int) value($db, "SELECT COUNT(*) FROM " . q($table) . " WHERE $where");
}

echo "K-iwi upgrade to " . VERSION . " - database $schema - " . ($apply ? "APPLY" : "report only, nothing is written") . "\n";

foreach (array('krs_users', 'krs_usergroups', 'krs_modules', 'krs_progs', 'krs_tables', 'krs_databases', 'krs_fields', 'krs_types') as $table) {
	if (!table_exists($db, $table)) {
		fwrite(STDERR, "Table $table not found: $schema is not a K-iwi database.\n");
		exit(1);
	}
}

// ---------------------------------------------------------------------------
section('Address of the installation (config/installed.ini)');

// Since 2.0 the URLs of the installation are in config/installed.ini and
// the paths come from where the files are: the krsobjp/globals.php and
// krsobjp/admin/globals.php written by the older installers are only read
// until installed.ini exists. It's made from the old file, which is left
// where it is (it's no longer used once installed.ini exists).
if (is_file(DIR_CONFIG . 'installed.ini')) {
	ok('config/installed.ini present');
} elseif (!KIWI_INSTALLED) {
	warn('neither config/installed.ini nor a usable krsobjp/globals.php: write config/installed.ini by hand (see README, "Upgrading from an older version")');
} elseif (!is_writable(DIR_CONFIG)) {
	fail('config/installed.ini missing and config/ is not writable: create it by hand with installation.url_http = "' . HTTP_SERVER . '"');
} else {
	if ($apply) {
		file_put_contents(DIR_CONFIG . 'installed.ini', "; Written by tools/upgrade.php from krsobjp/globals.php: the address of this\n; installation (the public folder krsobjp/). Change it here if the site moves.\n[installation]\ninstallation.url_http = \"" . HTTP_SERVER . "\"\ninstallation.url_https = \"" . HTTPS_SERVER . "\"\ninstallation.date = \"" . date('Y-m-d') . "\"\n");
	}

	change('config/installed.ini created from krsobjp/globals.php (' . HTTP_SERVER . '); the old krsobjp/globals.php and krsobjp/admin/globals.php can then be deleted');
}

// ---------------------------------------------------------------------------
section('Connections (krs_databases)');

// Every table is opened through the connection krs_tables points to: rows
// naming another K-iwi database (a copy keeps the original's name) would
// make the upgraded framework work on that one.
if ($repoint !== null) {
	$n = (int) value($db, "SELECT COUNT(*) FROM krs_databases WHERE NAME = :name", array(':name' => $repoint));

	if ($n) {
		if ($apply) {
			$stmt = $db->prepare("UPDATE krs_databases SET NAME = :schema WHERE NAME = :old");
			$stmt->bindParam(':schema', $schema, KPDO::TYPE_VARCHAR);
			$stmt->bindParam(':old', $repoint, KPDO::TYPE_VARCHAR);
			$stmt->execute();
		}

		change("$n connection(s) from $repoint to $schema");
	} else {
		ok("no connection names $repoint");
	}
}

$blocking = false;

foreach (rows($db, "SELECT d.ID, d.TYPE, d.NAME, d.IP, d.PORT, d.USERNAME, d.PASSWORD, COUNT(t.ID) AS TABLES FROM krs_databases d LEFT JOIN krs_tables t ON t.DATABASE_ID = d.ID GROUP BY d.ID, d.TYPE, d.NAME, d.IP, d.PORT, d.USERNAME, d.PASSWORD ORDER BY d.ID") as $conn) {
	$name = $conn['NAME'];

	// in report mode the rows --repoint is going to change count as done
	if ($name === $schema || ($repoint !== null && $name === $repoint && !$apply)) {
		ok("connection {$conn['ID']} ({$conn['TYPE']}): this database, {$conn['TABLES']} table(s)");

		// the framework opens the tables with the credentials of the row,
		// not with those of config.ini (they are never printed)
		// the driver's warning would print the user name
		set_error_handler(function () {
			return true;
		});

		try {
			$password = UtilityDB::connectionPassword($conn);
		} catch (KPDOException $e) {
			// env: or file: that this shell can't resolve (the message names
			// the variable or the file only)
			$password = null;
			warn($e->getMessage() . ": the credentials of the row aren't checked");
		}

		try {
			if ($password !== null) {
				new KPDO($conn['TYPE'], $conn['IP'], $conn['PORT'], $conn['USERNAME'], $password, $schema);
				ok("connection {$conn['ID']}: its credentials open $schema");
			}
		} catch (Throwable $e) {
			warn("connection {$conn['ID']}: its credentials (user and password in krs_databases) can't open $schema on {$conn['IP']}: give that user access, or change the row");
		}

		restore_error_handler();
	} elseif ($conn['TYPE'] === 'mysql' && preg_match('/^[A-Za-z0-9_$]+$/', $name) && value($db, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = :name AND TABLE_NAME = 'krs_users'", array(':name' => $name))) {
		fail("connection {$conn['ID']} names $name, another K-iwi database ({$conn['TABLES']} table(s)): if $schema is a copy of it, run with --repoint=$name");
		$blocking = true;
	} else {
		warn("connection {$conn['ID']} ({$conn['TYPE']}) names $name: its {$conn['TABLES']} table(s) are not upgraded by this run");
	}
}

if ($blocking && $apply) {
	echo "\nNothing was changed: fix the connections first.\n";
	exit(1);
}

// ---------------------------------------------------------------------------
section('Framework tables');

if (!column_exists($db, 'krs_users', 'LANGUAGE')) {
	if ($apply) {
		$db->exec("ALTER TABLE krs_users ADD COLUMN LANGUAGE varchar(255) DEFAULT NULL");
	}

	change("krs_users: new column LANGUAGE (the language the user chose)");
} else {
	ok("krs_users.LANGUAGE");
}

if (table_exists($db, 'krs_users_auth')) {
	$key = value($db, "SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = 'krs_users_auth' AND INDEX_NAME = 'PRIMARY'", array(':schema' => $schema));

	if ($key !== 'USER_ID,PIN,TAG') {
		if ($apply) {
			$db->exec("ALTER TABLE krs_users_auth " . ($key ? "DROP PRIMARY KEY, " : "") . "ADD PRIMARY KEY (USER_ID, PIN, TAG)");
		}

		change("krs_users_auth: primary key (" . ($key ?: 'none') . ") -> (USER_ID, PIN, TAG)");
	} else {
		ok("krs_users_auth primary key");
	}
}

if (!value($db, "SELECT COUNT(*) FROM krs_types WHERE NAME = :name", array(':name' => KPDO::TYPE_TIMESTAMP))) {
	if ($apply) {
		$type = KPDO::TYPE_TIMESTAMP;
		$stmt = $db->prepare("INSERT INTO krs_types (NAME, PARAM) VALUES (:name, NULL)");
		$stmt->bindParam(':name', $type, KPDO::TYPE_VARCHAR);
		$stmt->execute();
	}

	change("krs_types: type " . KPDO::TYPE_TIMESTAMP);
} else {
	ok("krs_types " . KPDO::TYPE_TIMESTAMP);
}

// krs_fields describes the krs_ tables (the installer creates them from it)
$usersTable = value($db, "SELECT ID FROM krs_tables WHERE NAME = 'krs_users'");

if ($usersTable && !value($db, "SELECT COUNT(*) FROM krs_fields WHERE TABLE_ID = :id AND NAME = 'LANGUAGE'", array(':id' => (int) $usersTable))) {
	if ($apply) {
		$typeId = (int) value($db, "SELECT ID FROM krs_types WHERE NAME = :name AND PARAM = '255'", array(':name' => KPDO::TYPE_VARCHAR));
		$stmt = $db->prepare("INSERT INTO krs_fields (NAME, ATTRIBUTE, TYPE_ID, TABLE_ID) VALUES ('LANGUAGE', NULL, :type_id, :table_id)");
		$stmt->bindParam(':type_id', $typeId, KPDO::TYPE_INTEGER);
		$usersTable = (int) $usersTable;
		$stmt->bindParam(':table_id', $usersTable, KPDO::TYPE_INTEGER);
		$stmt->execute();
	}

	change("krs_fields: LANGUAGE of krs_users");
}

// same definitions as tools/api_key.php and Auth::login_attempts_db()
$newTables = array(
	'krs_api_keys' => array(
		array('ID',          KPDO::TYPE_INTEGER,  null,  KPDO::PRIMARY_KEY|KPDO::NOT_NULL|KPDO::AUTO_INCREMENT),
		array('USER_ID',     KPDO::TYPE_INTEGER,  null,  KPDO::NOT_NULL),
		array('KEY_HASH',    KPDO::TYPE_VARCHAR,  '255', KPDO::NOT_NULL|KPDO::UNIQUE),
		array('KEY_PREFIX',  KPDO::TYPE_VARCHAR,  '255', KPDO::NOT_NULL),
		array('DESCRIPTION', KPDO::TYPE_VARCHAR,  '255', null),
		array('ACTIVE',      KPDO::TYPE_SMALLINT, null,  KPDO::NOT_NULL),
		array('CREATED',     KPDO::TYPE_VARCHAR,  '255', KPDO::NOT_NULL),
		array('LAST_USED',   KPDO::TYPE_VARCHAR,  '255', null),
	),
	'krs_login_attempts' => array(
		array('ID',       KPDO::TYPE_INTEGER, null,  KPDO::PRIMARY_KEY|KPDO::NOT_NULL|KPDO::AUTO_INCREMENT),
		array('USERNAME', KPDO::TYPE_VARCHAR, '255', KPDO::NOT_NULL),
		array('IP',       KPDO::TYPE_VARCHAR, '255', KPDO::NOT_NULL),
		array('TIME',     KPDO::TYPE_INTEGER, null,  KPDO::NOT_NULL),
	),
	// per-user IP access (2.0); K-iwi 2 made the same table
	'krs_users_ip_rules' => UtilityDB::ipRulesTable(),
);

foreach ($newTables as $table => $fields) {
	$registered = (bool) value($db, "SELECT COUNT(*) FROM krs_tables WHERE NAME = :name", array(':name' => $table));
	$exists = table_exists($db, $table);

	if (!$registered && $exists) {
		// already in the database (made by another version): only registered
		if ($apply) {
			UtilityDB::registerTable($db, $table, $fields);
		}

		change("$table: registered in krs_tables and krs_fields (the table is already there: kept, with its rows)");
	} elseif (!$registered || !$exists) {
		if ($apply) {
			if ($registered) {
				// registered but missing: ensureTable would skip it
				$stmt = $db->prepare("DELETE FROM krs_fields WHERE TABLE_ID IN (SELECT ID FROM krs_tables WHERE NAME = :name)");
				$stmt->bindParam(':name', $table, KPDO::TYPE_VARCHAR);
				$stmt->execute();
				$stmt = $db->prepare("DELETE FROM krs_tables WHERE NAME = :name");
				$stmt->bindParam(':name', $table, KPDO::TYPE_VARCHAR);
				$stmt->execute();
			}

			UtilityDB::ensureTable($db, $table, $fields);
		}

		change("new table $table");
	} else {
		ok($table);
	}
}

if (table_exists($db, 'krs_session')) {
	// written by the old framework: nobody could resume them
	if ($n = count_rows($db, 'krs_session')) {
		if ($apply) {
			$db->exec("DELETE FROM krs_session");
		}

		change("krs_session: $n old session(s) removed, everybody logs in again");
	} else {
		ok("krs_session empty");
	}
}

if (table_exists($db, 'krs_users_ip_rules')) {
	// Since 2.0 the enabled rules are applied (Auth::auth_ip_allowed()):
	// whoever has some, and no "all" rule, works only from those addresses.
	// Users without rules work from anywhere (K-iwi 2 refused them instead).
	$restricted = (int) value($db, "SELECT COUNT(DISTINCT USER_ID) FROM krs_users_ip_rules WHERE ENABLED <> 0 AND USER_ID NOT IN (SELECT USER_ID FROM krs_users_ip_rules WHERE ENABLED <> 0 AND LOWER(TYPE) = 'all')");

	if ($restricted) {
		warn("krs_users_ip_rules: $restricted user(s) can log in only from the addresses listed for them (Admin > Users > IP access): applied since 2.0");
	} else {
		ok("krs_users_ip_rules: no user limited to some addresses");
	}
}

// The installers before 2.0 wrote the dates of krs_users as dd-mm-yyyy, the
// admin as yyyy-mm-dd: both in the same varchar column, sorting by date
// mixed them up. Everything becomes yyyy-mm-dd.
foreach (array('REGISTER_DATA', 'LAST_VISIT_DATA') as $column) {
	if (!column_exists($db, 'krs_users', $column)) {
		continue;
	}

	$where = q($column) . " REGEXP '^[0-9]{2}-[0-9]{2}-[0-9]{4}$'";

	if ($n = count_rows($db, 'krs_users', $where)) {
		if ($apply) {
			$db->exec("UPDATE krs_users SET " . q($column) . " = CONCAT(SUBSTRING(" . q($column) . ", 7, 4), '-', SUBSTRING(" . q($column) . ", 4, 2), '-', SUBSTRING(" . q($column) . ", 1, 2)) WHERE $where");
		}

		change("krs_users.$column: $n date(s) dd-mm-yyyy -> yyyy-mm-dd");
	} else {
		ok("krs_users.$column: dates yyyy-mm-dd");
	}
}

// ---------------------------------------------------------------------------
section('Schema metadata (2.0)');

// Metadata the database doesn't know, read by SchemaRepository: nullable,
// NULL = none, or IS_ACTIVE 1 for every row already there.
$metadataColumns = array(
	array('krs_databases', 'IS_READ_ONLY', 'smallint(6) DEFAULT NULL', 'the framework doesn\'t write to the connection'),
	array('krs_tables', 'IS_READ_ONLY', 'smallint(6) DEFAULT NULL', 'the framework doesn\'t write to the table'),
	array('krs_databases', 'ALIAS', 'varchar(45) DEFAULT NULL', 'another name of the connection'),
	array('krs_databases', 'IS_ACTIVE', 'smallint(6) NOT NULL DEFAULT 1', '0 = connection turned off'),
	array('krs_tables', 'ALIAS', 'varchar(45) DEFAULT NULL', 'another name of the table'),
	array('krs_tables', 'IS_ACTIVE', 'smallint(6) NOT NULL DEFAULT 1', '0 = table turned off'),
	array('krs_databases', 'DIALECT', 'varchar(20) DEFAULT NULL', 'SQL dialect of the connection for the ORM'),
	array('krs_types', 'BASE_VALIDATION', 'varchar(2048) DEFAULT NULL', 'validation rules of every column of the type'),
	array('krs_fields', 'REF_TABLE', 'varchar(45) DEFAULT NULL', 'table the column refers to'),
	array('krs_fields', 'REF_FIELD', 'varchar(45) DEFAULT NULL', 'column of REF_TABLE, empty = its primary key'),
	array('krs_fields', 'VALIDATION', 'varchar(2048) DEFAULT NULL', 'validation rules'),
);

$metadataReady = true;

// krs_databases.PASSWORD: 255 characters (long passwords, env:/file:
// references, see UtilityDB::connectionPassword()), it was 45
$passwordLength = (int) value($db, "SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = 'krs_databases' AND COLUMN_NAME = 'PASSWORD'", array(':schema' => $schema));

if ($passwordLength >= 255) {
	ok("krs_databases.PASSWORD ($passwordLength characters)");
} else {
	if ($apply) {
		$db->exec("ALTER TABLE krs_databases MODIFY PASSWORD varchar(255) NOT NULL");
	}

	change("krs_databases.PASSWORD: from $passwordLength to 255 characters");
}

foreach ($metadataColumns as $column) {
	list($table, $name, $definition, $purpose) = $column;

	if (column_exists($db, $table, $name)) {
		ok("$table.$name");
		continue;
	}

	if ($apply) {
		$db->exec("ALTER TABLE $table ADD COLUMN $name $definition");
	} elseif ($table === 'krs_fields') {
		// the references below are written into krs_fields' columns
		$metadataReady = false;
	}

	change("$table: new column $name ($purpose)");
}

if ($apply) {
	$written = UtilityDB::applyFrameworkReferences($db);

	if ($written) {
		change("krs_fields: $written reference(s) between the framework's tables");
	} else {
		ok("references between the framework's tables");
	}
} elseif (!$metadataReady) {
	change("krs_fields: references between the framework's tables");
} else {
	$missing = 0;

	foreach (UtilityDB::frameworkReferences() as $reference) {
		$missing += (int) value($db, "SELECT COUNT(*) FROM krs_fields AS fl INNER JOIN krs_tables AS tb ON tb.ID = fl.TABLE_ID WHERE tb.NAME = :table AND fl.NAME = :column AND (fl.REF_TABLE IS NULL OR fl.REF_TABLE = '')", array(':table' => $reference[0], ':column' => $reference[1]));
	}

	if ($missing) {
		change("krs_fields: $missing reference(s) between the framework's tables");
	} else {
		ok("references between the framework's tables");
	}
}

// ---------------------------------------------------------------------------
section('Charset (to utf8mb4)');

$dbCollation = value($db, "SELECT DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = :schema", array(':schema' => $schema));
$collation = strpos((string) $dbCollation, 'utf8mb4_') === 0 ? $dbCollation : 'utf8mb4_unicode_ci';

echo "  collation $collation" . ($allTables ? ", all the tables" : ", krs_ tables only (--all-tables for the others)") . "\n";

$tables = array();

foreach (rows($db, "SELECT TABLE_NAME, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = :schema AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME", array(':schema' => $schema)) as $t) {
	if (!$allTables && strpos($t['TABLE_NAME'], 'krs_') !== 0) {
		continue;
	}

	$columns = rows($db, "SELECT COLUMN_NAME, CHARACTER_SET_NAME, COLUMN_TYPE, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_COMMENT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = :table AND CHARACTER_SET_NAME IS NOT NULL AND CHARACTER_SET_NAME <> 'utf8mb4' ORDER BY ORDINAL_POSITION", array(':schema' => $schema, ':table' => $t['TABLE_NAME']));

	if ($columns || strpos((string) $t['TABLE_COLLATION'], 'utf8mb4_') !== 0) {
		$tables[$t['TABLE_NAME']] = $columns;
	}
}

$binaryTypes = array('char' => 'binary', 'varchar' => 'varbinary', 'tinytext' => 'tinyblob', 'text' => 'blob', 'mediumtext' => 'mediumblob', 'longtext' => 'longblob');
$converted = 0;

foreach ($tables as $table => $columns) {
	// Old programs often wrote UTF-8 text into latin1 columns: a normal
	// conversion would turn every "è" into "Ã¨". Each latin1 column is
	// checked: rows with non-ASCII bytes, and how many of them are valid
	// UTF-8. All valid UTF-8 -> the bytes are kept as they are (through a
	// binary type); none -> real latin1, converted; both -> left alone.
	$checks = array();

	foreach ($columns as $column) {
		if ($column['CHARACTER_SET_NAME'] === 'latin1') {
			$c = q($column['COLUMN_NAME']);
			$checks[] = "SUM(HEX($c) REGEXP '^(..)*[89A-F]') AS " . q('n_' . $column['COLUMN_NAME']);
			$checks[] = "SUM(HEX($c) REGEXP '^(..)*[89A-F]' AND CONVERT(CONVERT(CAST($c AS BINARY) USING utf8mb4) USING binary) = CAST($c AS BINARY)) AS " . q('u_' . $column['COLUMN_NAME']);
		}
	}

	$nonAscii = 0;
	$utf8 = 0;
	$mixed = array();

	if ($checks) {
		$result = rows($db, "SELECT " . implode(', ', $checks) . " FROM " . q($table));

		foreach ($columns as $column) {
			if ($column['CHARACTER_SET_NAME'] === 'latin1') {
				$n = (int) $result[0]['n_' . $column['COLUMN_NAME']];
				$u = (int) $result[0]['u_' . $column['COLUMN_NAME']];
				$nonAscii += $n;
				$utf8 += $u;

				if ($u && $u < $n) {
					$mixed[] = $column['COLUMN_NAME'] . " ($u UTF-8 out of $n)";
				}
			}
		}
	}

	$charsets = implode('/', array_unique(array_column($columns, 'CHARACTER_SET_NAME')));
	$label = $columns ? "$table ($charsets, " . count($columns) . " column(s), $nonAscii value(s) with non-ASCII bytes)" : "$table (no text column)";

	if ($mixed || ($utf8 && $utf8 < $nonAscii)) {
		warn("$label: latin1 and UTF-8 mixed" . ($mixed ? " in " . implode(', ', $mixed) : " between columns") . ": left as it is, to be decided by hand");
		continue;
	}

	$asBytes = $utf8 > 0;

	if ($asBytes) {
		foreach ($columns as $column) {
			if (!isset($binaryTypes[$column['DATA_TYPE']])) {
				warn("$label: UTF-8 stored as latin1 in a column of type {$column['DATA_TYPE']} ({$column['COLUMN_NAME']}): left as it is, to be decided by hand");
				continue 2;
			}
		}
	}

	if ($apply) {
		try {
			if ($asBytes) {
				$toBinary = array();
				$toText = array();

				foreach ($columns as $column) {
					$c = q($column['COLUMN_NAME']);
					$type = preg_replace('/^' . $column['DATA_TYPE'] . '/i', $binaryTypes[$column['DATA_TYPE']], $column['COLUMN_TYPE']);
					$null = $column['IS_NULLABLE'] === 'YES' ? 'NULL' : 'NOT NULL';
					// information_schema gives the default as an SQL expression ('x', NULL)
					$default = $column['COLUMN_DEFAULT'] !== null ? ' DEFAULT ' . $column['COLUMN_DEFAULT'] : '';
					$comment = $column['COLUMN_COMMENT'] !== '' ? ' COMMENT ' . sql_string($column['COLUMN_COMMENT']) : '';

					$toBinary[] = "MODIFY $c $type $null$default$comment";
					$toText[] = "MODIFY $c {$column['COLUMN_TYPE']} CHARACTER SET utf8mb4 COLLATE $collation $null$default$comment";
				}

				$db->exec("ALTER TABLE " . q($table) . " " . implode(', ', $toBinary));
				$db->exec("ALTER TABLE " . q($table) . " " . implode(', ', $toText) . ", DEFAULT CHARACTER SET utf8mb4 COLLATE $collation");
			} else {
				$db->exec("ALTER TABLE " . q($table) . " CONVERT TO CHARACTER SET utf8mb4 COLLATE $collation");
			}
		} catch (KPDOException $e) {
			fail("$label: " . strip_tags(str_replace('<br>', ' - ', $e->getMessage())));
			continue;
		}
	}

	$converted++;
	change("$label: " . ($asBytes ? "UTF-8 kept byte for byte" : ($columns ? "converted from $charsets" : "default charset changed")));
}

if (!$tables) {
	ok("every table is already utf8mb4");
}

// ---------------------------------------------------------------------------
section('Users and passwords');

$users = count_rows($db, 'krs_users');
$active = count_rows($db, 'krs_users', "ACTIVATION <> '' AND ACTIVATION <> '0'");
$bcrypt = count_rows($db, 'krs_users', "PASSWORD LIKE '\$2y\$%'");
$legacy = count_rows($db, 'krs_users', "PASSWORD REGEXP '^[0-9a-fA-F]{40}\$'");
$empty = count_rows($db, 'krs_users', "PASSWORD = ''");
$other = $users - $bcrypt - $legacy - $empty;
$quoted = count_rows($db, 'krs_users', "USERNAME LIKE '%&#039;%'");
$noGroup = count_rows($db, 'krs_users', "ID NOT IN (SELECT USER_ID FROM krs_user_usergroup_map)");

ok("$users user(s), $active active");
ok("$bcrypt bcrypt password(s), $legacy salted sha1 (converted to bcrypt at the first login)");

if ($empty) {
	warn("$empty user(s) without a password: they can't log in");
}

if ($other) {
	warn("$other password(s) in an unknown format: those users can't log in, they need a new password");
}

if ($legacy) {
	warn("the sha1 hashes are recognised if they are sha1(SALT . sha1(SALT . sha1(password))), as in 0.6: try logging in with one real user before going live");
}

if ($quoted) {
	ok("$quoted username(s) saved with &#039; in place of the quote: the login handles them and fixes them");
}

if ($noGroup) {
	warn("$noGroup user(s) in no group: after logging in they can't open any program");
}

// ---------------------------------------------------------------------------
// routes of the programs --sync-programs adds (in report mode they don't
// exist yet, but the check of the controllers counts them)
$pendingRoutes = array();

if ($syncModules) {
	section('Programs from the installers');

	require_once DIR_LIBRARY . 'system/install.php';

	foreach ($syncModules as $module) {
		$moduleId = value($db, "SELECT ID FROM krs_modules WHERE NAME = :name AND PARENT_ID = 0", array(':name' => $module));
		$file = DIR_MODULE . $module . '/installation/install.php';

		if (!$moduleId) {
			fail("module $module is not in the database");
			continue;
		}

		if (!is_file($file)) {
			fail("module $module has no installer ($file)");
			continue;
		}

		require_once $file;

		$class = str_replace('_', '', $module . 'install');

		if (!class_exists($class, false) || !is_subclass_of($class, 'Install')) {
			fail("$file doesn't define the class $class");
			continue;
		}

		$registry = new Registry();
		$registry->set('db', $db);
		$registry->set('config', $config);

		$definitions = (new $class($registry))->definitions();
		$added = array();

		foreach ($definitions['progs'] as $prog) {
			list($title, $route, $pattern) = array_pad(array_values((array) $prog), 3, '');

			$exists = value($db, "SELECT COUNT(*) FROM krs_progs p JOIN krs_progs_modules_map pm ON pm.PROG_ID = p.ID WHERE pm.MODULE_ID = :module_id AND p.PROG = :prog", array(':module_id' => (int) $moduleId, ':prog' => (string) $route));

			if ($exists) {
				continue;
			}

			if ($apply) {
				// as Install::createProg()
				$stmt = $db->prepare("INSERT INTO krs_progs (TITLE, PROG, PUBLISHED, ORDERING, PATTERN) VALUES (:title, :prog, 1, 1, :pattern)");
				$stmt->bindParam(':title', $title, KPDO::TYPE_VARCHAR);
				$stmt->bindParam(':prog', $route, KPDO::TYPE_VARCHAR);
				$stmt->bindParam(':pattern', $pattern, KPDO::TYPE_VARCHAR);
				$stmt->execute();

				$progId = (int) $db->lastInsertId();
				$moduleId = (int) $moduleId;

				$stmt = $db->prepare("INSERT INTO krs_progs_modules_map (MODULE_ID, PROG_ID) VALUES (:module_id, :prog_id)");
				$stmt->bindParam(':module_id', $moduleId, KPDO::TYPE_INTEGER);
				$stmt->bindParam(':prog_id', $progId, KPDO::TYPE_INTEGER);
				$stmt->execute();
			} else {
				$pendingRoutes[] = preg_replace('/[&?].*$/s', '', $module . '/' . $route . ($pattern === '' ? '.php' : ''));
			}

			$added[] = $route;
		}

		if ($added) {
			change("module $module: " . count($added) . " program(s) registered, given to no group: " . implode(', ', $added));
		} else {
			ok("module $module: every program of the installer is registered (" . count($definitions['progs']) . ")");
		}
	}
}

// ---------------------------------------------------------------------------
section('Modules, groups and programs');

$modulePaths = array();
$modules = rows($db, "SELECT ID, PARENT_ID, NAME FROM krs_modules ORDER BY ID");
$byId = array();

foreach ($modules as $module) {
	$byId[$module['ID']] = $module;
}

// module path as the menu builds it (generete_path_module)
$pathOf = function ($id) use ($byId) {
	$path = array();

	for ($guard = 0; isset($byId[$id]) && $guard < 20; $guard++) {
		array_unshift($path, $byId[$id]['NAME']);
		$id = $byId[$id]['PARENT_ID'];
	}

	return implode('/', $path);
};

foreach ($modules as $module) {
	$path = $pathOf($module['ID']);
	$progs = (int) value($db, "SELECT COUNT(*) FROM krs_progs_modules_map WHERE MODULE_ID = :id", array(':id' => (int) $module['ID']));
	$groups = (int) value($db, "SELECT COUNT(*) FROM krs_usergroups_modules_map WHERE MODULE_ID = :id", array(':id' => (int) $module['ID']));
	$modulePaths[$module['ID']] = $path;

	if ($module['NAME'] === 'admin') {
		$admins = (int) value($db, "SELECT COUNT(DISTINCT u.ID) FROM krs_users u JOIN krs_user_usergroup_map ug ON ug.USER_ID = u.ID JOIN krs_usergroups_modules_map gm ON gm.USERGROUP_ID = ug.GROUP_ID WHERE gm.MODULE_ID = :id AND u.ACTIVATION <> '' AND u.ACTIVATION <> '0'", array(':id' => (int) $module['ID']));

		if ($admins) {
			ok("module admin: $groups group(s), $admins active user(s) can enter the administration");
		} else {
			warn("module admin: no active user is in a group of the admin module, nobody can enter the administration");
		}

		continue;
	}

	$dir = DIR_MODULE . $path;
	$state = is_dir($dir) ? (is_file($dir . '/installation/install.php') ? "with installer" : "no installer") : "NOT FOUND in " . DIR_MODULE;

	if (!is_dir($dir)) {
		warn("module $path: $progs program(s), $groups group(s), folder $state");
	} else {
		ok("module $path: $progs program(s), $groups group(s), $state");
	}
}

if (!isset(array_column($modules, 'NAME', 'NAME')['admin'])) {
	warn("there is no admin module: nobody can enter the administration (the 1.0 installer creates it with the Administrator group)");
}

$noModule = (int) value($db, "SELECT COUNT(*) FROM krs_usergroups WHERE ID NOT IN (SELECT USERGROUP_ID FROM krs_usergroups_modules_map)");
ok(count_rows($db, 'krs_usergroups') . " group(s)" . ($noModule ? ", $noModule not tied to a module" : ""));

// '' counts as 0, as in the old framework
$flags = count_rows($db, 'krs_progs_usergroups_map', "READ_ENABLED NOT IN ('', '0', '1') OR WRITE_ENABLED NOT IN ('', '0', '1') OR EXECUTION_ENABLED NOT IN ('', '0', '1')");
$none = count_rows($db, 'krs_progs_usergroups_map', "READ_ENABLED <> '1' AND WRITE_ENABLED <> '1' AND EXECUTION_ENABLED <> '1'");
$all = count_rows($db, 'krs_progs_usergroups_map', "READ_ENABLED = '1' AND WRITE_ENABLED = '1' AND EXECUTION_ENABLED = '1'");
$grants = count_rows($db, 'krs_progs_usergroups_map');
$partial = $grants - $none - $all;

ok("$grants permission(s) of groups on programs: $all with every level" . ($none ? ", $none with none (no access, as before)" : ""));

if ($partial) {
	warn("$partial permission(s) with only some levels: in 1.0 EXECUTION_ENABLED means \"delete\" and the methods are checked one by one (read = index/get/list/search/view/autocomplete, delete = delete*, write = the rest), check those groups");
}

if ($flags) {
	warn("$flags permission(s) with values other than 0/1: the 1.0 reads only 1 as enabled");
}

// The 1.0 refuses the routes of a module that no program points to, so
// every controller of an installed module needs one (or const ACCESS).
$controllerProgs = array();
$broken = array();

foreach (rows($db, "SELECT p.ID, p.PROG, p.PATTERN, pm.MODULE_ID FROM krs_progs p LEFT JOIN krs_progs_modules_map pm ON pm.PROG_ID = p.ID ORDER BY p.ID") as $prog) {
	if ($prog['PATTERN'] === 'direct' || $prog['PROG'] === '' || !isset($modulePaths[$prog['MODULE_ID']])) {
		continue;
	}

	$route = preg_replace('/[&?].*$/s', '', $modulePaths[$prog['MODULE_ID']] . '/' . $prog['PROG'] . ($prog['PATTERN'] === '' ? '.php' : ''));
	$file = realpath((new Action($route))->getFile());

	if ($file) {
		$controllerProgs[$file] = true;
	} elseif (is_dir(DIR_MODULE . $modulePaths[$prog['MODULE_ID']])) {
		$broken[] = $route;
	}
}

foreach ($pendingRoutes as $route) {
	if (($file = realpath((new Action($route))->getFile()))) {
		$controllerProgs[$file] = true;
	}
}

if ($broken) {
	warn(count($broken) . " program(s) point to a controller that doesn't exist: " . implode(', ', array_slice($broken, 0, 15)) . (count($broken) > 15 ? ', ...' : ''));
}

foreach ($modules as $module) {
	$dir = DIR_MODULE . $modulePaths[$module['ID']] . '/controller';

	if ($module['NAME'] === 'admin' || $module['PARENT_ID'] != 0 || !is_dir($dir)) {
		continue;
	}

	$missing = array();
	$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));

	foreach ($files as $file) {
		if ($file->getExtension() === 'php' && !isset($controllerProgs[realpath($file->getPathname())])) {
			$code = (string) file_get_contents($file->getPathname());

			// a controller opening itself to every logged-in user
			if (!preg_match('/const\s+ACCESS\b/', $code)) {
				$missing[] = substr($file->getPathname(), strlen($dir) + 1, -4);
			}
		}
	}

	if ($missing) {
		sort($missing);
		warn("module {$modulePaths[$module['ID']]}: " . count($missing) . " controller(s) without a program, K-iwi (since 1.0) refuses them: " . implode(', ', $missing) . " (register them, from the installer of the module or in Admin > Programs, and give them to the groups)");
	} else {
		ok("module {$modulePaths[$module['ID']]}: every controller has a program");
	}
}

// ---------------------------------------------------------------------------
echo "\n" . ($apply ? "Upgrade finished" : "Report finished, nothing was written") . ": $errors error(s), $warnings warning(s).\n";

if (!$apply) {
	echo $changes ? "Run again with --apply to make the changes marked todo.\n" : "Nothing to change: the database is up to date.\n";
}

exit($errors ? 2 : 0);
