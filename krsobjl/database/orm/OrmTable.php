<?php
/**
 * The rows of one registered table (see Orm). Rows are arrays, column name
 * => value, with the names as the table has them.
 *
 * Conditions ($where) are column => value, all of them must hold (AND):
 *
 *   array('STATUS' => 'open')            STATUS = 'open'
 *   array('NOTE' => null)                NOTE IS NULL
 *   array('ID' => array(1, 2, 3))        ID IN (1, 2, 3)  (an empty list matches nothing)
 *   array('TOTAL >=' => 100)             with an operator after the name:
 *                                        = <> != < <= > >= LIKE, NOT LIKE, IN, NOT IN
 *   array('NOTE <>' => null)             NOTE IS NOT NULL
 *
 * Order: 'NAME', 'DATE DESC, ID', or array('DATE' => 'DESC', 'ID' => 'ASC').
 *
 * A key ($key) is the value of the primary key, or column => value when the
 * primary key has more than one column.
 *
 * Names that aren't columns of the table, operators not listed and values
 * that aren't scalars throw OrmException: none of them reaches the SQL. A
 * value that isn't a number, compared with = or IN to a numeric column (an
 * ID from the URL), just matches nothing.
 */
final class OrmTable {
	private static $operators = array('=', '<>', '!=', '<', '<=', '>', '>=', 'LIKE', 'NOT LIKE', 'IN', 'NOT IN');

	private $orm;
	private $schema;
	private $bindings = array();

	public function __construct(Orm $orm, TableSchema $schema) {
		$this->orm = $orm;
		$this->schema = $schema;
	}

	// @return TableSchema
	public function getSchema() {
		return $this->schema;
	}

	public function getName() {
		return $this->schema->getName();
	}

	// ------------------------------------------------------------------ reading

	// the row with this key, null if there's none
	public function find($key) {
		return $this->findOne($this->keyConditions($key));
	}

	public function exists($key) {
		return $this->count($this->keyConditions($key)) > 0;
	}

	// the first row matching $where (in $order), null if there's none
	public function findOne(array $where = array(), $order = null) {
		$rows = $this->findBy($where, $order, 1);

		return $rows ? $rows[0] : null;
	}

	/**
	 * The rows matching $where, in $order, at most $limit (null: all)
	 * starting from the $offset-th (0 = the first).
	 *
	 * @return array[]
	 */
	public function findBy(array $where = array(), $order = null, $limit = null, $offset = 0) {
		$this->bindings = array();

		$sql = "SELECT * FROM " . $this->tableToken() . $this->where($where) . $this->order($order);

		$stmt = $this->run($sql, $limit, $offset);

		$rows = $stmt->fetchAll(KPDO::FETCH_ASSOC);

		return is_array($rows) ? $rows : array();
	}

	public function findAll($order = null, $limit = null, $offset = 0) {
		return $this->findBy(array(), $order, $limit, $offset);
	}

	public function count(array $where = array()) {
		$this->bindings = array();

		$stmt = $this->run("SELECT COUNT(*) AS N FROM " . $this->tableToken() . $this->where($where));
		$row = $stmt->fetch(KPDO::FETCH_ASSOC);

		return $row ? (int) $row['N'] : 0;
	}

	/**
	 * The row the column $column of $row refers to (metadata REF_TABLE,
	 * REF_FIELD), null if the column is empty or the row isn't there.
	 */
	public function parent(array $row, $column) {
		$field = $this->field($column);
		$reference = $field->getReference();

		if (!$reference) {
			throw new OrmException("{$this->getName()}.{$field->getName()} refers to no table");
		}

		$value = $this->rowValue($row, $field->getName());

		if ($value === null || $value === '') {
			return null;
		}

		$target = $this->orm->table($reference['table']);
		$targetField = $reference['field'];

		if ($targetField === '') {
			$key = $target->getSchema()->getSinglePrimaryKey();

			if (!$key) {
				throw new OrmException("{$reference['table']} has no single-column primary key");
			}

			$targetField = $key->getName();
		}

		return $target->findOne(array($targetField => $value));
	}

	// ------------------------------------------------------------------ writing

	/**
	 * Adds a row, after validating it (OrmValidationException if it isn't
	 * valid). Returns its key: the value the database gave to the
	 * auto-increment column, the value of the primary key given, column =>
	 * value for a primary key of more columns, null if the table has none.
	 */
	public function insert(array $row) {
		$this->writable();

		$row = $this->canonical($row);
		$errors = $this->schema->validate($row, true);

		if ($errors) {
			throw new OrmValidationException($this->getName(), $errors);
		}

		$this->bindings = array();

		$columns = $values = array();

		foreach ($row as $name => $value) {
			$columns[] = $this->column($name);
			$values[] = $this->value($this->schema->getField($name), $value);
		}

		$this->run("INSERT INTO " . $this->tableToken() . " (" . implode(', ', $columns) . ") VALUES (" . implode(', ', $values) . ")");

		$auto = $this->schema->getAutoIncrementField();

		if ($auto && !isset($row[$auto->getName()])) {
			$id = $this->connection()->lastInsertId();

			return is_numeric($id) && $id <= PHP_INT_MAX ? (int) $id : $id;
		}

		$key = $this->schema->getPrimaryKey();

		if (!$key) {
			return null;
		}

		if (count($key) === 1) {
			return isset($row[$key[0]->getName()]) ? $row[$key[0]->getName()] : null;
		}

		$values = array();

		foreach ($key as $field) {
			$values[$field->getName()] = isset($row[$field->getName()]) ? $row[$field->getName()] : null;
		}

		return $values;
	}

	/**
	 * Changes the columns given of the row with this key, after validating
	 * them (OrmValidationException). Returns the number of rows changed (0
	 * also when the values were the same already).
	 */
	public function update($key, array $row) {
		$this->writable();

		$conditions = $this->keyConditions($key);
		$row = $this->canonical($row);

		if (!$row) {
			return 0;
		}

		$errors = $this->schema->validate($row, false);

		if ($errors) {
			throw new OrmValidationException($this->getName(), $errors);
		}

		$this->bindings = array();

		$set = array();

		foreach ($row as $name => $value) {
			$set[] = $this->column($name) . ' = ' . $this->value($this->schema->getField($name), $value);
		}

		return $this->run("UPDATE " . $this->tableToken() . " SET " . implode(', ', $set) . $this->where($conditions))->rowCount();
	}

	// deletes the row with this key; returns the number of rows deleted (0 or 1)
	public function delete($key) {
		$this->writable();

		$conditions = $this->keyConditions($key);

		$this->bindings = array();

		return $this->run("DELETE FROM " . $this->tableToken() . $this->where($conditions))->rowCount();
	}

	// ------------------------------------------------------------------ internals

	private function connection() {
		$connection = $this->schema->getConnection();

		if (!$connection) {
			throw new OrmException("No connection for {$this->getName()}");
		}

		return $connection;
	}

	private function writable() {
		if ($this->schema->isReadOnly()) {
			throw new OrmException("{$this->getName()} is read-only");
		}
	}

	// "t:<table>", bound to the table in run(): only plain names, which
	// KPDO puts into a regular expression and into the SQL as they are
	private function tableToken() {
		if (!preg_match('/^[A-Za-z0-9_]+$/', $this->getName())) {
			throw new OrmException("Table name not supported: {$this->getName()}");
		}

		return 't:' . $this->getName();
	}

	private function field($name) {
		$field = is_string($name) ? $this->schema->getField($name) : null;

		if (!$field) {
			throw new OrmException("No column " . (is_string($name) ? $name : gettype($name)) . " in {$this->getName()}");
		}

		return $field;
	}

	// the name of a column of the table, quoted for its database
	private function column($name) {
		return $this->connection()->quoteIdentifier($this->field($name)->getName());
	}

	// the row with the names of the table's columns; the names it doesn't
	// have are kept as they are, for validate() to report them
	private function canonical(array $row) {
		$result = array();

		foreach ($row as $name => $value) {
			$field = $this->schema->getField($name);

			$result[$field ? $field->getName() : $name] = $value;
		}

		return $result;
	}

	private function rowValue(array $row, $name) {
		foreach ($row as $key => $value) {
			if (strcasecmp((string) $key, $name) === 0) {
				return $value;
			}
		}

		return null;
	}

	// the primary key as conditions
	private function keyConditions($key) {
		$fields = $this->schema->getPrimaryKey();

		if (!$fields) {
			throw new OrmException("{$this->getName()} has no primary key");
		}

		if (!is_array($key)) {
			if (count($fields) !== 1) {
				throw new OrmException("The primary key of {$this->getName()} has " . count($fields) . " columns: give column => value");
			}

			$key = array($fields[0]->getName() => $key);
		}

		$key = $this->canonical($key);
		$conditions = array();

		foreach ($fields as $field) {
			if (!array_key_exists($field->getName(), $key) || !is_scalar($key[$field->getName()])) {
				throw new OrmException("Key of {$this->getName()}: a value for {$field->getName()} is needed");
			}

			$conditions[$field->getName()] = $key[$field->getName()];
		}

		if (count($key) !== count($fields)) {
			throw new OrmException("Key of {$this->getName()}: only the columns of the primary key");
		}

		return $conditions;
	}

	private function where(array $where) {
		$parts = array();

		foreach ($where as $condition => $value) {
			if (!is_string($condition) || !preg_match('/^\s*([A-Za-z0-9_$]+)\s*(=|<>|!=|<=|>=|<|>|NOT\s+LIKE|LIKE|NOT\s+IN|IN)?\s*$/i', $condition, $match)) {
				throw new OrmException("Condition not understood: " . (is_string($condition) ? $condition : gettype($condition)));
			}

			$field = $this->field($match[1]);
			$operator = isset($match[2]) && $match[2] !== '' ? strtoupper(preg_replace('/\s+/', ' ', $match[2])) : '=';

			if (!in_array($operator, self::$operators, true)) {
				throw new OrmException("Operator not allowed: $operator");
			}

			$parts[] = $this->condition($field, $operator, $value);
		}

		return $parts ? ' WHERE ' . implode(' AND ', $parts) : '';
	}

	private function condition(FieldSchema $field, $operator, $value) {
		$column = $this->column($field->getName());

		if ($value === null) {
			if ($operator === '=') {
				return "$column IS NULL";
			}

			if ($operator === '<>' || $operator === '!=') {
				return "$column IS NOT NULL";
			}

			throw new OrmException("null can only be compared with = or <>");
		}

		if (is_array($value) || $operator === 'IN' || $operator === 'NOT IN') {
			$negate = $operator === 'NOT IN' || $operator === '<>' || $operator === '!=';

			if (!in_array($operator, array('=', '<>', '!=', 'IN', 'NOT IN'), true)) {
				throw new OrmException("A list can only be compared with =, <>, IN or NOT IN");
			}

			$items = array();

			foreach ((array) $value as $item) {
				if (!is_scalar($item)) {
					throw new OrmException("Only scalar values in a list");
				}

				if ($field->isNumeric() && !self::isNumber($item)) {
					continue;     // matches nothing
				}

				$items[] = $this->bind($field, $item);
			}

			if (!$items) {
				return $negate ? '1 = 1' : '1 = 0';
			}

			return "$column " . ($negate ? 'NOT IN' : 'IN') . " (" . implode(', ', $items) . ")";
		}

		if (!is_scalar($value)) {
			throw new OrmException("Only scalar values in conditions");
		}

		if ($operator === 'LIKE' || $operator === 'NOT LIKE') {
			return "$column $operator " . $this->bindAs((string) $value, KPDO::TYPE_VARCHAR);
		}

		if ($field->isNumeric() && !self::isNumber($value)) {
			if ($operator === '=') {
				return '1 = 0';
			}

			throw new OrmException("{$field->getName()} is numeric: the value compared with $operator must be a number");
		}

		return "$column $operator " . $this->bind($field, $value);
	}

	private function order($order) {
		if ($order === null || $order === '' || $order === array()) {
			return '';
		}

		$items = array();

		if (is_string($order)) {
			foreach (explode(',', $order) as $part) {
				if (!preg_match('/^\s*([A-Za-z0-9_$]+)(?:\s+(ASC|DESC))?\s*$/i', $part, $match)) {
					throw new OrmException("Order not understood: $part");
				}

				$items[$match[1]] = isset($match[2]) ? $match[2] : 'ASC';
			}
		} elseif (is_array($order)) {
			foreach ($order as $name => $direction) {
				if (is_int($name)) {
					$name = $direction;
					$direction = 'ASC';
				}

				$items[$name] = $direction;
			}
		} else {
			throw new OrmException("Order not understood");
		}

		$parts = array();

		foreach ($items as $name => $direction) {
			$direction = strtoupper((string) $direction);

			if ($direction !== 'ASC' && $direction !== 'DESC') {
				throw new OrmException("Order direction not allowed: $direction");
			}

			$parts[] = $this->column($name) . ' ' . $direction;
		}

		return ' ORDER BY ' . implode(', ', $parts);
	}

	// the SQL for a value to write: NULL, or a bound parameter
	private function value(FieldSchema $field, $value) {
		return $value === null ? 'NULL' : $this->bind($field, $value);
	}

	// a parameter bound with the type that suits the column: numbers as
	// numbers, anything else (text, dates, binary) as an escaped string
	private function bind(FieldSchema $field, $value) {
		if (is_bool($value)) {
			$value = $value ? 1 : 0;
		}

		return $this->bindAs($value, $field->isNumeric() ? $field->getType() : KPDO::TYPE_VARCHAR);
	}

	private function bindAs($value, $type) {
		$name = ':p' . count($this->bindings);

		$this->bindings[] = array('name' => $name, 'value' => $value, 'type' => $type);

		return $name;
	}

	private function run($sql, $limit = null, $offset = 0) {
		$stmt = $this->connection()->prepare($sql);
		$stmt->bindTable($this->getName(), $this->getName());

		// bindParam() keeps a reference: each value has its own slot
		foreach ($this->bindings as $i => $binding) {
			$stmt->bindParam($binding['name'], $this->bindings[$i]['value'], $binding['type']);
		}

		if ($limit !== null || $offset > 0) {
			$stmt->limit(max(0, (int) $offset), $limit === null ? PHP_INT_MAX : max(0, (int) $limit));
		}

		$stmt->execute();

		$this->bindings = array();

		return $stmt;
	}

	private static function isNumber($value) {
		return is_int($value) || is_float($value) || is_bool($value) || (is_string($value) && is_numeric(trim($value)));
	}
}
?>
