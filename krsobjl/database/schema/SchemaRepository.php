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
 * (krs_tables/krs_databases.IS_READ_ONLY). An installation whose tables
 * don't have these columns yet (tools/upgrade.php adds them) works the same,
 * without them.
 *
 * Available as $this->schema in controllers and models. Nothing is read until
 * it's used; the list of tables, every described table and every connection
 * are then kept for the rest of the request (reload() starts over).
 */
final class SchemaRepository {
	private $registry;
	private $rows = null;
	private $databases = null;
	private $tables = array();
	private $connections = array();

	public function __construct($registry) {
		$this->registry = $registry;
	}

	/**
	 * The table registered with this name (exact name first, then without
	 * regard to case), optionally only among the tables of $module. null if
	 * there's none.
	 *
	 * @return TableSchema|null
	 */
	public function table($name, $module = null) {
		$row = $this->findRow((string) $name, $module);

		if (!$row) {
			return null;
		}

		if (!isset($this->tables[$row['ID']])) {
			$this->tables[$row['ID']] = $this->build($row);
		}

		return $this->tables[$row['ID']];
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
	 * user and database as config.ini) uses the framework's connection.
	 *
	 * @return KPDO|null
	 */
	public function connection($databaseId) {
		$databaseId = (int) $databaseId;

		if (array_key_exists($databaseId, $this->connections)) {
			return $this->connections[$databaseId];
		}

		$databases = $this->databases();
		$row = isset($databases[$databaseId]) ? $databases[$databaseId] : null;

		if (!$row) {
			return $this->connections[$databaseId] = null;
		}

		$config = $this->registry->get('config');

		$same = strcasecmp((string) $row['TYPE'], (string) $config->get('database.driver')) === 0
			&& (string) $row['IP'] === (string) $config->get('database.host')
			&& (string) $row['PORT'] === (string) $config->get('database.port')
			&& (string) $row['USERNAME'] === (string) $config->get('database.user')
			&& (string) $row['NAME'] === (string) $config->get('database.name');

		return $this->connections[$databaseId] = $same ? $this->db() : new KPDO($row['TYPE'], $row['IP'], $row['PORT'], $row['USERNAME'], $row['PASSWORD'], $row['NAME']);
	}

	/**
	 * The connection a registered table lives on, without describing the
	 * table (cheaper than table($name)->getConnection()). null if the table
	 * isn't registered.
	 *
	 * @return KPDO|null
	 */
	public function connectionFor($name, $module = null) {
		$row = $this->findRow((string) $name, $module);

		return $row ? $this->connection($row['DATABASE_ID']) : null;
	}

	// forget everything read so far (e.g. after registering or altering a table)
	public function reload() {
		$this->rows = null;
		$this->databases = null;
		$this->tables = array();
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
	 * InvalidArgumentException otherwise.
	 */
	public function setFieldMetadata($table, $column, array $values, $module = null) {
		$schema = $this->table($table, $module);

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

			$refTable = $target->getName();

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

	// a column of a metadata row, '' when the installation doesn't have it
	private function value($row, $column) {
		return isset($row[$column]) ? $row[$column] : '';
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

		return null;
	}

	private function build($row) {
		$metadata = $this->metadata($row['ID']);
		$columns = $this->describe($row);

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
			'name'        => $row['NAME'],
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
	private function describe($row) {
		// the name comes from krs_tables and goes into DESCRIBE as it is: only
		// plain identifiers
		if (!preg_match('/^[A-Za-z0-9_$]+$/', $row['NAME'])) {
			return null;
		}

		$connection = $this->connection($row['DATABASE_ID']);

		if (!$connection) {
			return null;
		}

		try {
			$columns = $connection->describeTable($row['NAME']);
		} catch (KPDOException $e) {
			return null;
		}

		return is_array($columns) && $columns ? $columns : null;
	}

	private function fromColumn($column, $meta, $position) {
		$type = self::parseDbType($column['type']);

		return new FieldSchema(array(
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

		return new FieldSchema(array(
			'name'           => $meta['NAME'],
			'type'           => defined('KPDO::TYPE_' . $type) ? $type : KPDO::TYPE_VARCHAR,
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
