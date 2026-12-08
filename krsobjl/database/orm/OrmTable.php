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
 * ID from the URL), just matches nothing. The conditions are those of
 * OrmQuery (see OrmConditions): BETWEEN, CONTAINS, STARTS WITH... too.
 *
 * For anything more (joins, OR, groups, aggregates, changes by condition):
 * query(), or Orm::query().
 */
final class OrmTable {
	private $orm;
	private $schema;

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

	/**
	 * A query on this table (see OrmQuery), called $alias in it (by
	 * default its name).
	 *
	 * @return OrmQuery
	 */
	public function query($alias = null) {
		if ($alias !== null && !preg_match('/^[A-Za-z_$#@][A-Za-z0-9_$#@]*$/', (string) $alias)) {
			throw new OrmException("Alias not allowed: $alias");
		}

		// by its registered name: the name could be another table's alias; a
		// table per tenant ({tenant} in the name) by its alias, or "t"
		if ($alias === null && $this->schema->isPerTenant()) {
			$alias = $this->schema->getAlias() !== '' ? $this->schema->getAlias() : 't';
		}

		return $this->orm->query($this->schema->getRegisteredName() . ($alias !== null ? ' ' . $alias : ''), $this->schema->getModule() !== '' ? $this->schema->getModule() : null);
	}

	// ------------------------------------------------------------------ reading

	// the row with this key, null if there's none
	public function find($key) {
		return $this->findOne($this->keyConditions($key));
	}

	public function exists($key) {
		return $this->query()->where($this->keyConditions($key))->exists();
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
		return $this->query()->where($where)->orderBy($order)->limit($limit)->offset($offset)->get();
	}

	public function findAll($order = null, $limit = null, $offset = 0) {
		return $this->findBy(array(), $order, $limit, $offset);
	}

	public function count(array $where = array()) {
		return $this->query()->where($where)->count();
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

		return $this->write($row);
	}

	/**
	 * Adds the rows, all or none: they are all validated first
	 * (OrmValidationException for the first one that isn't valid, its
	 * position in getRow()), then written in a transaction (see
	 * Orm::transaction()). Returns their keys, as insert() does, in order.
	 */
	public function insertMany(array $rows) {
		$this->writable();

		$canonical = array();

		foreach (array_values($rows) as $i => $row) {
			if (!is_array($row)) {
				throw new OrmException("insertMany(): row $i isn't an array");
			}

			$row = $this->canonical($row);
			$errors = $this->schema->validate($row, true);

			if ($errors) {
				throw new OrmValidationException($this->getName(), $errors, $i);
			}

			$canonical[] = $row;
		}

		if (!$canonical) {
			return array();
		}

		$table = $this;

		return $this->orm->transaction($this->schema->getRegisteredName(), function () use ($table, $canonical) {
			$keys = array();

			foreach ($canonical as $row) {
				$keys[] = $table->write($row);
			}

			return $keys;
		});
	}

	/**
	 * Adds the row or, when one with the same primary key is there, changes
	 * it: the columns $update of $row (by default all the ones given that
	 * aren't of the key; array(): none, the row stays as it is). One
	 * statement (MySQL: INSERT ... ON DUPLICATE KEY UPDATE, DB2 for i:
	 * MERGE). The row is validated as for insert(), and gives every column
	 * of the primary key. Returns its key, as insert() does.
	 *
	 * On MySQL a clash with another unique key of the table changes that
	 * row instead: upsert() is for tables whose only unique key is the
	 * primary one.
	 */
	public function upsert(array $row, ?array $update = null) {
		$this->writable();

		$row = $this->canonical($row);
		$errors = $this->schema->validate($row, true);

		if ($errors) {
			throw new OrmValidationException($this->getName(), $errors);
		}

		$key = $this->schema->getPrimaryKey();

		if (!$key) {
			throw new OrmException("upsert(): {$this->getName()} has no primary key");
		}

		$keyNames = array();

		foreach ($key as $field) {
			if (!isset($row[$field->getName()])) {
				throw new OrmException("upsert(): a value for {$field->getName()} (primary key of {$this->getName()}) is needed");
			}

			$keyNames[] = $field->getName();
		}

		if ($update === null) {
			$update = array_values(array_diff(array_keys($row), $keyNames));
		} else {
			foreach ($update as $i => $name) {
				$field = $this->field($name);

				if (!array_key_exists($field->getName(), $row) || in_array($field->getName(), $keyNames, true)) {
					throw new OrmException("upsert(): $name to update is a column of the row, not of the key");
				}

				$update[$i] = $field->getName();
			}

			$update = array_values(array_unique($update));
		}

		$dialect = $this->orm->dialect($this->schema);
		$compiler = new OrmCompiler($dialect, $this->schema);

		$this->execute($compiler, $dialect->upsert($compiler, $this->schema, $row, $update));

		if (count($key) === 1) {
			return $row[$keyNames[0]];
		}

		return array_intersect_key($row, array_flip($keyNames));
	}

	/**
	 * Changes the columns given of the row with this key, after validating
	 * them (OrmValidationException). Returns the number of rows changed (0
	 * also when the values were the same already).
	 */
	public function update($key, array $row) {
		$this->writable();

		$conditions = $this->keyConditions($key);

		return $this->query()->where($conditions)->update($row);
	}

	// deletes the row with this key; returns the number of rows deleted (0 or 1)
	public function delete($key) {
		$this->writable();

		return $this->query()->where($this->keyConditions($key))->delete();
	}

	/**
	 * Writes a row already validated (insert(), insertMany()) and returns
	 * its key. Not for use outside the ORM.
	 *
	 * @internal
	 */
	public function write(array $row) {
		$connection = $this->connection();
		$dialect = $this->orm->dialect($this->schema);
		$compiler = new OrmCompiler($dialect, $this->schema);

		$columns = $values = array();

		foreach ($row as $name => $value) {
			$field = $this->schema->getField($name);

			$columns[] = $dialect->quote($field->getName());
			$values[] = $value === null ? 'NULL' : $compiler->bind($value, $field->getType());
		}

		$this->execute($compiler, 'INSERT INTO ' . $dialect->quote($this->getName()) . ' (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $values) . ')');

		$auto = $this->schema->getAutoIncrementField();

		if ($auto && !isset($row[$auto->getName()])) {
			$id = $dialect->lastInsertId($connection);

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

	// ------------------------------------------------------------------ internals

	private function execute(OrmCompiler $compiler, $sql) {
		$stmt = $this->connection()->prepare($sql);
		$params = $compiler->getParams();

		// bindParam() keeps a reference: each value has its own slot
		foreach ($params as $i => $param) {
			$stmt->bindParam($param['name'], $params[$i]['value'], $param['type']);
		}

		$stmt->execute();

		return $stmt;
	}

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

	private function field($name) {
		$field = is_string($name) ? $this->schema->getField($name) : null;

		if (!$field) {
			throw new OrmException("No column " . (is_string($name) ? $name : gettype($name)) . " in {$this->getName()}");
		}

		return $field;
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
}
?>
