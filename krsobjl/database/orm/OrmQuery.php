<?php
/**
 * A query on the registered tables, written without SQL and turned into
 * the SQL of the database the tables are on (OrmDialect):
 *
 *   $rows = $this->orm->query('orders o')
 *       ->select('o.ID', 'o.DATE', 'c.NAME AS CUSTOMER')
 *       ->join('customers c', 'c.ID', 'o.CUSTOMER_ID')
 *       ->where('o.STATUS', 'open')
 *       ->whereAny(function ($q) {
 *           $q->where('c.COUNTRY', 'IT')->where('o.TOTAL >=', 1000);
 *       })
 *       ->orderBy('o.DATE DESC')
 *       ->limit(20)->offset(40)
 *       ->get();
 *
 *   $total = $this->orm->query('orders')->where('STATUS', 'paid')->sum('TOTAL');
 *   $this->orm->query('orders')->where('STATUS', 'draft')->where('DATE <', $limit)->delete();
 *
 * Tables: a name or alias of krs_tables, optionally followed by the name
 * the query calls it ('orders o', 'orders AS o'; without one, the name as
 * written). All the tables of a query, its subqueries included, must be on
 * the same server (see OrmCompiler::tableSql()): OrmException otherwise.
 *
 * Expressions (select, conditions, order, group): columns, numbers, texts,
 * NULL, + - * /, CASE, IF(), CAST(), and only the functions of
 * OrmCompiler::$functions, each written in the SQL of the database. See
 * OrmParser. Values from PHP inside an expression: Orm::expr() (OrmExpr).
 * Every name is checked against the tables of the query; a column in more
 * than one table needs its alias. Conditions: see OrmConditions.
 *
 * Rows come back as arrays, output name => value: the column's name, or
 * the name given with AS (needed for anything that isn't a column).
 * Without select(), all the columns of all the tables (a name repeated in a
 * joined table: the first table's). Two items with the same name throw
 * OrmException.
 *
 * Every method but the last ones (get(), first(), count()...) returns the
 * query itself; the query can be run more than once.
 */
final class OrmQuery extends OrmConditions {
	private $table;
	private $alias;
	private $module;
	private $joins = array();
	private $select = array();
	private $distinct = false;
	private $group = array();
	private $having;
	private $order = array();
	private $limit = null;
	private $offset = 0;
	private $allRows = false;
	private $unions = array();
	private $lock = false;

	/**
	 * $table: 'name', 'name alias' or 'name AS alias', or an OrmQuery read
	 * as a table, called $alias (see Orm::fromSub()); $module: look for the
	 * tables among the ones of this module first.
	 */
	public function __construct(Orm $orm, $table, $module = null, $alias = null) {
		parent::__construct($orm, 'AND');

		if ($table instanceof OrmQuery) {
			$this->table = clone $table;
			$this->alias = self::alias($alias, 'fromSub');
		} else {
			list($this->table, $this->alias) = self::tableSpec($table);
		}

		$this->module = $module;
		$this->having = new OrmConditions($orm, 'AND');
	}

	public function __clone() {
		$this->having = clone $this->having;
	}

	// ------------------------------------------------------------------ building

	/**
	 * What to read: 'o.ID', 'c.NAME AS CUSTOMER', 'COUNT(*) AS N', 'o.*'...
	 * One or more per argument, separated by commas. Adds to the ones given
	 * before.
	 */
	public function select(...$items) {
		foreach ($items as $item) {
			foreach (OrmParser::selectItems($item) as $parsed) {
				$this->select[] = $parsed;
			}
		}

		return $this;
	}

	public function distinct($distinct = true) {
		$this->distinct = (bool) $distinct;

		return $this;
	}

	/**
	 * INNER JOIN: the rows of $table matching, column = column, either
	 * join('customers c', 'c.ID', 'o.CUSTOMER_ID'),
	 * join('lines l', array('l.ORDER_ID' => 'o.ID', 'l.YEAR' => 'o.YEAR')), or,
	 * with no columns, the reference between the two tables (krs_fields
	 * REF_TABLE/REF_FIELD, see SchemaRepository::setFieldMetadata()), when
	 * there's exactly one between $table and the tables already in the query,
	 * or any conditions (those of where(), see OrmConditions):
	 *
	 *   join('types t', function ($on) {
	 *       $on->whereColumn('t.ID', 'p.TYPE_ID')->where('t.TABLE_NAME', 'MACHINES');
	 *   })
	 */
	public function join($table, $left = null, $right = null) {
		return $this->addJoin('INNER', $table, $left, $right, func_num_args());
	}

	// LEFT JOIN: as join(), keeping the rows without a match (their columns null)
	public function leftJoin($table, $left = null, $right = null) {
		return $this->addJoin('LEFT', $table, $left, $right, func_num_args());
	}

	/**
	 * join() of a query read as a table, called $alias: its columns are
	 * the ones it selects, by their names. The columns, or a function with
	 * the conditions, are needed (no reference to find). The query doesn't
	 * see the tables of this one; it's copied as it is now.
	 *
	 *   $totals = $this->orm->query('lines')->select('ORDER_ID', 'SUM(AMOUNT) AS TOTAL')->groupBy('ORDER_ID');
	 *   $this->orm->query('orders o')->joinSub($totals, 't', 't.ORDER_ID', 'o.ID')->select('o.ID', 't.TOTAL')->get();
	 */
	public function joinSub(OrmQuery $query, $alias, $left = null, $right = null) {
		return $this->addJoin('INNER', $query, $left, $right, func_num_args() - 1, $alias);
	}

	public function leftJoinSub(OrmQuery $query, $alias, $left = null, $right = null) {
		return $this->addJoin('LEFT', $query, $left, $right, func_num_args() - 1, $alias);
	}

	/**
	 * A column with the value of a query selecting one column (null when it
	 * finds no row; an error of the database when it finds more), which can
	 * use the tables of this one:
	 *
	 *   ->selectSub($this->orm->query('lines l')->select('COUNT(*) AS N')->whereColumn('l.ORDER_ID', 'o.ID'), 'LINES')
	 */
	public function selectSub(OrmQuery $query, $alias) {
		$this->select[] = array('expr' => array('k' => 'sub', 'q' => clone $query), 'alias' => self::alias($alias, 'selectSub'));

		return $this;
	}

	/**
	 * The rows of $query after the ones of this query (UNION ALL), or, with
	 * union(), the rows of both without the repeated ones (UNION). The
	 * queries select as many columns, in the same order; the names and
	 * types are this query's. orderBy(), limit(), offset() of this query
	 * act on the whole: order by the names of the select items. $query has
	 * no order, limit or lock; it's copied as it is now, and doesn't see
	 * the tables of this one.
	 */
	public function unionAll(OrmQuery $query) {
		$this->unions[] = array('query' => clone $query, 'all' => true);

		return $this;
	}

	public function union(OrmQuery $query) {
		$this->unions[] = array('query' => clone $query, 'all' => false);

		return $this;
	}

	/**
	 * The rows read by get() and first() are locked until the end of the
	 * transaction (see Orm::transaction()): nobody else changes or locks
	 * them meanwhile. MySQL: FOR UPDATE; DB2 for i: WITH RS USE AND KEEP
	 * EXCLUSIVE LOCKS (the files journaled). Only for the rows of tables:
	 * no distinct, groups, aggregates, union or query read as a table.
	 */
	public function lockForUpdate() {
		$this->lock = true;

		return $this;
	}

	// 'o.CUSTOMER_ID', 'YEAR(o.DATE)', or the name of a select item
	public function groupBy(...$items) {
		foreach ($items as $item) {
			foreach (OrmParser::expressions($item) as $node) {
				$this->group[] = $node;
			}
		}

		return $this;
	}

	// a condition on the groups (as where(), with aggregates and the names
	// of the select items): having('N >', 5), having('SUM(TOTAL) >=', 1000)
	public function having($condition, $value = null) {
		if (func_num_args() === 1) {
			$this->having->where($condition);
		} else {
			$this->having->where($condition, $value);
		}

		return $this;
	}

	/**
	 * 'NAME', 'o.DATE DESC, ID', 'N DESC' (a select item),
	 * array('DATE' => 'DESC', 'ID' => 'ASC'), array('DATE', 'ID'), an
	 * OrmExpr ($orm->expr('ABS(PRICE - ?)', $target)). Adds to the order
	 * given before; null or '' add nothing.
	 */
	public function orderBy(...$items) {
		foreach ($items as $item) {
			if ($item === null || $item === '' || $item === array()) {
				continue;
			}

			if (is_string($item) || $item instanceof OrmExpr) {
				foreach (OrmParser::orderItems($item) as $parsed) {
					$this->order[] = $parsed;
				}

				continue;
			}

			if (!is_array($item)) {
				throw new OrmException("Order not understood: " . gettype($item));
			}

			foreach ($item as $name => $dir) {
				if (is_int($name)) {
					$name = $dir;
					$dir = 'ASC';
				}

				$dir = strtoupper(trim((string) $dir));

				if ($dir !== 'ASC' && $dir !== 'DESC') {
					throw new OrmException("Order direction not allowed: $dir");
				}

				$this->order[] = array('expr' => OrmParser::expression((string) $name), 'dir' => $dir);
			}
		}

		return $this;
	}

	// at most $limit rows (null: all)
	public function limit($limit) {
		$this->limit = $limit === null ? null : max(0, (int) $limit);

		return $this;
	}

	// from the $offset-th row (0 = the first)
	public function offset($offset) {
		$this->offset = max(0, (int) $offset);

		return $this;
	}

	// page $page (1 = the first) of $perPage rows
	public function forPage($page, $perPage) {
		$perPage = max(1, (int) $perPage);

		return $this->limit($perPage)->offset((max(1, (int) $page) - 1) * $perPage);
	}

	// update() and delete() without conditions: on purpose, on every row
	public function allRows() {
		$this->allRows = true;

		return $this;
	}

	// ------------------------------------------------------------------ reading

	// the rows
	public function get() {
		if ($this->limit === 0) {
			return array();
		}

		$built = $this->build();
		$select = $built['compiler']->getDialect()->select($built['parts'], $this->limit, $this->offset);

		$rows = $this->run($built['compiler'], $select['sql'] . $this->lockClause($built))->fetchAll(KPDO::FETCH_ASSOC);

		return $this->rows(is_array($rows) ? $rows : array(), $built, $select['hidden']);
	}

	// the first row, null if there's none
	public function first() {
		$query = clone $this;
		$rows = $query->limit(1)->get();

		return $rows ? $rows[0] : null;
	}

	/**
	 * The value of $expression in the first row ('NAME', 'MAX(DATE)'...),
	 * or without one the first value of the first row; null if there's no
	 * row. With select(), $expression may be the name of one of its items.
	 */
	public function value($expression = null) {
		if ($expression === null) {
			$row = $this->first();

			return $row ? reset($row) : null;
		}

		if ($this->selects($expression)) {
			$row = $this->first();

			return $row ? self::column($row, $expression) : null;
		}

		$this->noUnion("value('$expression')", "the name of a select item");

		$query = clone $this;
		$query->select = array(array('expr' => OrmParser::expression($expression), 'alias' => 'KIWI_V'));

		$row = $query->first();

		return $row ? $row['KIWI_V'] : null;
	}

	/**
	 * The values of $expression, one per row; with $key, $key value =>
	 * value (the last row wins on the same key). With select(), both may
	 * be names of its items.
	 */
	public function pluck($expression, $key = null) {
		if ($this->selects($expression) && ($key === null || $this->selects($key))) {
			$values = array();

			foreach ($this->get() as $row) {
				if ($key === null) {
					$values[] = self::column($row, $expression);
				} else {
					$values[self::column($row, $key)] = self::column($row, $expression);
				}
			}

			return $values;
		}

		$this->noUnion('pluck()', "names of select items");

		$query = clone $this;
		$query->select = array(array('expr' => OrmParser::expression($expression), 'alias' => 'KIWI_V'));

		if ($key !== null) {
			$query->select[] = array('expr' => OrmParser::expression($key), 'alias' => 'KIWI_K');
		}

		$values = array();

		foreach ($query->get() as $row) {
			if ($key === null) {
				$values[] = $row['KIWI_V'];
			} else {
				$values[$row['KIWI_K']] = $row['KIWI_V'];
			}
		}

		return $values;
	}

	// how many rows (groups, with groupBy(); different rows, with distinct())
	public function count() {
		$query = clone $this;
		$query->order = array();
		$query->limit = null;
		$query->offset = 0;
		$query->lock = false;

		if (!$query->distinct && !$query->group && !$query->unions) {
			$query->select = array(array('expr' => array('k' => 'fn', 'n' => 'COUNT', 'a' => array(), 'd' => false, 's' => true), 'alias' => 'KIWI_N'));

			return (int) $query->value();
		}

		$built = $query->build();
		$dialect = $built['compiler']->getDialect();
		$inner = $dialect->select($built['parts'], null, 0);

		$row = $this->run($built['compiler'], 'SELECT COUNT(*) AS ' . $dialect->quote('KIWI_N') . ' FROM (' . $inner['sql'] . ') AS K')->fetch(KPDO::FETCH_ASSOC);

		return $row ? (int) $row['KIWI_N'] : 0;
	}

	public function exists() {
		$query = clone $this;
		$query->order = array();

		// with groups, having() may use the names of the select items
		if (!$query->group && !$query->having->hasConditions() && !$query->unions) {
			$query->select = array(array('expr' => array('k' => 'num', 'v' => '1'), 'alias' => 'KIWI_X'));
		}

		return $query->first() !== null;
	}

	// SUM, AVG, MIN, MAX of $expression over the rows: null if there are none
	public function sum($expression) {
		return $this->aggregate('SUM', $expression);
	}

	public function avg($expression) {
		return $this->aggregate('AVG', $expression);
	}

	public function min($expression) {
		return $this->aggregate('MIN', $expression);
	}

	public function max($expression) {
		return $this->aggregate('MAX', $expression);
	}

	/**
	 * array('sql' => ..., 'params' => placeholder => value): the SELECT as
	 * it would be sent to the database, to look at.
	 */
	public function toSql() {
		$built = $this->build();
		$select = $built['compiler']->getDialect()->select($built['parts'], $this->limit, $this->offset);

		$params = array();

		foreach ($built['compiler']->getParams() as $param) {
			$params[$param['name']] = $param['value'];
		}

		return array('sql' => $select['sql'] . $this->lockClause($built), 'params' => $params);
	}

	// ------------------------------------------------------------------ writing

	/**
	 * Changes the columns given (column => value) of the rows matching the
	 * conditions, after validating the values (OrmValidationException, see
	 * FieldSchema::validate()). One table only: no join, order, limit (a
	 * condition with a subquery instead). Returns the number of rows changed.
	 *
	 * A value can be an expression on the row's columns, which isn't
	 * validated: array('QTY' => $orm->expr('QTY + ?', $qty), 'CLOSED' => 1).
	 */
	public function update(array $values) {
		$schema = $this->writable('update');

		$row = array();
		$expressions = array();

		foreach ($values as $name => $value) {
			$field = $schema->getField($name);

			if ($value instanceof OrmExpr) {
				if (!$field) {
					throw new OrmException("No column $name in {$schema->getName()}");
				}

				$expressions[$field->getName()] = $value;
				continue;
			}

			$row[$field ? $field->getName() : $name] = $value;
		}

		if (!$row && !$expressions) {
			return 0;
		}

		$errors = $row ? $schema->validate($row, false) : array();

		if ($errors) {
			throw new OrmValidationException($schema->getName(), $errors);
		}

		$compiler = $this->writeCompiler($schema);
		$dialect = $compiler->getDialect();
		$set = array();

		foreach ($row as $name => $value) {
			$field = $schema->getField($name);
			$set[] = $dialect->quote($field->getName()) . ' = ' . ($value === null ? 'NULL' : $compiler->bind($value, $field->getType()));
		}

		foreach ($expressions as $name => $expression) {
			$set[] = $dialect->quote($name) . ' = ' . $compiler->expr(OrmParser::expression($expression))['sql'];
		}

		return $this->runWrite($compiler, 'UPDATE ' . $dialect->quote($schema->getName()) . ' SET ' . implode(', ', $set));
	}

	// adds $by to a numeric column of the rows matching the conditions
	public function increment($column, $by = 1) {
		$schema = $this->writable('increment');
		$field = $schema->getField($column);

		if (!$field || !$field->isNumeric()) {
			throw new OrmException("increment(): $column isn't a numeric column of {$schema->getName()}");
		}

		if (!OrmCompiler::isNumber($by)) {
			throw new OrmException("increment(): not a number");
		}

		$compiler = $this->writeCompiler($schema);
		$dialect = $compiler->getDialect();
		$name = $dialect->quote($field->getName());

		return $this->runWrite($compiler, 'UPDATE ' . $dialect->quote($schema->getName()) . " SET $name = $name + " . $compiler->bind($by, KPDO::TYPE_DECIMAL));
	}

	public function decrement($column, $by = 1) {
		if (!OrmCompiler::isNumber($by)) {
			throw new OrmException("decrement(): not a number");
		}

		return $this->increment($column, -$by);
	}

	// deletes the rows matching the conditions; returns how many
	public function delete() {
		$schema = $this->writable('delete');
		$compiler = $this->writeCompiler($schema);

		return $this->runWrite($compiler, 'DELETE FROM ' . $compiler->getDialect()->quote($schema->getName()));
	}

	/**
	 * Adds to $table the rows of this query (INSERT INTO ... SELECT), each
	 * select item into the column of $table with its name, or into the
	 * columns $columns, in order. The values come from the database and
	 * aren't validated. $table is on the same server as the tables of the
	 * query; no order, limit or lock. Returns the number of rows added.
	 *
	 *   $this->orm->query('orders o')->select('o.ID', 'o.TOTAL AS AMOUNT')
	 *       ->where('o.YEAR', 2020)->insertInto('orders_archive');
	 */
	public function insertInto($table, ?array $columns = null) {
		if ($this->order || $this->limit !== null || $this->offset > 0 || $this->lock) {
			throw new OrmException("insertInto(): the query has no order, limit, offset or lock");
		}

		$target = $this->schemaOf($table);

		if ($target->isReadOnly()) {
			throw new OrmException("{$target->getName()} is read-only");
		}

		$root = new OrmCompiler($this->orm->dialect($target), $target);
		$dialect = $root->getDialect();
		$built = $this->build($root, false);
		$items = $built['parts']['columns'];

		if ($columns === null) {
			$columns = array();

			foreach ($items as $item) {
				$columns[] = $item['name'];
			}
		} elseif (count($columns) !== count($items)) {
			throw new OrmException("insertInto(): " . count($columns) . " columns for " . count($items) . " select items");
		}

		$names = array();

		foreach ($columns as $name) {
			$field = is_string($name) ? $target->getField($name) : null;

			if (!$field) {
				throw new OrmException("insertInto(): no column " . (is_string($name) ? $name : gettype($name)) . " in {$target->getName()}");
			}

			$names[] = $dialect->quote($field->getName());
		}

		if (count(array_unique(array_map('strtolower', $names))) !== count($names)) {
			throw new OrmException("insertInto(): a column of {$target->getName()} given twice");
		}

		$select = $dialect->select($built['parts'], null, 0);
		$connection = $target->getConnection();

		if (!$connection) {
			throw new OrmException("No connection for {$target->getName()}");
		}

		return $this->execute($connection, $root, 'INSERT INTO ' . $dialect->quote($target->getName()) . ' (' . implode(', ', $names) . ') ' . $select['sql'])->rowCount();
	}

	// ------------------------------------------------------------------ internals

	// $name is the output name of an item of select() (alias or column)
	private function selects($name) {
		foreach ($this->select as $item) {
			$output = $item['alias'] !== null ? $item['alias'] : ($item['expr']['k'] === 'col' ? $item['expr']['c'] : null);

			if ($output !== null && is_string($name) && strcasecmp($output, trim($name)) === 0) {
				return true;
			}
		}

		return false;
	}

	// the value of the output column $name of a row, whatever its case
	private static function column(array $row, $name) {
		foreach ($row as $key => $value) {
			if (strcasecmp((string) $key, trim($name)) === 0) {
				return $value;
			}
		}

		return null;
	}

	/**
	 * The SELECT of a condition: $exists for EXISTS (what it selects doesn't
	 * matter), otherwise one column. Without order or limit, which not
	 * every database takes in a subquery.
	 */
	public function compileSubquery(OrmCompiler $parent, $exists) {
		if ($this->order || $this->limit !== null || $this->offset > 0 || $this->lock) {
			throw new OrmException("A subquery has no order, limit, offset or lock");
		}

		$query = clone $this;

		if ($exists) {
			$query->select = array(array('expr' => array('k' => 'num', 'v' => '1'), 'alias' => 'KIWI_X'));
		}

		$built = $query->build($parent);

		if (count($built['parts']['columns']) !== 1) {
			throw new OrmException("A subquery compared with a value selects one column, not " . count($built['parts']['columns']));
		}

		$select = $built['compiler']->getDialect()->select($built['parts'], null, 0);
		$types = array_values($built['types']);

		return array('sql' => $select['sql'], 'type' => $types[0]);
	}

	/**
	 * This query read as a table called $alias in another (fromSub(),
	 * joinSub()): array('sql' => its SELECT, 'schema' => TableSchema with
	 * its columns). Order only with a limit (rows without one have none).
	 */
	private function derivedTable(OrmCompiler $outer, $alias) {
		if ($this->lock) {
			throw new OrmException("$alias: a query read as a table has no lock");
		}

		if ($this->order && $this->limit === null && $this->offset === 0) {
			throw new OrmException("$alias: a query read as a table has an order only with limit()");
		}

		$built = $this->build($outer, false);
		$select = $built['compiler']->getDialect()->select($built['parts'], $this->limit, $this->offset);
		$fields = array();
		$position = 0;

		foreach ($built['types'] as $name => $type) {
			$fields[] = new FieldSchema(array('name' => $name, 'type' => $type !== null ? $type : KPDO::TYPE_VARCHAR, 'nullable' => true, 'position' => ++$position));
		}

		return array('sql' => $select['sql'], 'schema' => $this->mainSchema()->derived($alias, $fields));
	}

	// $table: a name ('name alias'), or an OrmQuery with $alias (joinSub())
	private function addJoin($type, $table, $left, $right, $args, $subAlias = null) {
		if ($table instanceof OrmQuery) {
			$name = clone $table;
			$alias = self::alias($subAlias, 'joinSub');

			if ($args < 2) {
				throw new OrmException("joinSub($alias): give the columns, or a function with the conditions");
			}
		} else {
			list($name, $alias) = self::tableSpec($table);
		}

		$on = null;

		// conditions: an OrmConditions given to the function
		if ($args === 2 && $left instanceof Closure) {
			$conditions = new OrmConditions($this->orm, 'AND');
			call_user_func($left, $conditions);

			$this->joins[] = array('type' => $type, 'table' => $name, 'alias' => $alias, 'on' => null, 'conditions' => $conditions);

			return $this;
		}

		if ($args === 2 && is_array($left)) {
			$on = $left;
		} elseif ($args >= 3) {
			$on = array($left => $right);
		} elseif ($args === 2) {
			throw new OrmException("join(): give two columns, or an array of column => column");
		}

		$pairs = null;

		if ($on !== null) {
			$pairs = array();

			foreach ($on as $a => $b) {
				if (!is_string($a) || !is_string($b)) {
					throw new OrmException("join(): column => column");
				}

				$pairs[] = array(OrmParser::expression($a), OrmParser::expression($b));
			}

			if (!$pairs) {
				throw new OrmException("join(): no columns");
			}
		}

		$this->joins[] = array('type' => $type, 'table' => $name, 'alias' => $alias, 'on' => $pairs, 'conditions' => null);

		return $this;
	}

	private function schemaOf($name) {
		return $this->orm->schemaOf($name, $this->module);
	}

	// the table whose connection runs the query: the first one, or the
	// first one of the query read as a table
	private function mainSchema() {
		return $this->table instanceof OrmQuery ? $this->table->mainSchema() : $this->schemaOf($this->table);
	}

	/**
	 * The schema and the SQL of a table of the FROM: a registered table, or
	 * a query read as a table (compiled on $compiler's values).
	 */
	private function fromTable(OrmCompiler $compiler, $table, $alias) {
		if ($table instanceof OrmQuery) {
			$derived = $table->derivedTable($compiler, $alias);

			return array($derived['schema'], '(' . $derived['sql'] . ')');
		}

		$schema = $this->schemaOf($table);

		return array($schema, $compiler->tableSql($schema));
	}

	/**
	 * Compiles the SELECT: array('compiler' => OrmCompiler, 'parts' => for
	 * OrmDialect::select(), 'types' => output name => KPDO type).
	 */
	private function build(?OrmCompiler $parent = null, $sees = true) {
		$schema = $this->mainSchema();
		$compiler = $parent ? ($sees ? $parent->child($schema) : $parent->sibling($schema)) : new OrmCompiler($this->orm->dialect($schema), $schema);
		$dialect = $compiler->getDialect();

		list($first, $sql) = $this->fromTable($compiler, $this->table, $this->alias);
		$compiler->addTable($first, $this->alias, $dialect->quote($this->alias));
		$from = 'FROM ' . $sql . ' AS ' . $dialect->quote($this->alias);

		foreach ($this->joins as $join) {
			list($joined, $sql) = $this->fromTable($compiler, $join['table'], $join['alias']);

			if ($join['conditions'] !== null) {
				$compiler->addTable($joined, $join['alias'], $dialect->quote($join['alias']));
				$condition = $join['conditions']->compileConditions($compiler);

				if ($condition === null) {
					throw new OrmException("join({$join['alias']}): no conditions");
				}

				$on = array($condition);
			} else {
				$pairs = $join['on'] !== null ? $join['on'] : $this->referencePairs($compiler, $join['alias'], $joined);

				$compiler->addTable($joined, $join['alias'], $dialect->quote($join['alias']));

				$on = array();

				foreach ($pairs as $pair) {
					$on[] = $compiler->expr($pair[0])['sql'] . ' = ' . $compiler->expr($pair[1])['sql'];
				}
			}

			$from .= ' ' . $join['type'] . ' JOIN ' . $sql . ' AS ' . $dialect->quote($join['alias']) . ' ON ' . implode(' AND ', $on);
		}

		$where = $this->compileConditions($compiler);

		// what is selected
		$items = array();
		$names = array();
		$select = $this->select ? $this->select : array(array('expr' => array('k' => 'star', 't' => null), 'alias' => null));

		foreach ($select as $item) {
			if ($item['expr']['k'] === 'star') {
				$bare = $item['expr']['t'] === null;
				$entries = $bare ? $compiler->getTables() : array($compiler->getTable($item['expr']['t']));

				if (!$bare && !$entries[0]) {
					throw new OrmException("No table {$item['expr']['t']} in the query");
				}

				foreach ($entries as $entry) {
					foreach ($entry['schema']->getFields() as $field) {
						if ($bare && isset($names[strtolower($field->getName())])) {
							continue;     // the first table's
						}

						$compiled = $compiler->expr(array('k' => 'col', 't' => $entry['alias'], 'c' => $field->getName()));
						$compiled['name'] = $field->getName();
						$items[] = $compiled;
						$names[strtolower($field->getName())] = true;
					}
				}

				continue;
			}

			$compiled = $compiler->expr($item['expr'], true);

			if ($item['alias'] !== null) {
				$compiled['name'] = $item['alias'];
			} elseif ($compiled['field']) {
				$compiled['name'] = $compiled['field']->getName();
			} else {
				throw new OrmException("Give a name to what isn't a column: ... AS NAME");
			}

			$items[] = $compiled;
			$names[strtolower($compiled['name'])] = true;
		}

		$seen = array();

		foreach ($items as $item) {
			$key = strtolower($item['name']);

			if (isset($seen[$key])) {
				throw new OrmException("Two columns named {$item['name']} in select(): give one of them another name with AS");
			}

			$seen[$key] = true;
		}

		$compiler->setItems($items);

		// groups
		$group = array();

		foreach ($this->group as $node) {
			$compiled = $compiler->expr($node, false, true);
			$group[] = $compiled['sql'];
		}

		$aggregated = (bool) $group;

		foreach ($items as $item) {
			$aggregated = $aggregated || $item['agg'];
		}

		// with groups, what isn't an aggregate is one of the groups (the
		// databases that allow otherwise give back any row's value)
		if ($aggregated) {
			foreach ($items as $item) {
				if ($item['agg'] || in_array($item['sql'], $group, true)) {
					continue;
				}

				foreach ($item['refs'] as $ref) {
					if (!in_array($ref, $group, true)) {
						throw new OrmException("{$item['name']} is neither in groupBy() nor an aggregate");
					}
				}
			}
		}

		$having = $this->having->compileConditions($compiler, true);

		if ($having !== null && !$aggregated) {
			throw new OrmException("having() without groupBy() or aggregates: use where()");
		}

		// order: a select item by its name, or any expression
		$order = array();

		foreach ($this->order as $item) {
			$node = $item['expr'];

			if ($node['k'] === 'col' && $node['t'] === null && ($selected = $compiler->item($node['c']))) {
				$order[] = array('sql' => $selected['sql'], 'name' => $selected['name'], 'dir' => $item['dir']);
				continue;
			}

			$compiled = $compiler->expr($node, $aggregated, true);
			$name = null;

			foreach ($items as $selected) {
				if ($selected['sql'] === $compiled['sql']) {
					$name = $selected['name'];
					break;
				}
			}

			if ($name === null && $this->unions) {
				throw new OrmException("With union(), order by the names of the select items");
			}

			$order[] = array('sql' => $compiled['sql'], 'name' => $name, 'dir' => $item['dir']);
		}

		$types = array();
		$columns = array();

		foreach ($items as $item) {
			$types[$item['name']] = $item['type'];
			$columns[] = array('sql' => $item['sql'], 'name' => $item['name']);
		}

		// the queries of union(): their own names, the values of this one
		$union = '';

		foreach ($this->unions as $entry) {
			$query = $entry['query'];

			if ($query->order || $query->limit !== null || $query->offset > 0 || $query->lock || $query->unions) {
				throw new OrmException("A query of union() has no order, limit, lock or union of its own: give them to the first");
			}

			$other = $query->build($compiler, false);

			if (count($other['parts']['columns']) !== count($columns)) {
				throw new OrmException("union(): " . count($columns) . " columns in the first query, " . count($other['parts']['columns']) . " in another");
			}

			$union .= ' UNION ' . ($entry['all'] ? 'ALL ' : '') . $dialect->select($other['parts'], null, 0)['sql'];
		}

		return array(
			'compiler' => $compiler,
			'types'    => $types,
			'grouped'  => $aggregated || $this->distinct || (bool) $this->unions,
			'parts'    => array(
				'distinct' => $this->distinct,
				'columns'  => $columns,
				'from'     => $from,
				'where'    => $where !== null ? ' WHERE ' . $where : '',
				'group'    => $group ? ' GROUP BY ' . implode(', ', $group) : '',
				'having'   => $having !== null ? ' HAVING ' . $having : '',
				'order'    => $order,
				'union'    => $union,
			),
		);
	}

	/**
	 * join() without columns: the one reference (krs_fields REF_TABLE)
	 * between $joined and the tables already in the query, either way.
	 */
	private function referencePairs(OrmCompiler $compiler, $alias, TableSchema $joined) {
		$found = array();

		foreach ($compiler->getTables() as $entry) {
			// a column of the joined table referring to a table of the query
			foreach ($joined->getFields() as $field) {
				$target = self::referenced($field, $entry['schema']);

				if ($target) {
					$found[] = array(array('k' => 'col', 't' => $alias, 'c' => $field->getName()), array('k' => 'col', 't' => $entry['alias'], 'c' => $target));
				}
			}

			// a column of a table of the query referring to the joined table
			foreach ($entry['schema']->getFields() as $field) {
				$target = self::referenced($field, $joined);

				if ($target) {
					$found[] = array(array('k' => 'col', 't' => $alias, 'c' => $target), array('k' => 'col', 't' => $entry['alias'], 'c' => $field->getName()));
				}
			}
		}

		if (count($found) !== 1) {
			throw new OrmException("join({$joined->getName()}): " . ($found ? count($found) . " references" : "no reference") . " between it and the tables of the query: give the columns");
		}

		return array($found[0]);
	}

	// the column of $table that $field refers to, null if it refers elsewhere
	private static function referenced(FieldSchema $field, TableSchema $table) {
		$reference = $field->getReference();

		if (!$reference) {
			return null;
		}

		if (strcasecmp($reference['table'], $table->getRegisteredName()) !== 0 && ($table->getAlias() === '' || strcasecmp($reference['table'], $table->getAlias()) !== 0)) {
			return null;
		}

		if ($reference['field'] !== '') {
			return $reference['field'];
		}

		$key = $table->getSinglePrimaryKey();

		return $key ? $key->getName() : null;
	}

	private function aggregate($function, $expression) {
		if ($this->group) {
			throw new OrmException("$function() over the whole query: with groupBy(), select('$function(...) AS NAME') instead");
		}

		$this->noUnion("$function()", "fromSub() with the union, then $function()");

		$query = clone $this;
		$query->order = array();
		$query->lock = false;
		$query->select = array(array('expr' => array('k' => 'fn', 'n' => $function, 'a' => array(OrmParser::expression($expression)), 'd' => false, 's' => false), 'alias' => 'KIWI_V'));

		$row = $query->first();

		return $row ? $row['KIWI_V'] : null;
	}

	// the rows as the caller gets them: without the helper columns of the
	// dialect, the values as the dialect gives them back
	private function rows(array $rows, array $built, array $hidden) {
		$dialect = $built['compiler']->getDialect();
		$types = $built['types'];
		$result = array();

		foreach ($rows as $row) {
			foreach ($hidden as $name) {
				unset($row[$name]);
			}

			foreach ($row as $name => $value) {
				if (isset($types[$name])) {
					$row[$name] = $dialect->fetched($value, $types[$name]);
				}
			}

			$result[] = $row;
		}

		return $result;
	}

	private function writable($what) {
		if ($this->joins || $this->select || $this->distinct || $this->group || $this->having->hasConditions() || $this->order || $this->limit !== null || $this->offset > 0 || $this->unions || $this->lock || !is_string($this->table)) {
			throw new OrmException("$what() works on the rows of one table: no join, select, group, order, limit, union, lock or query read as a table (a condition with a subquery instead)");
		}

		$schema = $this->schemaOf($this->table);

		if ($schema->isReadOnly()) {
			throw new OrmException("{$schema->getName()} is read-only");
		}

		return $schema;
	}

	// the columns qualified with the table's own name: not every database
	// takes an alias in an UPDATE or a DELETE
	private function writeCompiler(TableSchema $schema) {
		$compiler = new OrmCompiler($this->orm->dialect($schema), $schema);
		$compiler->addTable($schema, $this->alias, $compiler->getDialect()->quote($schema->getName()));

		return $compiler;
	}

	private function runWrite(OrmCompiler $compiler, $sql) {
		$where = $this->compileConditions($compiler);

		if ($where === null && !$this->allRows) {
			throw new OrmException("No conditions: to change or delete every row, call allRows() first");
		}

		return $this->run($compiler, $sql . ($where !== null ? ' WHERE ' . $where : ''))->rowCount();
	}

	private function run(OrmCompiler $compiler, $sql) {
		$schema = $this->mainSchema();
		$connection = $schema->getConnection();

		if (!$connection) {
			throw new OrmException("No connection for {$schema->getName()}");
		}

		return $this->execute($connection, $compiler, $sql);
	}

	private function execute(KPDO $connection, OrmCompiler $compiler, $sql) {
		$stmt = $connection->prepare($sql);
		$params = $compiler->getParams();

		// bindParam() keeps a reference: each value has its own slot
		foreach ($params as $i => $param) {
			$stmt->bindParam($param['name'], $params[$i]['value'], $param['type']);
		}

		$stmt->execute();

		return $stmt;
	}

	// what lockForUpdate() adds to the SELECT, '' without it
	private function lockClause(array $built) {
		if (!$this->lock) {
			return '';
		}

		if ($built['grouped'] || !is_string($this->table)) {
			throw new OrmException("lockForUpdate(): only the rows of tables, without distinct, groups, aggregates or union");
		}

		foreach ($this->joins as $join) {
			if (!is_string($join['table'])) {
				throw new OrmException("lockForUpdate(): no query read as a table");
			}
		}

		return $built['compiler']->getDialect()->lockClause();
	}

	private function noUnion($what, $instead) {
		if ($this->unions) {
			throw new OrmException("$what on a query with union(): $instead");
		}
	}

	// the alias of a query read as a table or of a select item
	private static function alias($alias, $what) {
		if (!is_string($alias) || !preg_match('/^[A-Za-z_$#@][A-Za-z0-9_$#@]*$/', $alias)) {
			throw new OrmException("$what(): an alias is needed (letters, digits, _), not " . (is_string($alias) ? "'$alias'" : gettype($alias)));
		}

		return $alias;
	}

	// 'name', 'name alias', 'name AS alias' => array(name, alias); a name
	// with {tenant} (a table per tenant by its registered name) needs an alias
	private static function tableSpec($text) {
		if (!is_string($text) || !preg_match('/^\s*((?:[A-Za-z0-9_$#@]|\{tenant\})+)(?:\s+(?:AS\s+)?([A-Za-z_$#@][A-Za-z0-9_$#@]*))?\s*$/i', $text, $match) || (isset($match[2]) && strcasecmp($match[2], 'AS') === 0)) {
			throw new OrmException("Table not understood: " . (is_string($text) ? $text : gettype($text)) . " (name, or name and alias)");
		}

		$alias = isset($match[2]) && $match[2] !== '' ? $match[2] : $match[1];

		if (SchemaRepository::hasTenant($alias)) {
			throw new OrmException("{$match[1]}: give it an alias, or use the alias of the table");
		}

		return array($match[1], $alias);
	}
}
?>
