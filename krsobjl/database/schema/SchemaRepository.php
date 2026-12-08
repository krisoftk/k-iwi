<?php
/**
 * The tables the framework knows (krs_tables) and their columns, as objects:
 *
 *   $table = $this->schema->table('orders');            // TableSchema, null if not registered
 *   $table->getSinglePrimaryKey()->getName();           // "ID"
 *   foreach ($table->getFields() as $field) { ... }     // FieldSchema, in table order
 *   $table->getConnection();                            // the KPDO it lives on
 *
 * The structure of a table comes from the database it lives on (the
 * connection of its krs_databases row), so it's always the real one, for the
 * framework's tables and for the ones registered with Admin > Tools > Import
 * Tables alike. The metadata of krs_fields, when the table has them, are
 * attached to the matching columns; when the database can't describe the
 * table (an ODBC driver, a table not created yet) the columns come from
 * krs_fields alone.
 *
 * Metadata the database doesn't know (since 2.0, all optional, see
 * setFieldMetadata()): the column another table's column refers to
 * (krs_fields.REF_TABLE/REF_FIELD), validation rules (krs_fields.VALIDATION,
 * see FieldSchema::validate()), read-only tables and connections
 * (krs_tables/krs_databases.IS_READ_ONLY), a second name to find a table
 * or a connection by (krs_tables/krs_databases.ALIAS), tables and connections
 * turned off (krs_tables/krs_databases.IS_ACTIVE = 0, see setTableOptions()),
 * rules for every column of a type (krs_types.BASE_VALIDATION, see
 * setTypeValidation()), the SQL dialect of a connection
 * (krs_databases.DIALECT, see dialect()). An installation whose tables don't have these
 * columns yet (tools/upgrade.php adds them) works the same, without them.
 *
 * The framework's own tables (krs_*) and its own connection are always
 * active, whatever IS_ACTIVE says: the framework can't work without them.
 *
 * Tables per tenant (since 2.0): the same tables once for each company,
 * customer... A table is per tenant when {tenant} is in its name
 * (krs_tables.NAME app_{tenant}_items: tables side by side in one database)
 * or in the database name of its connection (krs_databases.NAME
 * shop_{tenant}: one database, or library on IBM i, for each tenant). It's
 * registered once, best with an alias (items); table('items', null, '3')
 * is then app_3_items, or items in shop_3. A tenant is letters, digits and
 * _ (see isTenant()). The columns are described on the tenant's table;
 * table('items') without a tenant is the template (TableSchema::isPerTenant()):
 * no connection, the columns of krs_fields only.
 *
 * Available as $this->schema in controllers and models. Nothing is read until
 * it's used; the list of tables, every described table and every connection
 * are then kept for the rest of the request (reload() starts over).
 */
final class SchemaRepository {
	// in krs_tables.NAME or krs_databases.NAME: the place of the tenant
	const TENANT = '{tenant}';

	private $registry;
	private $rows = null;
	private $databases = null;
	private $types = null;
	private $tables = array();
	private $connections = array();

	public function __construct($registry) {
		$this->registry = $registry;
	}

	/**
	 * The table registered with this name (exact name first, then without
	 * regard to case, then the same for the aliases: a name always wins over
	 * an alias), optionally only among the tables of $module. null if there's
	 * none. An inactive table is returned too: see TableSchema::isActive().
	 *
	 * $tenant: for a table per tenant, the tenant's table (null: the
	 * template); ignored for the other tables. InvalidArgumentException if
	 * it isn't a tenant (see isTenant()).
	 *
	 * @return TableSchema|null
	 */
	public function table($name, $module = null, $tenant = null) {
		$row = $this->findRow((string) $name, $module);

		if (!$row) {
			return null;
		}

		$tenant = $this->rowPerTenant($row) ? self::tenant($tenant) : null;
		$key = $row['ID'] . ($tenant !== null ? '|' . $tenant : '');

		if (!isset($this->tables[$key])) {
			$this->tables[$key] = $this->build($row, $tenant);
		}

		return $this->tables[$key];
	}

	// a valid tenant: letters, digits and _, at most 32
	public static function isTenant($tenant) {
		return (is_string($tenant) || is_int($tenant)) && preg_match('/^[A-Za-z0-9_]{1,32}$/', (string) $tenant) === 1;
	}

	// {tenant} in a name of krs_tables or krs_databases
	public static function hasTenant($name) {
		return strpos((string) $name, self::TENANT) !== false;
	}

	// $tenant as a string, null for null; InvalidArgumentException if invalid
	private static function tenant($tenant) {
		if ($tenant === null) {
			return null;
		}

		if (!self::isTenant($tenant)) {
			throw new InvalidArgumentException("Not a tenant (letters, digits and _, at most 32): " . (is_scalar($tenant) ? $tenant : gettype($tenant)));
		}

		return (string) $tenant;
	}

	public function hasTable($name, $module = null) {
		return $this->findRow((string) $name, $module) !== null;
	}

	/**
	 * Names of the registered tables, optionally of one module only.
	 *
	 * @return string[]
	 */
	public function tables($module = null) {
		$names = array();

		foreach ($this->rows() as $row) {
			if ($module === null || strcasecmp((string) $row['MODULE'], (string) $module) === 0) {
				$names[] = $row['NAME'];
			}
		}

		return $names;
	}

	/**
	 * KPDO connection of a krs_databases row, opened once per request. The
	 * row that names the framework's own database (same driver, host, port,
	 * user and database as config.ini) uses the framework's connection. null
	 * for an unknown row and for an inactive one (IS_ACTIVE = 0): nothing is
	 * opened to a database turned off. The password may be a reference (see
	 * UtilityDB::connectionPassword()); one that can't be resolved throws
	 * KPDOException, as a failed connection does.
	 *
	 * A row with {tenant} in its database name (one database per tenant)
	 * needs $tenant: the connection to that tenant's database, null without.
	 *
	 * @return KPDO|null
	 */
	public function connection($databaseId, $tenant = null) {
		$databaseId = (int) $databaseId;
		$databases = $this->databases();
		$row = isset($databases[$databaseId]) ? $databases[$databaseId] : null;
		$perTenant = $row && self::hasTenant($row['NAME']);
		$tenant = $perTenant ? self::tenant($tenant) : null;
		$key = $databaseId . ($tenant !== null ? '|' . $tenant : '');

		if (array_key_exists($key, $this->connections)) {
			return $this->connections[$key];
		}

		if (!$row || !$this->databaseActive($row) || ($perTenant && $tenant === null)) {
			return $this->connections[$key] = null;
		}

		return $this->connections[$key] = $this->isFrameworkDatabase($row) ? $this->db() : new KPDO($row['TYPE'], $row['IP'], $row['PORT'], $row['USERNAME'], UtilityDB::connectionPassword($row), self::fill($row['NAME'], $tenant));
	}

	/**
	 * The ID of the krs_databases row with this alias, or else with this
	 * database name (exact first, then without regard to case), null if
	 * there's none: a connection named the same on every installation, whose
	 * ID may differ. $this->schema->connection($this->schema->databaseId('erp'))
	 */
	public function databaseId($name) {
		$name = (string) $name;

		foreach (array('ALIAS', 'NAME') as $column) {
			foreach (array(true, false) as $exact) {
				foreach ($this->databases() as $id => $row) {
					$value = (string) $this->value($row, $column);

					if ($value !== '' && ($exact ? $value === $name : strcasecmp($value, $name) === 0)) {
						return $id;
					}
				}
			}
		}

		return null;
	}

	/**
	 * The SQL dialect of a krs_databases row (see OrmDialect): its DIALECT,
	 * or else the one of its driver (TYPE mysql: 'mysql'); null when it
	 * can't be known (an ODBC connection without DIALECT) or there's no row.
	 */
	public function dialect($databaseId) {
		$databases = $this->databases();
		$row = isset($databases[(int) $databaseId]) ? $databases[(int) $databaseId] : null;

		if (!$row) {
			return null;
		}

		$dialect = strtolower(trim((string) $this->value($row, 'DIALECT')));

		if ($dialect !== '') {
			return $dialect;
		}

		return strcasecmp(trim((string) $row['TYPE']), 'mysql') === 0 ? 'mysql' : null;
	}

	/**
	 * The connection a registered table lives on, without describing the
	 * table (cheaper than table($name)->getConnection()). null if the table
	 * isn't registered.
	 *
	 * @return KPDO|null
	 */
	public function connectionFor($name, $module = null, $tenant = null) {
		$row = $this->findRow((string) $name, $module);

		return $row ? $this->connection($row['DATABASE_ID'], $this->rowPerTenant($row) ? $tenant : null) : null;
	}

	// forget everything read so far (e.g. after registering or altering a table)
	public function reload() {
		$this->rows = null;
		$this->databases = null;
		$this->types = null;
		$this->tables = array();
		$this->connections = array();
	}

	/**
	 * The columns whose metadata refer to $table (REF_TABLE): array of
	 * array('table' => ..., 'field' => ..., 'ref_field' => ... ('' = its
	 * primary key)). Read from krs_fields only, without describing any table.
	 */
	public function referencesTo($table) {
		try {
			$stmt = $this->db()->prepare("SELECT tb.NAME AS TABLE_NAME, fl.NAME AS FIELD_NAME, fl.REF_FIELD FROM t:krs_fields AS fl INNER JOIN t:krs_tables AS tb ON tb.ID = fl.TABLE_ID WHERE fl.REF_TABLE = :table ORDER BY tb.NAME, fl.ID");
			$stmt->bindTable("krs_fields", "krs_fields");
			$stmt->bindTable("krs_tables", "krs_tables");
			$stmt->bindParam(":table", $table, KPDO::TYPE_VARCHAR);
			$stmt->execute();
		} catch (KPDOException $e) {
			// krs_fields without REF_TABLE: an installation not upgraded to 2.0
			return array();
		}

		$references = array();

		while (($row = $stmt->fetch(KPDO::FETCH_ASSOC))) {
			$references[] = array('table' => $row['TABLE_NAME'], 'field' => $row['FIELD_NAME'], 'ref_field' => (string) $row['REF_FIELD']);
		}

		return $references;
	}

	/**
	 * Writes the metadata of a column of a registered table into krs_fields
	 * (adding its row if the table has none, as for the tables registered with
	 * Import Tables). $values, any of:
	 *
	 *   'ref_table'  => 'krs_users'          registered table the column refers to, '' = none
	 *   'ref_field'  => 'ID'                 column of ref_table, '' = its primary key
	 *   'validation' => 'required|email'     rules, see FieldSchema::validate(), '' = none
	 *
	 * Checked before writing: the table and the column exist, the referred
	 * table and column exist, the rules are known. Throws
	 * InvalidArgumentException otherwise. For a table per tenant the
	 * metadata are the same for every tenant: $tenant names one whose table
	 * has the column (the template knows only the columns of krs_fields).
	 */
	public function setFieldMetadata($table, $column, array $values, $module = null, $tenant = null) {
		$schema = $this->table($table, $module, $tenant);

		if (!$schema) {
			throw new InvalidArgumentException("Table not registered: $table");
		}

		$field = $schema->getField($column);

		if (!$field) {
			throw new InvalidArgumentException("No column $column in $table");
		}

		$unknown = array_diff(array_keys($values), array('ref_table', 'ref_field', 'validation'));

		if ($unknown) {
			throw new InvalidArgumentException('Unknown metadata: ' . implode(', ', $unknown));
		}

		$meta = $field->getMetadata();
		$refTable = array_key_exists('ref_table', $values) ? trim((string) $values['ref_table']) : ($meta ? (string) $this->value($meta, 'REF_TABLE') : '');
		$refField = array_key_exists('ref_field', $values) ? trim((string) $values['ref_field']) : ($meta ? (string) $this->value($meta, 'REF_FIELD') : '');

		if ($refTable === '') {
			$refField = '';
		} else {
			$target = $this->table($refTable);

			if (!$target) {
				throw new InvalidArgumentException("Table not registered: $refTable");
			}

			$refTable = $target->getRegisteredName();

			if ($refField !== '') {
				if (!$target->getField($refField)) {
					throw new InvalidArgumentException("No column $refField in $refTable");
				}

				$refField = $target->getField($refField)->getName();
			} elseif (!$target->getSinglePrimaryKey()) {
				throw new InvalidArgumentException("$refTable has no single-column primary key: give ref_field");
			}
		}

		$update = array('REF_TABLE' => $refTable, 'REF_FIELD' => $refField);

		if (array_key_exists('validation', $values)) {
			$rules = FieldSchema::parseRules((string) $values['validation']);

			if ($rules === false) {
				throw new InvalidArgumentException('Unknown or malformed validation rules: ' . $values['validation']);
			}

			$update['VALIDATION'] = FieldSchema::formatRules($rules);
		}

		UtilityDB::setFieldMetadata($this->db(), $schema->getId(), $field->getName(), $update);

		$this->reload();
	}

	/**
	 * Writes the options of a registered table into krs_tables. $values, any of:
	 *
	 *   'alias'     => 'orders'   another name table() finds it by, '' = none
	 *   'active'    => false      false: the ORM refuses the table
	 *   'read_only' => true       true: the ORM doesn't write to it
	 *
	 * An alias is a plain name (letters, digits, _), not the name or the
	 * alias of another table. The framework's tables (krs_*) can't be turned
	 * off. Throws InvalidArgumentException, or RuntimeException when
	 * krs_tables doesn't have the columns yet (tools/upgrade.php).
	 */
	public function setTableOptions($table, array $values, $module = null) {
		$row = $this->findRow((string) $table, $module);

		if (!$row) {
			throw new InvalidArgumentException("Table not registered: $table");
		}

		$update = $this->options($values, isset($values['active']) && !$values['active'] && self::isFrameworkTable($row['NAME']) ? "{$row['NAME']} is a table of the framework: it can't be turned off" : null);

		if (array_key_exists('ALIAS', $update) && $update['ALIAS'] !== null) {
			foreach ($this->rows() as $other) {
				if ($other['ID'] != $row['ID'] && (strcasecmp($other['NAME'], $update['ALIAS']) === 0 || strcasecmp((string) $this->value($other, 'ALIAS'), $update['ALIAS']) === 0)) {
					throw new InvalidArgumentException("Alias {$update['ALIAS']} already names the table {$other['NAME']}");
				}
			}
		}

		$this->update('krs_tables', $row['ID'], $update);
	}

	/**
	 * Writes the options of a krs_databases row (its ID, see databaseId()):
	 * 'alias', 'active', 'read_only' as for setTableOptions(), and
	 *
	 *   'dialect' => 'db2i'      the SQL the ORM writes for it (OrmDialect:
	 *                            mysql, db2i); '' = the driver's (mysql for
	 *                            TYPE mysql, none for odbc)
	 *
	 * An alias isn't the alias or the name of another row. The framework's
	 * own connection can't be turned off.
	 */
	public function setDatabaseOptions($databaseId, array $values) {
		$databases = $this->databases();
		$row = isset($databases[(int) $databaseId]) ? $databases[(int) $databaseId] : null;

		if (!$row) {
			throw new InvalidArgumentException("No connection with ID $databaseId");
		}

		$dialect = array();

		if (array_key_exists('dialect', $values)) {
			$name = strtolower(trim((string) $values['dialect']));

			if ($name !== '' && !in_array($name, OrmDialect::names(), true)) {
				throw new InvalidArgumentException("Unknown SQL dialect: $name (" . implode(', ', OrmDialect::names()) . ")");
			}

			$dialect['DIALECT'] = $name === '' ? null : $name;
			unset($values['dialect']);
		}

		$update = $dialect + $this->options($values, isset($values['active']) && !$values['active'] && $this->isFrameworkDatabase($row) ? "The framework's own connection can't be turned off" : null);

		if (array_key_exists('ALIAS', $update) && $update['ALIAS'] !== null) {
			foreach ($databases as $id => $other) {
				if ($id != $row['ID'] && (strcasecmp((string) $other['NAME'], $update['ALIAS']) === 0 || strcasecmp((string) $this->value($other, 'ALIAS'), $update['ALIAS']) === 0)) {
					throw new InvalidArgumentException("Alias {$update['ALIAS']} already names the connection #$id");
				}
			}
		}

		$this->update('krs_databases', $row['ID'], $update);
	}

	/**
	 * Writes the rules every column of a KPDO type must follow
	 * (krs_types.BASE_VALIDATION, same rules as FieldSchema::validate(), ''
	 * = none) into the krs_types rows of that type: all of them, or only the
	 * one with that PARAM (e.g. KPDO::TYPE_VARCHAR, '255'). The rules of a
	 * column (krs_fields.VALIDATION) are added to them and win over a rule of
	 * the same name. Returns how many rows it wrote.
	 *
	 * The type of a column: its krs_fields row's, if it has one; otherwise the
	 * krs_types row with its KPDO type and its length (PARAM), or else the one
	 * with its KPDO type and no PARAM, which stands for every length; none
	 * otherwise (a varchar(45) column of an imported table doesn't take the
	 * rules of VARCHAR 255).
	 */
	public function setTypeValidation($type, $rules, $param = null) {
		$parsed = FieldSchema::parseRules((string) $rules);

		if ($parsed === false) {
			throw new InvalidArgumentException('Unknown or malformed validation rules: ' . $rules);
		}

		$ids = array();

		foreach ($this->types() as $id => $row) {
			if (strcasecmp((string) $row['NAME'], (string) $type) === 0 && ($param === null || (string) $row['PARAM'] === (string) $param)) {
				$ids[] = $id;
			}
		}

		if (!$ids) {
			throw new InvalidArgumentException("No type $type" . ($param === null ? '' : " ($param)") . " in krs_types");
		}

		foreach ($ids as $id) {
			$this->update('krs_types', $id, array('BASE_VALIDATION' => FieldSchema::formatRules($parsed)));
		}

		return count($ids);
	}

	// ------------------------------------------------------------------ internals

	private function db() {
		return $this->registry->get('db');
	}

	private function rows() {
		if ($this->rows === null) {
			// tb.*: IS_READ_ONLY only exists once upgraded to 2.0
			$stmt = $this->db()->prepare("SELECT tb.*, md.NAME AS MODULE FROM t:krs_tables AS tb LEFT JOIN t:krs_modules AS md ON md.ID = tb.MODULE_ID ORDER BY tb.ID");
			$stmt->bindTable("krs_tables", "krs_tables");
			$stmt->bindTable("krs_modules", "krs_modules");
			$stmt->execute();

			$this->rows = $stmt->fetchAll(KPDO::FETCH_ASSOC);
		}

		return $this->rows;
	}

	// krs_databases, by ID
	private function databases() {
		if ($this->databases === null) {
			$stmt = $this->db()->prepare("SELECT * FROM t:krs_databases");
			$stmt->bindTable("krs_databases", "krs_databases");
			$stmt->execute();

			$this->databases = array();

			while (($row = $stmt->fetch(KPDO::FETCH_ASSOC))) {
				$this->databases[(int) $row['ID']] = $row;
			}
		}

		return $this->databases;
	}

	// krs_types, by ID
	private function types() {
		if ($this->types === null) {
			$stmt = $this->db()->prepare("SELECT * FROM t:krs_types ORDER BY ID");
			$stmt->bindTable("krs_types", "krs_types");
			$stmt->execute();

			$this->types = array();

			while (($row = $stmt->fetch(KPDO::FETCH_ASSOC))) {
				$this->types[(int) $row['ID']] = $row;
			}
		}

		return $this->types;
	}

	// the rules of krs_types.BASE_VALIDATION for a column (see setTypeValidation())
	private function typeRules($type, $length, $meta) {
		$types = $this->types();
		$row = null;

		if ($meta && isset($types[(int) $meta['TYPE_ID']])) {
			$row = $types[(int) $meta['TYPE_ID']];
		} else {
			foreach ($types as $candidate) {
				if (strcasecmp((string) $candidate['NAME'], (string) $type) !== 0) {
					continue;
				}

				$param = trim((string) $candidate['PARAM']);

				if ($length !== null && $param === (string) $length) {
					$row = $candidate;
					break;
				}

				// no PARAM ('null' as the installer writes it for CLOB): any length
				if ($row === null && ($param === '' || strcasecmp($param, 'null') === 0)) {
					$row = $candidate;
				}
			}
		}

		// rules written by hand in the database: the unknown ones are ignored
		return $row ? FieldSchema::parseRules((string) $this->value($row, 'BASE_VALIDATION'), false) : array();
	}

	// a column of a metadata row, '' when the installation doesn't have it
	private function value($row, $column) {
		return isset($row[$column]) ? $row[$column] : '';
	}

	// IS_ACTIVE = 0 turns a row off; no column (not upgraded) or NULL = active
	private static function flagOff($row) {
		return isset($row['IS_ACTIVE']) && (string) $row['IS_ACTIVE'] !== '' && (int) $row['IS_ACTIVE'] === 0;
	}

	private static function isFrameworkTable($name) {
		return stripos((string) $name, 'krs_') === 0;
	}

	// the krs_databases row of the framework's own database (as config.ini)
	private function isFrameworkDatabase($row) {
		$config = $this->registry->get('config');

		return strcasecmp((string) $row['TYPE'], (string) $config->get('database.driver')) === 0
			&& (string) $row['IP'] === (string) $config->get('database.host')
			&& (string) $row['PORT'] === (string) $config->get('database.port')
			&& (string) $row['USERNAME'] === (string) $config->get('database.user')
			&& (string) $row['NAME'] === (string) $config->get('database.name');
	}

	private function databaseActive($row) {
		return !self::flagOff($row) || $this->isFrameworkDatabase($row);
	}

	// 'alias'/'active'/'read_only' -> columns of krs_tables/krs_databases
	private function options(array $values, $refuseOff) {
		$unknown = array_diff(array_keys($values), array('alias', 'active', 'read_only'));

		if ($unknown) {
			throw new InvalidArgumentException('Unknown options: ' . implode(', ', $unknown));
		}

		if ($refuseOff !== null) {
			throw new InvalidArgumentException($refuseOff);
		}

		$update = array();

		if (array_key_exists('alias', $values)) {
			$alias = trim((string) $values['alias']);

			if ($alias !== '' && !preg_match('/^[A-Za-z0-9_]{1,45}$/', $alias)) {
				throw new InvalidArgumentException("Not a plain name of at most 45 characters: $alias");
			}

			$update['ALIAS'] = $alias === '' ? null : $alias;
		}

		if (array_key_exists('active', $values)) {
			$update['IS_ACTIVE'] = $values['active'] ? 1 : 0;
		}

		if (array_key_exists('read_only', $values)) {
			$update['IS_READ_ONLY'] = $values['read_only'] ? 1 : 0;
		}

		return $update;
	}

	// UPDATE of a row of a metadata table: table and column names come from
	// the code above, never from the caller
	private function update($table, $id, array $values) {
		try {
			foreach ($values as $column => $value) {
				$stmt = $this->db()->prepare("UPDATE t:$table SET $column = " . ($value === null ? "NULL" : ":value") . " WHERE ID = :id");
				$stmt->bindTable($table, $table);

				if ($value !== null) {
					$stmt->bindParam(":value", $values[$column], is_int($value) ? KPDO::TYPE_INTEGER : KPDO::TYPE_VARCHAR);
				}

				$stmt->bindParam(":id", $id, KPDO::TYPE_INTEGER);
				$stmt->execute();
			}
		} catch (KPDOException $e) {
			throw new RuntimeException("$table can't be written (" . implode(', ', array_keys($values)) . "): run tools/upgrade.php --apply. " . $e->getMessage(), 0, $e);
		}

		$this->reload();
	}

	private function findRow($name, $module) {
		$candidates = array();

		foreach ($this->rows() as $row) {
			if ($module === null || strcasecmp((string) $row['MODULE'], (string) $module) === 0) {
				$candidates[] = $row;
			}
		}

		foreach ($candidates as $row) {
			if ($row['NAME'] === $name) {
				return $row;
			}
		}

		foreach ($candidates as $row) {
			if (strcasecmp($row['NAME'], $name) === 0) {
				return $row;
			}
		}

		foreach (array(true, false) as $exact) {
			foreach ($candidates as $row) {
				$alias = (string) $this->value($row, 'ALIAS');

				if ($alias !== '' && ($exact ? $alias === $name : strcasecmp($alias, $name) === 0)) {
					return $row;
				}
			}
		}

		return null;
	}

	// {tenant} filled in
	private static function fill($name, $tenant) {
		return $tenant === null ? (string) $name : str_replace(self::TENANT, $tenant, (string) $name);
	}

	// {tenant} in the name of the table or of its connection's database
	private function rowPerTenant($row) {
		if (self::hasTenant($row['NAME'])) {
			return true;
		}

		$databases = $this->databases();

		return isset($databases[(int) $row['DATABASE_ID']]) && self::hasTenant($databases[(int) $row['DATABASE_ID']]['NAME']);
	}

	private function build($row, $tenant) {
		$perTenant = $this->rowPerTenant($row);
		$metadata = $this->metadata($row['ID']);
		$columns = $perTenant && $tenant === null ? null : $this->describe($row, $tenant);

		$fields = array();

		if ($columns !== null) {
			foreach ($columns as $i => $column) {
				$key = strtolower($column['field']);

				$fields[] = $this->fromColumn($column, isset($metadata[$key]) ? $metadata[$key] : null, $i + 1);
			}
		} else {
			$i = 0;

			foreach ($metadata as $meta) {
				$fields[] = $this->fromMetadata($meta, ++$i);
			}
		}

		$databases = $this->databases();
		$database = isset($databases[(int) $row['DATABASE_ID']]) ? $databases[(int) $row['DATABASE_ID']] : array();

		return new TableSchema($this, array(
			'id'          => $row['ID'],
			'name'        => self::fill($row['NAME'], $tenant),
			'registered_name' => $row['NAME'],
			'per_tenant'  => $perTenant,
			'tenant'      => $tenant,
			'schema_name' => $database ? self::fill($database['NAME'], $tenant) : '',
			'server'      => $database ? strtolower(implode('|', array(trim($database['TYPE']), trim($database['IP']), trim($database['PORT']), trim($database['USERNAME']), (string) $this->dialect($row['DATABASE_ID'])))) : '#' . $row['DATABASE_ID'],
			'alias'       => (string) $this->value($row, 'ALIAS'),
			'active'      => self::isFrameworkTable($row['NAME']) || (!self::flagOff($row) && (!$database || $this->databaseActive($database))),
			'database_id' => $row['DATABASE_ID'],
			'module_id'   => $row['MODULE_ID'],
			'module'      => (string) $row['MODULE'],
			'exists'      => $columns !== null,
			'read_only'   => (int) $this->value($row, 'IS_READ_ONLY') === 1 || (int) $this->value($database, 'IS_READ_ONLY') === 1,
		), $fields);
	}

	// krs_fields of the table (with its krs_types), keyed by lower-case name
	private function metadata($tableId) {
		$stmt = $this->db()->prepare("SELECT fl.*, ty.NAME AS TYPE_NAME, ty.PARAM AS TYPE_PARAM FROM t:krs_fields AS fl LEFT JOIN t:krs_types AS ty ON ty.ID = fl.TYPE_ID WHERE fl.TABLE_ID = :table_id ORDER BY fl.ID");
		$stmt->bindTable("krs_fields", "krs_fields");
		$stmt->bindTable("krs_types", "krs_types");
		$stmt->bindParam(":table_id", $tableId, KPDO::TYPE_INTEGER);
		$stmt->execute();

		$metadata = array();

		while (($meta = $stmt->fetch(KPDO::FETCH_ASSOC))) {
			$metadata[strtolower($meta['NAME'])] = $meta;
		}

		return $metadata;
	}

	// the columns as the database reports them, null if it can't
	private function describe($row, $tenant) {
		$name = self::fill($row['NAME'], $tenant);

		// the name comes from krs_tables and goes into DESCRIBE as it is: only
		// plain identifiers
		if (!preg_match('/^[A-Za-z0-9_$]+$/', $name)) {
			return null;
		}

		$connection = $this->connection($row['DATABASE_ID'], $tenant);

		if (!$connection) {
			return null;
		}

		try {
			$columns = $connection->describeTable($name);
		} catch (KPDOException $e) {
			return null;
		}

		return is_array($columns) && $columns ? $columns : null;
	}

	private function fromColumn($column, $meta, $position) {
		$type = self::parseDbType($column['type']);

		return new FieldSchema(array(
			'type_rules'     => $this->typeRules($type['type'], $type['length'], $meta),
			'name'           => $column['field'],
			'type'           => $type['type'],
			'db_type'        => $column['type'],
			'length'         => $type['length'],
			'scale'          => $type['scale'],
			'unsigned'       => $type['unsigned'],
			'nullable'       => strtoupper((string) $column['is_null']) === 'YES',
			'primary_key'    => $column['key'] === 'PRI',
			'unique'         => $column['key'] === 'UNI',
			'index'          => $column['key'] === 'MUL',
			'auto_increment' => stripos((string) $column['extra'], 'auto_increment') !== false,
			'default'        => array_key_exists('default', $column) ? $column['default'] : null,
			'metadata'       => $meta,
			'position'       => $position,
		));
	}

	private function fromMetadata($meta, $position) {
		$attribute = (int) $meta['ATTRIBUTE'];
		$type = strtoupper((string) $meta['TYPE_NAME']);
		$param = (string) $meta['TYPE_PARAM'];
		$kpdoType = defined('KPDO::TYPE_' . $type) ? $type : KPDO::TYPE_VARCHAR;

		return new FieldSchema(array(
			'type_rules'     => $this->typeRules($kpdoType, ctype_digit($param) ? (int) $param : null, $meta),
			'name'           => $meta['NAME'],
			'type'           => $kpdoType,
			'length'         => ctype_digit($param) ? (int) $param : null,
			'nullable'       => !($attribute & KPDO::NOT_NULL),
			'primary_key'    => (bool) ($attribute & KPDO::PRIMARY_KEY),
			'unique'         => (bool) ($attribute & KPDO::UNIQUE),
			'index'          => (bool) ($attribute & KPDO::INDEX),
			'auto_increment' => (bool) ($attribute & KPDO::AUTO_INCREMENT),
			'metadata'       => $meta,
			'position'       => $position,
		));
	}

	/**
	 * A column type as MySQL/MariaDB write it ("varchar(45)", "int(10) unsigned",
	 * "decimal(12,3)", "enum('a','b')") -> KPDO type, length, scale, unsigned.
	 */
	public static function parseDbType($dbType) {
		$dbType = strtolower(trim((string) $dbType));

		preg_match('/^([a-z]+)\s*(?:\(([^)]*)\))?\s*(.*)$/', $dbType, $match);

		$base = isset($match[1]) ? $match[1] : '';
		$args = isset($match[2]) ? $match[2] : '';
		$rest = isset($match[3]) ? $match[3] : '';

		$length = $scale = null;

		if (preg_match('/^\s*(\d+)\s*(?:,\s*(\d+)\s*)?$/', $args, $numbers)) {
			$length = (int) $numbers[1];
			$scale = isset($numbers[2]) ? (int) $numbers[2] : null;
		}

		$map = array(
			'tinyint' => KPDO::TYPE_SMALLINT, 'smallint' => KPDO::TYPE_SMALLINT, 'year' => KPDO::TYPE_SMALLINT,
			'mediumint' => KPDO::TYPE_INTEGER, 'int' => KPDO::TYPE_INTEGER, 'integer' => KPDO::TYPE_INTEGER, 'bit' => KPDO::TYPE_INTEGER,
			'bigint' => KPDO::TYPE_BIGINT,
			'decimal' => KPDO::TYPE_DECIMAL, 'numeric' => KPDO::TYPE_DECIMAL, 'dec' => KPDO::TYPE_DECIMAL, 'fixed' => KPDO::TYPE_DECIMAL,
			'float' => KPDO::TYPE_FLOAT, 'double' => KPDO::TYPE_DOUBLE, 'real' => KPDO::TYPE_REAL,
			'bool' => KPDO::TYPE_BOOLEAN, 'boolean' => KPDO::TYPE_BOOLEAN,
			'char' => KPDO::TYPE_CHAR, 'varchar' => KPDO::TYPE_VARCHAR, 'enum' => KPDO::TYPE_VARCHAR, 'set' => KPDO::TYPE_VARCHAR,
			'binary' => KPDO::TYPE_BLOB, 'varbinary' => KPDO::TYPE_BLOB,
			'tinytext' => KPDO::TYPE_TEXT, 'text' => KPDO::TYPE_TEXT, 'mediumtext' => KPDO::TYPE_TEXT, 'longtext' => KPDO::TYPE_TEXT, 'json' => KPDO::TYPE_TEXT,
			'tinyblob' => KPDO::TYPE_BLOB, 'blob' => KPDO::TYPE_BLOB, 'mediumblob' => KPDO::TYPE_BLOB, 'longblob' => KPDO::TYPE_BLOB,
			'date' => KPDO::TYPE_DATE, 'time' => KPDO::TYPE_TIME, 'datetime' => KPDO::TYPE_DATETIME, 'timestamp' => KPDO::TYPE_TIMESTAMP,
		);

		// the length of an enum/set is that of its longest value
		if (($base === 'enum' || $base === 'set') && preg_match_all("/'((?:[^']|'')*)'/", $args, $values)) {
			$length = max(array_map('strlen', $values[1]));
			$scale = null;
		}

		return array(
			'type'     => isset($map[$base]) ? $map[$base] : KPDO::TYPE_VARCHAR,
			'length'   => $length,
			'scale'    => $scale,
			'unsigned' => strpos($rest, 'unsigned') !== false,
		);
	}
}
?>
