<?php
/**
 * What changes from one database to another in the SQL the ORM writes:
 * quoting of names, pagination, the functions of OrmQuery, the escape of
 * LIKE, the value an identity column got, how values come back.
 *
 * The dialect of a connection is its krs_databases.DIALECT ('mysql',
 * 'db2i'), or else the one of its driver (TYPE mysql: 'mysql'). An ODBC
 * connection doesn't say what's behind it: its dialect has to be declared
 * (see SchemaRepository::setDatabaseOptions()).
 */
abstract class OrmDialect {
	private static $dialects = array();

	// the dialect with this name ('mysql', 'db2i'), null if there's none
	public static function get($name) {
		$name = strtolower(trim((string) $name));

		if (!isset(self::$dialects[$name])) {
			switch ($name) {
				case 'mysql':
					self::$dialects[$name] = new OrmMysqlDialect();
					break;
				case 'db2i':
					self::$dialects[$name] = new OrmDb2iDialect();
					break;
				default:
					return null;
			}
		}

		return self::$dialects[$name];
	}

	// the names get() knows
	public static function names() {
		return array('mysql', 'db2i');
	}

	abstract public function getName();

	// a table, column or alias name, quoted
	abstract public function quote($name);

	/**
	 * A function of OrmQuery (see OrmQuery::$functions) in this database's
	 * SQL. $args: the arguments, each array('sql' => ..., 'type' => KPDO
	 * type or null); $distinct: COUNT(DISTINCT ...); $star: COUNT(*).
	 */
	public function call($name, array $args, $distinct = false, $star = false) {
		if ($star) {
			return "$name(*)";
		}

		if ($name === 'IFNULL') {
			$name = 'COALESCE';
		}

		return $name . '(' . ($distinct ? 'DISTINCT ' : '') . implode(', ', self::sqls($args)) . ')';
	}

	/**
	 * CAST($sql AS $type): INTEGER, BIGINT, DECIMAL ($length = precision,
	 * $scale), VARCHAR and CHAR ($length), DATE, TIME, TIMESTAMP.
	 */
	public function cast($sql, $type, $length, $scale) {
		switch ($type) {
			case 'DECIMAL':
				return "CAST($sql AS DECIMAL(" . (int) $length . ', ' . (int) $scale . '))';
			case 'VARCHAR':
			case 'CHAR':
				return "CAST($sql AS $type(" . (int) $length . '))';
		}

		return "CAST($sql AS $type)";
	}

	// a + b, a / b...: $left and $right as for call()
	public function arithmetic($operator, array $left, array $right) {
		return '(' . $left['sql'] . ' ' . $operator . ' ' . $right['sql'] . ')';
	}

	// what follows the pattern of a LIKE: the backslash escapes % and _
	abstract public function likeEscape();

	/**
	 * The SELECT of $parts, at most $limit rows (null: all) from the
	 * $offset-th (0 = the first). $parts:
	 *
	 *   distinct  bool
	 *   columns   array(array('sql' => ..., 'name' => output name), ...)
	 *   from      "FROM ..." with the joins
	 *   where, group, having   " WHERE ...", " GROUP BY ...", " HAVING ..." or ''
	 *   order     array(array('sql' => ..., 'name' => output name or null, 'dir' => 'ASC'|'DESC'), ...)
	 *
	 * Returns array('sql' => ..., 'hidden' => output names to take out of
	 * the rows).
	 */
	abstract public function select(array $parts, $limit, $offset);

	// the value the identity (auto-increment) column of the last insert got
	abstract public function lastInsertId(KPDO $connection);

	// what follows a SELECT to lock the rows it reads until the end of the
	// transaction (OrmQuery::lockForUpdate())
	abstract public function lockClause();

	/**
	 * The statement that adds $row to $table, or, when a row with the same
	 * primary key is there, changes its columns $update (OrmTable::upsert()).
	 * $row: column name => value, the key included; values bound on $compiler.
	 */
	abstract public function upsert(OrmCompiler $compiler, TableSchema $table, array $row, array $update);

	// array(quoted columns, placeholders or NULL) of a row to write
	protected function rowValues(OrmCompiler $compiler, TableSchema $table, array $row) {
		$columns = $values = array();

		foreach ($row as $name => $value) {
			$field = $table->getField($name);

			$columns[] = $this->quote($field->getName());
			$values[] = $value === null ? 'NULL' : $compiler->bind($value, $field->getType());
		}

		return array($columns, $values);
	}

	// a value as read from a column of KPDO type $type
	public function fetched($value, $type) {
		return $value;
	}

	protected function columnList(array $parts) {
		$columns = array();

		foreach ($parts['columns'] as $column) {
			$columns[] = $column['sql'] . ' AS ' . $this->quote($column['name']);
		}

		return implode(', ', $columns);
	}

	// ORDER BY of a query that isn't wrapped: a selected column by its name
	protected function orderBy(array $order) {
		if (!$order) {
			return '';
		}

		$items = array();

		foreach ($order as $item) {
			$items[] = ($item['name'] !== null ? $this->quote($item['name']) : $item['sql']) . ' ' . $item['dir'];
		}

		return ' ORDER BY ' . implode(', ', $items);
	}

	// the SELECT without order and pagination; with union(), the queries
	// after it ($parts['union']: ' UNION ALL SELECT ...')
	protected function body(array $parts) {
		return 'SELECT ' . ($parts['distinct'] ? 'DISTINCT ' : '') . $this->columnList($parts) . ' ' . $parts['from'] . $parts['where'] . $parts['group'] . $parts['having']
			. (isset($parts['union']) ? $parts['union'] : '');
	}

	protected static function sqls(array $args) {
		return array_map(function ($arg) {
			return $arg['sql'];
		}, $args);
	}
}

/**
 * MySQL and MariaDB.
 */
final class OrmMysqlDialect extends OrmDialect {
	public function getName() {
		return 'mysql';
	}

	public function quote($name) {
		return '`' . str_replace('`', '``', (string) $name) . '`';
	}

	public function call($name, array $args, $distinct = false, $star = false) {
		switch ($name) {
			case 'LENGTH':
				// LENGTH() counts bytes
				return 'CHAR_LENGTH(' . $args[0]['sql'] . ')';
			case 'TODAY':
				return 'CURRENT_DATE';
			case 'NOW':
				return 'CURRENT_TIMESTAMP';
			case 'ADD_DAYS':
			case 'ADD_MONTHS':
			case 'ADD_SECONDS':
				$units = array('ADD_DAYS' => 'DAY', 'ADD_MONTHS' => 'MONTH', 'ADD_SECONDS' => 'SECOND');

				return 'DATE_ADD(' . $args[0]['sql'] . ', INTERVAL ' . $args[1]['sql'] . ' ' . $units[$name] . ')';
			case 'DAYS_BETWEEN':
				return 'DATEDIFF(' . $args[1]['sql'] . ', ' . $args[0]['sql'] . ')';
			case 'SECONDS_BETWEEN':
				return 'TIMESTAMPDIFF(SECOND, ' . $args[0]['sql'] . ', ' . $args[1]['sql'] . ')';
		}

		return parent::call($name, $args, $distinct, $star);
	}

	// MySQL casts to SIGNED, CHAR and DATETIME
	public function cast($sql, $type, $length, $scale) {
		switch ($type) {
			case 'INTEGER':
			case 'BIGINT':
				return "CAST($sql AS SIGNED)";
			case 'VARCHAR':
			case 'CHAR':
				return "CAST($sql AS CHAR(" . (int) $length . '))';
			case 'TIMESTAMP':
				return "CAST($sql AS DATETIME)";
		}

		return parent::cast($sql, $type, $length, $scale);
	}

	// a single backslash, written as MySQL reads a string
	public function likeEscape() {
		return " ESCAPE '\\\\'";
	}

	public function select(array $parts, $limit, $offset) {
		$sql = $this->body($parts) . $this->orderBy($parts['order']);

		if ($limit !== null || $offset > 0) {
			$sql .= ' LIMIT ' . (int) $offset . ', ' . ($limit === null ? '18446744073709551615' : (int) $limit);
		}

		return array('sql' => $sql, 'hidden' => array());
	}

	public function lastInsertId(KPDO $connection) {
		return $connection->lastInsertId();
	}

	public function lockClause() {
		return ' FOR UPDATE';
	}

	/**
	 * INSERT ... ON DUPLICATE KEY UPDATE, each value bound again (VALUES()
	 * is deprecated on MySQL 8, the alias of a row unknown to MariaDB).
	 * MySQL updates on a clash with any unique key, not only the primary one.
	 */
	public function upsert(OrmCompiler $compiler, TableSchema $table, array $row, array $update) {
		list($columns, $values) = $this->rowValues($compiler, $table, $row);

		$set = array();

		foreach ($update as $name) {
			$field = $table->getField($name);
			$set[] = $this->quote($field->getName()) . ' = ' . ($row[$name] === null ? 'NULL' : $compiler->bind($row[$name], $field->getType()));
		}

		if (!$set) {
			// nothing to change: the key set to itself
			$key = $this->quote($table->getPrimaryKey()[0]->getName());
			$set[] = "$key = $key";
		}

		return 'INSERT INTO ' . $this->quote($table->getName()) . ' (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $values) . ') ON DUPLICATE KEY UPDATE ' . implode(', ', $set);
	}
}

/**
 * DB2 for IBM i (through ODBC, the IBM i Access driver). Written for 7.1
 * and later, without what came with the later Technology Refreshes:
 * pagination with ROW_NUMBER() (OFFSET ... FETCH needs 7.1 TR11).
 */
final class OrmDb2iDialect extends OrmDialect {
	public function getName() {
		return 'db2i';
	}

	public function quote($name) {
		return '"' . str_replace('"', '""', (string) $name) . '"';
	}

	public function call($name, array $args, $distinct = false, $star = false) {
		switch ($name) {
			case 'CONCAT':
				// CONCAT() takes two arguments only
				return '(' . implode(' || ', self::sqls($args)) . ')';
			case 'TODAY':
				return 'CURRENT DATE';
			case 'NOW':
				return 'CURRENT TIMESTAMP';
			case 'LENGTH':
				// characters, not bytes (LENGTH() of UTF-8 data); a CHAR
				// without its padding, as MySQL gives it back
				return 'CHARACTER_LENGTH(' . ($args[0]['type'] === KPDO::TYPE_CHAR ? 'RTRIM(' . $args[0]['sql'] . ')' : $args[0]['sql']) . ')';
			case 'ROUND':
				// the number of decimals isn't optional
				return 'ROUND(' . $args[0]['sql'] . ', ' . (isset($args[1]) ? $args[1]['sql'] : '0') . ')';
			case 'GREATEST':
			case 'LEAST':
				// the scalar MAX and MIN, which take two or more arguments
				return ($name === 'GREATEST' ? 'MAX' : 'MIN') . '(' . implode(', ', self::sqls($args)) . ')';
			case 'CEIL':
				return 'CEILING(' . $args[0]['sql'] . ')';
			case 'ADD_DAYS':
			case 'ADD_MONTHS':
			case 'ADD_SECONDS':
				// a labelled duration: (expression) DAYS
				$units = array('ADD_DAYS' => 'DAYS', 'ADD_MONTHS' => 'MONTHS', 'ADD_SECONDS' => 'SECONDS');

				return '(' . $args[0]['sql'] . ' + (' . $args[1]['sql'] . ') ' . $units[$name] . ')';
			case 'DAYS_BETWEEN':
				return '(DAYS(' . $args[1]['sql'] . ') - DAYS(' . $args[0]['sql'] . '))';
			case 'SECONDS_BETWEEN':
				// exact (TIMESTAMPDIFF() of DB2 estimates)
				return '((DAYS(' . $args[1]['sql'] . ') - DAYS(' . $args[0]['sql'] . ')) * 86400 + MIDNIGHT_SECONDS(' . $args[1]['sql'] . ') - MIDNIGHT_SECONDS(' . $args[0]['sql'] . '))';
			case 'AVG':
				// the average of whole numbers is a whole number here, a
				// decimal one on MySQL
				if (!$distinct && self::isInteger($args[0])) {
					return 'AVG(CAST(' . $args[0]['sql'] . ' AS DECIMAL(31, 4)))';
				}
				break;
		}

		return parent::call($name, $args, $distinct, $star);
	}

	// same as for AVG: 7 / 2 is 3.5, not 3
	public function arithmetic($operator, array $left, array $right) {
		if ($operator === '/' && self::isInteger($left) && self::isInteger($right)) {
			return '(CAST(' . $left['sql'] . ' AS DECIMAL(31, 4)) / ' . $right['sql'] . ')';
		}

		return parent::arithmetic($operator, $left, $right);
	}

	public function likeEscape() {
		return " ESCAPE '\\'";
	}

	/**
	 * Without an offset: ORDER BY and FETCH FIRST n ROWS ONLY. With one,
	 * the rows are numbered with ROW_NUMBER() in the order asked, on the
	 * query as a whole (DISTINCT and GROUP BY included), and only the ones
	 * wanted are kept:
	 *
	 *   SELECT * FROM (SELECT K.*, ROW_NUMBER() OVER (ORDER BY K."DATE" DESC) AS "KIWI_RN"
	 *                  FROM (SELECT ... ) AS K) AS P
	 *   WHERE P."KIWI_RN" > 40 AND P."KIWI_RN" <= 60 ORDER BY P."KIWI_RN"
	 *
	 * An order on something that isn't selected goes in the inner query as
	 * a hidden column (KIWI_O1...): see 'hidden'.
	 */
	public function select(array $parts, $limit, $offset) {
		if ($offset <= 0) {
			$sql = $this->body($parts) . $this->orderBy($parts['order']);

			if ($limit !== null) {
				$sql .= ' FETCH FIRST ' . (int) $limit . ' ROWS ONLY';
			}

			return array('sql' => $sql, 'hidden' => array());
		}

		$hidden = array();
		$over = array();

		foreach ($parts['order'] as $i => $item) {
			$name = $item['name'];

			if ($name === null) {
				if ($parts['distinct']) {
					throw new OrmException("With distinct(), order by columns that are selected");
				}

				$name = 'KIWI_O' . ($i + 1);
				$parts['columns'][] = array('sql' => $item['sql'], 'name' => $name);
				$hidden[] = $name;
			}

			$over[] = 'K.' . $this->quote($name) . ' ' . $item['dir'];
		}

		$rowNumber = $this->quote('KIWI_RN');
		$hidden[] = 'KIWI_RN';

		$sql = 'SELECT * FROM (SELECT K.*, ROW_NUMBER() OVER (' . ($over ? 'ORDER BY ' . implode(', ', $over) : '') . ") AS $rowNumber"
			. ' FROM (' . $this->body($parts) . ') AS K) AS P'
			. " WHERE P.$rowNumber > " . (int) $offset
			. ($limit !== null ? " AND P.$rowNumber <= " . ((int) $offset + (int) $limit) : '')
			. " ORDER BY P.$rowNumber";

		return array('sql' => $sql, 'hidden' => $hidden);
	}

	public function lastInsertId(KPDO $connection) {
		$stmt = $connection->prepare('SELECT IDENTITY_VAL_LOCAL() AS "ID" FROM SYSIBM.SYSDUMMY1');
		$stmt->execute();
		$row = $stmt->fetch(KPDO::FETCH_ASSOC);

		return $row ? $row['ID'] : null;
	}

	/**
	 * The rows read are locked until the end of the transaction (isolation
	 * read stability, exclusive locks). It needs commitment control: the
	 * files journaled.
	 */
	public function lockClause() {
		return ' WITH RS USE AND KEEP EXCLUSIVE LOCKS';
	}

	/**
	 * MERGE (IBM i 7.1 and later), the values typed with CAST (a parameter
	 * marker in VALUES has no type of its own):
	 *
	 *   MERGE INTO "T" AS T USING (VALUES (CAST(:p0 AS INTEGER), CAST(:p1 AS VARCHAR(50))))
	 *   AS S ("ID", "NAME") ON T."ID" = S."ID"
	 *   WHEN MATCHED THEN UPDATE SET "NAME" = S."NAME"
	 *   WHEN NOT MATCHED THEN INSERT ("ID", "NAME") VALUES (S."ID", S."NAME")
	 */
	public function upsert(OrmCompiler $compiler, TableSchema $table, array $row, array $update) {
		$columns = $values = $source = array();

		foreach ($row as $name => $value) {
			$field = $table->getField($name);
			$type = $this->columnType($field);

			$columns[] = $column = $this->quote($field->getName());
			$values[] = 'CAST(' . ($value === null ? 'NULL' : $compiler->bind($value, $field->getType())) . " AS $type)";
			$source[] = "S.$column";
		}

		$on = array();

		foreach ($table->getPrimaryKey() as $field) {
			$column = $this->quote($field->getName());
			$on[] = "T.$column = S.$column";
		}

		$set = array();

		foreach ($update as $name) {
			$column = $this->quote($table->getField($name)->getName());
			$set[] = "$column = S.$column";
		}

		return 'MERGE INTO ' . $this->quote($table->getName()) . ' AS T USING (VALUES (' . implode(', ', $values) . ')) AS S (' . implode(', ', $columns) . ')'
			. ' ON ' . implode(' AND ', $on)
			. ($set ? ' WHEN MATCHED THEN UPDATE SET ' . implode(', ', $set) : '')
			. ' WHEN NOT MATCHED THEN INSERT (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $source) . ')';
	}

	// the SQL type of a column, for CAST
	private function columnType(FieldSchema $field) {
		$length = (int) $field->getLength();

		switch ($field->getType()) {
			case KPDO::TYPE_SMALLINT:
			case KPDO::TYPE_INTEGER:
			case KPDO::TYPE_BIGINT:
			case KPDO::TYPE_DATE:
			case KPDO::TYPE_TIME:
			case KPDO::TYPE_TIMESTAMP:
				return $field->getType();
			case KPDO::TYPE_DATETIME:
				return 'TIMESTAMP';
			case KPDO::TYPE_DECIMAL:
				return 'DECIMAL(' . ($length > 0 ? $length : 31) . ', ' . (int) $field->getScale() . ')';
			case KPDO::TYPE_REAL:
			case KPDO::TYPE_FLOAT:
			case KPDO::TYPE_DOUBLE:
				return 'DOUBLE';
			case KPDO::TYPE_CHAR:
				return 'CHAR(' . max(1, $length) . ')';
			case KPDO::TYPE_VARCHAR:
				return 'VARCHAR(' . ($length > 0 ? $length : 32000) . ')';
		}

		throw new OrmException("upsert(): column {$field->getName()} of type {$field->getType()} isn't supported on DB2 for i");
	}

	// CHAR columns come back padded with blanks: as on MySQL, without them
	public function fetched($value, $type) {
		return $type === KPDO::TYPE_CHAR && is_string($value) ? rtrim($value, ' ') : $value;
	}

	private static function isInteger(array $arg) {
		return in_array($arg['type'], array(KPDO::TYPE_SMALLINT, KPDO::TYPE_INTEGER, KPDO::TYPE_BIGINT), true);
	}
}
?>
