<?php
class UtilityDB
{  
	const SELECT_MODULE_id = 'SELECT ID FROM t:krs_modules WHERE NAME = :name';
	const SELECT_TABLE_name = 'SELECT DATABASE_ID FROM t:krs_tables WHERE NAME = :name ';
	const SELECT_TABLE_name_module = 'SELECT DATABASE_ID FROM t:krs_tables WHERE NAME = :name AND MODULE_ID = :module_id ';
	const SELECT_DB_module = 'SELECT d.ID AS DATABASE_ID FROM t:krs_databases, t:krs_modules WHERE d.MODULE_ID = m.ID AND m.NAME = :name';
	const SELECT_DB_id = 'SELECT TYPE, IP, PORT, USERNAME, PASSWORD, NAME FROM t:krs_databases WHERE ID = :id';
	
	static function getDBfromModule($module) {
		try {
			global $db;
				
			$stmt = $db->prepare(UtilityDB::SELECT_DB_module);
			$stmt->bindTable("krs_databases", "krs_databases", "d");
			$stmt->bindTable("krs_modules", "krs_modules", "m");
			$stmt->bindParam(":name", $module, KPDO::TYPE_VARCHAR);
			$stmt->execute();
		
			if (($module != "") && ($stmt->rowCount() == 0)) {
				trigger_error("Module $module not found", E_USER_WARNING);
				return FALSE;
			} else {
				$table_info = $stmt->fetch();
				$conn_db = UtilityDB::get_connection_DB($table_info['DATABASE_ID']);
				return $conn_db;
			}
		} catch (KPDOException $e) {
			trigger_error((string) $e, E_USER_WARNING);
			return FALSE;
		}
	}
	
	static function getDBfromTable($table, $module="") {
		try {
			global $db;
			
			$stmt_mod= $db->prepare(UtilityDB::SELECT_MODULE_id);
			$stmt_mod->bindTable("krs_modules", "krs_modules");
			$stmt_mod->bindParam(":name", $module, KPDO::TYPE_VARCHAR);
			$stmt_mod->execute();

			if (($stmt_mod->rowCount() == 0) && ($module!="")) {
				trigger_error("Module $module not found", E_USER_WARNING);
				return FALSE;
			} else {
					if (!$module==""){
						$table_module = $stmt_mod->fetch();
						$stmt = $db->prepare(UtilityDB::SELECT_TABLE_name_module);
						$stmt->bindTable("krs_tables", "krs_tables");
						$stmt->bindParam(":name", $table, KPDO::TYPE_VARCHAR);
						$stmt->bindParam(":module_id", $table_module['ID'], KPDO::TYPE_VARCHAR);
						$stmt->execute();
					} else { 
						$stmt = $db->prepare(UtilityDB::SELECT_TABLE_name);
						$stmt->bindTable("krs_tables", "krs_tables");
						$stmt->bindParam(":name", $table, KPDO::TYPE_VARCHAR);
						$stmt->execute();
					}		
					if ($stmt->rowCount() == 0) {
						echo "Tabella $table non trovata";
						return FALSE;
					} else {
						$table_info = $stmt->fetch();
						$conn_db = UtilityDB::get_connection_DB($table_info['DATABASE_ID']);
						return $conn_db;	
					}
			}
		} catch (KPDOException $e) {
			trigger_error((string) $e, E_USER_WARNING);
			return FALSE;
		}
	}
	
	static function get_connection_DB($database_id) {
		try {
			global $db;
			
			$stmt = $db->prepare(UtilityDB::SELECT_DB_id);
			$stmt->bindTable("krs_databases", "krs_databases");
			$stmt->bindParam(":id", $database_id, KPDO::TYPE_INTEGER);

			$stmt->execute();
			
			$database_info = $stmt->fetch();
			$database_info['ID'] = $database_id;
				
			$db2 = new KPDO($database_info['TYPE'], $database_info['IP'], $database_info['PORT'], $database_info['USERNAME'], UtilityDB::connectionPassword($database_info), $database_info['NAME']); 
							
			return $db2;
		} catch (KPDOException $e) {
			trigger_error((string) $e, E_USER_WARNING);
			return FALSE;
		}
	}
	
	private static $passwordResolver = null;

	/**
	 * A function that gives the password of a connection of krs_databases,
	 * asked before anything else: fn(array $row): ?string, $row being the
	 * krs_databases row (ID, TYPE, NAME, IP, PORT, USERNAME, PASSWORD...).
	 * null from it = not its business, the usual rules follow (see
	 * connectionPassword()). For a vault, a decryption... Register it before
	 * the first connection is opened; null removes it.
	 */
	static function setPasswordResolver($resolver) {
		if ($resolver !== null && !is_callable($resolver)) {
			throw new InvalidArgumentException('The password resolver must be callable');
		}

		self::$passwordResolver = $resolver;
	}

	/**
	 * The password to open the connection of a krs_databases row with. Its
	 * PASSWORD column holds the password itself or, to keep it out of the
	 * database, where to find it:
	 *
	 *   env:NAME          the environment variable NAME (SetEnv of Apache,
	 *                     the environment of PHP-FPM, of cron...)
	 *   file:/abs/path    the first line of a file, e.g. outside the web root
	 *                     and readable only by the web server's user
	 *
	 * The resolver of setPasswordResolver(), if any, comes first. A reference
	 * that can't be resolved throws KPDOException: the connection is never
	 * tried with the reference as the password. The message names the
	 * variable or the file, never a password.
	 */
	static function connectionPassword(array $row) {
		$id = isset($row['ID']) ? '#' . $row['ID'] : (isset($row['NAME']) ? $row['NAME'] : '');

		if (self::$passwordResolver !== null) {
			$password = call_user_func(self::$passwordResolver, $row);

			if ($password !== null) {
				return (string) $password;
			}
		}

		$stored = isset($row['PASSWORD']) ? (string) $row['PASSWORD'] : '';

		if (strncmp($stored, 'env:', 4) === 0) {
			$name = substr($stored, 4);

			if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
				throw new KPDOException("Password of connection $id: not a variable name after env:");
			}

			$password = getenv($name);

			if ($password === false && isset($_SERVER[$name]) && is_string($_SERVER[$name])) {
				$password = $_SERVER[$name];
			}

			if ($password === false) {
				throw new KPDOException("Password of connection $id: the environment variable $name isn't set");
			}

			return $password;
		}

		if (strncmp($stored, 'file:', 5) === 0) {
			$path = substr($stored, 5);

			if (!preg_match('#^(/|[A-Za-z]:[\\\\/])#', $path) || preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $path)) {
				throw new KPDOException("Password of connection $id: file: needs an absolute path, without ..");
			}

			$content = is_file($path) && is_readable($path) ? @file_get_contents($path) : false;

			if ($content === false) {
				throw new KPDOException("Password of connection $id: can't read $path");
			}

			$lines = preg_split('/\r\n|\n|\r/', $content, 2);

			return $lines[0];
		}

		return $stored;
	}

	/**
	 * Writes metadata columns of krs_fields (REF_TABLE, REF_FIELD,
	 * VALIDATION: column => value, '' = none) for the column $column of the
	 * table with ID $tableId, adding the krs_fields row if the table has none
	 * for it (type 0 and no attributes: the structure comes from the
	 * database). No checks here: SchemaRepository::setFieldMetadata() makes
	 * them, use that.
	 */
	static function setFieldMetadata($db, $tableId, $column, array $values) {
		$stmt = $db->prepare("SELECT ID FROM t:krs_fields WHERE TABLE_ID = :table_id AND NAME = :name");
		$stmt->bindTable("krs_fields", "krs_fields");
		$stmt->bindParam(":table_id", $tableId, KPDO::TYPE_INTEGER);
		$stmt->bindParam(":name", $column, KPDO::TYPE_VARCHAR);
		$stmt->execute();

		$row = $stmt->fetch(KPDO::FETCH_ASSOC);

		if ($row) {
			$fieldId = $row['ID'];
		} else {
			$zero = 0;

			$stmt = $db->prepare("INSERT INTO t:krs_fields (NAME, ATTRIBUTE, TYPE_ID, TABLE_ID) VALUES (:name, :attribute, :type_id, :table_id)");
			$stmt->bindTable("krs_fields", "krs_fields");
			$stmt->bindParam(":name", $column, KPDO::TYPE_VARCHAR);
			$stmt->bindParam(":attribute", $zero, KPDO::TYPE_VARCHAR);
			$stmt->bindParam(":type_id", $zero, KPDO::TYPE_INTEGER);
			$stmt->bindParam(":table_id", $tableId, KPDO::TYPE_INTEGER);
			$stmt->execute();

			$fieldId = $db->lastInsertId();
		}

		foreach (array('REF_TABLE', 'REF_FIELD', 'VALIDATION') as $name) {
			if (!array_key_exists($name, $values)) {
				continue;
			}

			// the column name comes from the list above, never from the caller
			$value = (string) $values[$name];

			$stmt = $db->prepare("UPDATE t:krs_fields SET " . $name . " = :value WHERE ID = :id");
			$stmt->bindTable("krs_fields", "krs_fields");
			$stmt->bindParam(":value", $value, KPDO::TYPE_VARCHAR);
			$stmt->bindParam(":id", $fieldId, KPDO::TYPE_INTEGER);
			$stmt->execute();
		}
	}

	// The columns of the framework's tables that refer to another table:
	// array(table, column, referred table, referred column ('' = its primary key))
	static function frameworkReferences() {
		return array(
			array('krs_users_modules_map', 'MODULE_ID', 'krs_modules', ''),
			array('krs_users_modules_map', 'USER_ID', 'krs_users', ''),
			array('krs_usergroups_modules_map', 'MODULE_ID', 'krs_modules', ''),
			array('krs_usergroups_modules_map', 'USERGROUP_ID', 'krs_usergroups', ''),
			array('krs_progs_modules_map', 'MODULE_ID', 'krs_modules', ''),
			array('krs_progs_modules_map', 'PROG_ID', 'krs_progs', ''),
			array('krs_menutype_modules_map', 'MODULE_ID', 'krs_modules', ''),
			array('krs_menutype_modules_map', 'MENUTYPE_ID', 'krs_menu_type', ''),
			array('krs_progs_usergroups_map', 'PROG_ID', 'krs_progs', ''),
			array('krs_progs_usergroups_map', 'GROUP_ID', 'krs_usergroups', ''),
			array('krs_user_usergroup_map', 'USER_ID', 'krs_users', ''),
			array('krs_user_usergroup_map', 'GROUP_ID', 'krs_usergroups', ''),
			array('krs_menuitems', 'MENUTYPE_ID', 'krs_menu_type', ''),
			array('krs_progs_menuitems_map', 'PROG_ID', 'krs_progs', ''),
			array('krs_progs_menuitems_map', 'MENUITEMS_ID', 'krs_menuitems', ''),
			array('krs_users_auth', 'USER_ID', 'krs_users', ''),
			array('krs_api_keys', 'USER_ID', 'krs_users', ''),
			array('krs_users_ip_rules', 'USER_ID', 'krs_users', ''),
		);
	}

	// Writes frameworkReferences() into krs_fields where the column has no
	// reference yet (a reference changed by hand stays). Returns how many it
	// wrote.
	static function applyFrameworkReferences($db) {
		$written = 0;

		foreach (UtilityDB::frameworkReferences() as $reference) {
			list($table, $column, $refTable, $refField) = $reference;

			$stmt = $db->prepare("SELECT fl.ID, fl.REF_TABLE FROM t:krs_fields AS fl INNER JOIN t:krs_tables AS tb ON tb.ID = fl.TABLE_ID WHERE tb.NAME = :table AND fl.NAME = :column");
			$stmt->bindTable("krs_fields", "krs_fields");
			$stmt->bindTable("krs_tables", "krs_tables");
			$stmt->bindParam(":table", $table, KPDO::TYPE_VARCHAR);
			$stmt->bindParam(":column", $column, KPDO::TYPE_VARCHAR);
			$stmt->execute();

			while (($row = $stmt->fetch(KPDO::FETCH_ASSOC))) {
				if ((string) $row['REF_TABLE'] !== '') {
					continue;
				}

				$update = $db->prepare("UPDATE t:krs_fields SET REF_TABLE = :ref_table, REF_FIELD = :ref_field WHERE ID = :id");
				$update->bindTable("krs_fields", "krs_fields");
				$update->bindParam(":ref_table", $refTable, KPDO::TYPE_VARCHAR);
				$update->bindParam(":ref_field", $refField, KPDO::TYPE_VARCHAR);
				$update->bindParam(":id", $row['ID'], KPDO::TYPE_INTEGER);
				$update->execute();

				$written++;
			}
		}

		return $written;
	}

	// Creates a framework table if it's missing, registering it in krs_tables
	// and krs_fields like the installer does: needed by installations made
	// before the table existed. $fields: array(NAME, KPDO type, type parameter
	// or null, KPDO attributes[, default]); the default (see
	// KPDO::defaultClause()) only goes into the table, krs_fields has no place
	// for it. Returns true if it created the table.
	static function ensureTable($db, $name, $fields) {
		$definition = UtilityDB::registerTable($db, $name, $fields);

		if ($definition === false) {
			return false;
		}

		$db->createTable($name, $definition);

		return true;
	}

	// Registers a framework table in krs_tables and krs_fields without
	// creating it: for a table the database already has (e.g. made by
	// another version of the framework). Returns the definition for
	// KPDO::createTable(), false if the table was registered already.
	static function registerTable($db, $name, $fields) {
		$stmt = $db->prepare("SELECT ID FROM t:krs_tables WHERE NAME = :name");
		$stmt->bindTable("krs_tables", "krs_tables");
		$stmt->bindParam(":name", $name, KPDO::TYPE_VARCHAR);
		$stmt->execute();

		if ($stmt->rowCount()) {
			return false;
		}

		$stmt = $db->prepare("INSERT INTO t:krs_tables (NAME, DATABASE_ID, MODULE_ID) VALUES (:name, 1, 1)");
		$stmt->bindTable("krs_tables", "krs_tables");
		$stmt->bindParam(":name", $name, KPDO::TYPE_VARCHAR);
		$stmt->execute();

		$table_id = $db->lastInsertId();

		$definition = array();

		foreach ($fields as $field) {
			list($field_name, $type_name, $type_param, $attribute) = $field;

			$type = UtilityDB::findType($db, $type_name, $type_param);

			// no attributes = 0 (KPDO binds don't accept null)
			$attribute = (int) $attribute;

			$stmt = $db->prepare("INSERT INTO t:krs_fields (NAME, ATTRIBUTE, TYPE_ID, TABLE_ID) VALUES (:name, :attribute, :type_id, :table_id)");
			$stmt->bindTable("krs_fields", "krs_fields");
			$stmt->bindParam(":name", $field_name, KPDO::TYPE_VARCHAR);
			$stmt->bindParam(":attribute", $attribute, KPDO::TYPE_VARCHAR);
			$stmt->bindParam(":type_id", $type['ID'], KPDO::TYPE_INTEGER);
			$stmt->bindParam(":table_id", $table_id, KPDO::TYPE_INTEGER);
			$stmt->execute();

			$column = array($field_name, array($type['NAME'], $type['PARAM']), $attribute);

			if (array_key_exists(4, $field)) {
				$column[] = $field[4];
			}

			$definition[] = $column;
		}

		return $definition;
	}

	// The per-user IP access rules (see Auth::auth_ip_allowed()), as
	// ensureTable() wants them: the same columns as the table K-iwi 2 made,
	// so an existing one is used as it is
	static function ipRulesTable() {
		return array(
			array('ID',           KPDO::TYPE_INTEGER,  null,  KPDO::PRIMARY_KEY|KPDO::NOT_NULL|KPDO::AUTO_INCREMENT),
			array('USER_ID',      KPDO::TYPE_INTEGER,  null,  KPDO::NOT_NULL|KPDO::INDEX),
			array('TYPE',         KPDO::TYPE_VARCHAR,  '255', KPDO::NOT_NULL),
			array('VALUE',        KPDO::TYPE_VARCHAR,  '255', KPDO::NOT_NULL),
			array('ENABLED',      KPDO::TYPE_SMALLINT, null,  KPDO::NOT_NULL),
			array('NOTE',         KPDO::TYPE_VARCHAR,  '255', null),
			array('CREATED_DATE', KPDO::TYPE_INTEGER,  null,  KPDO::NOT_NULL),
			array('CREATED_TIME', KPDO::TYPE_VARCHAR,  '255', KPDO::NOT_NULL),
		);
	}

	private static function findType($db, $name, $param) {
		$stmt = $db->prepare("SELECT * FROM t:krs_types WHERE NAME = :name");
		$stmt->bindTable("krs_types", "krs_types");
		$stmt->bindParam(":name", $name, KPDO::TYPE_VARCHAR);
		$stmt->execute();

		while (($type = $stmt->fetch(KPDO::FETCH_ASSOC))) {
			if ($param === null || $type['PARAM'] == $param) {
				return $type;
			}
		}

		throw new KPDOException("Tipo $name non trovato in krs_types");
	}
}
?>