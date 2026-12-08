<?php
/**
 * Turns the trees of OrmParser and the conditions of OrmConditions into
 * the SQL of one database (OrmDialect), checking every name against the
 * tables of the query (and, in a subquery, of the queries around it), and
 * collecting the values to bind. Used by OrmQuery; one per query level, the
 * subqueries sharing the dialect, the database and the values.
 *
 * A compiled expression is array('sql' => ..., 'type' => KPDO type or null,
 * 'agg' => it has an aggregate, 'field' => FieldSchema when it's a column,
 * 'refs' => the SQL of the columns it uses outside aggregates).
 */
final class OrmCompiler {
	// name => array(min arguments, max (-1: any), result type (KPDO type, or
	// 'arg': the first argument's), aggregate)
	private static $functions = array(
		'UPPER'    => array(1, 1, KPDO::TYPE_VARCHAR, false),
		'LOWER'    => array(1, 1, KPDO::TYPE_VARCHAR, false),
		'TRIM'     => array(1, 1, KPDO::TYPE_VARCHAR, false),
		'CONCAT'   => array(2, -1, KPDO::TYPE_VARCHAR, false),
		'LENGTH'   => array(1, 1, KPDO::TYPE_INTEGER, false),
		'SUBSTR'   => array(2, 3, KPDO::TYPE_VARCHAR, false),
		'COALESCE' => array(2, -1, 'arg', false),
		'IFNULL'   => array(2, 2, 'arg', false),
		'NULLIF'   => array(2, 2, 'arg', false),
		'GREATEST' => array(2, -1, 'arg', false),
		'LEAST'    => array(2, -1, 'arg', false),
		'ABS'      => array(1, 1, 'arg', false),
		'ROUND'    => array(1, 2, 'arg', false),
		'FLOOR'    => array(1, 1, 'arg', false),
		'CEIL'     => array(1, 1, 'arg', false),
		'MOD'      => array(2, 2, 'arg', false),
		'YEAR'     => array(1, 1, KPDO::TYPE_INTEGER, false),
		'MONTH'    => array(1, 1, KPDO::TYPE_INTEGER, false),
		'DAY'      => array(1, 1, KPDO::TYPE_INTEGER, false),
		'HOUR'     => array(1, 1, KPDO::TYPE_INTEGER, false),
		'MINUTE'   => array(1, 1, KPDO::TYPE_INTEGER, false),
		'SECOND'   => array(1, 1, KPDO::TYPE_INTEGER, false),
		'DATE'     => array(1, 1, KPDO::TYPE_DATE, false),
		'TODAY'    => array(0, 0, KPDO::TYPE_DATE, false),
		'NOW'      => array(0, 0, KPDO::TYPE_TIMESTAMP, false),
		// a date or timestamp plus a number of days, months, seconds
		'ADD_DAYS'    => array(2, 2, 'arg', false),
		'ADD_MONTHS'  => array(2, 2, 'arg', false),
		'ADD_SECONDS' => array(2, 2, 'arg', false),
		// from the first date (timestamp) to the second, in whole days (seconds)
		'DAYS_BETWEEN'    => array(2, 2, KPDO::TYPE_INTEGER, false),
		'SECONDS_BETWEEN' => array(2, 2, KPDO::TYPE_BIGINT, false),
		'COUNT'    => array(1, 1, KPDO::TYPE_INTEGER, true),
		'SUM'      => array(1, 1, 'arg', true),
		'AVG'      => array(1, 1, KPDO::TYPE_DECIMAL, true),
		'MIN'      => array(1, 1, 'arg', true),
		'MAX'      => array(1, 1, 'arg', true),
	);

	private static $numericTypes = array(KPDO::TYPE_SMALLINT, KPDO::TYPE_INTEGER, KPDO::TYPE_BIGINT, KPDO::TYPE_DECIMAL, KPDO::TYPE_REAL, KPDO::TYPE_FLOAT, KPDO::TYPE_DOUBLE, KPDO::TYPE_BOOLEAN);

	private $dialect;
	private $params;
	private $parent;

	// the table the query runs on (its connection), the outer query's in a
	// subquery
	private $main;

	// lower-case alias => array('alias' => ..., 'schema' => TableSchema, 'sql' => qualifier)
	private $tables = array();

	// lower-case output name => compiled select item (order, group, having)
	private $items = array();

	/**
	 * $main: the table whose connection runs the query. With $parent, a
	 * query inside another, sharing its values: $sees, the names of the
	 * queries around it are visible (a subquery of a condition or of
	 * select()); not for a query used as a table, or in a UNION.
	 */
	public function __construct(OrmDialect $dialect, TableSchema $main, ?OrmCompiler $parent = null, $sees = true) {
		$this->dialect = $dialect;
		$this->parent = $parent && $sees ? $parent : null;
		$this->params = $parent ? $parent->params : new ArrayObject();
		$this->main = $parent ? $parent->main : $main;
	}

	public function getDialect() {
		return $this->dialect;
	}

	// a compiler for a subquery: the names of this query stay visible
	public function child(TableSchema $schema) {
		$this->sameServer($schema);

		return new OrmCompiler($this->dialect, $this->main, $this);
	}

	// a compiler for a query used as a table, or for a query of a UNION:
	// same server and values, its own names
	public function sibling(TableSchema $schema) {
		$this->sameServer($schema);

		return new OrmCompiler($this->dialect, $this->main, $this, false);
	}

	/**
	 * Adds a table to the query under $alias; $qualifier: what the columns
	 * are prefixed with (the quoted alias, or the quoted table name in an
	 * UPDATE or a DELETE).
	 */
	public function addTable(TableSchema $schema, $alias, $qualifier) {
		$this->sameServer($schema);

		$key = strtolower($alias);

		if (isset($this->tables[$key])) {
			throw new OrmException("Two tables of the query named $alias: give one another alias");
		}

		$this->tables[$key] = array('alias' => $alias, 'schema' => $schema, 'sql' => $qualifier);
	}

	/**
	 * The name of a table in the FROM: the table alone when it's in the
	 * database the query runs on, else with its database (MySQL) or library
	 * (IBM i): a table per tenant in the tenant's database, joined to the
	 * tables of everybody.
	 */
	public function tableSql(TableSchema $schema) {
		$this->sameServer($schema);

		$name = $this->dialect->quote($schema->getName());

		if ($schema->getDatabaseId() === $this->main->getDatabaseId() && $schema->getSchemaName() === $this->main->getSchemaName()) {
			return $name;
		}

		if ($schema->getSchemaName() === '') {
			throw new OrmException("{$schema->getName()}: its connection doesn't name its database, so it can't be used with {$this->main->getName()}");
		}

		return $this->dialect->quote($schema->getSchemaName()) . '.' . $name;
	}

	// the tables, in the order they were added
	public function getTables() {
		return $this->tables;
	}

	public function getTable($alias) {
		$key = strtolower((string) $alias);

		return isset($this->tables[$key]) ? $this->tables[$key] : null;
	}

	public function setItems(array $items) {
		$this->items = array();

		foreach ($items as $item) {
			$this->items[strtolower($item['name'])] = $item;
		}
	}

	// the select item named $name (an alias), null if none
	public function item($name) {
		$key = strtolower((string) $name);

		return isset($this->items[$key]) ? $this->items[$key] : null;
	}

	// ------------------------------------------------------------------ values

	/**
	 * A value bound with a type: numbers as numbers, anything else (text,
	 * dates, binary) as a string. Returns its placeholder.
	 */
	public function bind($value, $type) {
		if (is_bool($value)) {
			$value = $value ? 1 : 0;
		}

		$name = ':p' . count($this->params);

		$this->params[] = array('name' => $name, 'value' => $value, 'type' => in_array($type, self::$numericTypes, true) ? $type : KPDO::TYPE_VARCHAR);

		return $name;
	}

	// array(array('name' => ..., 'value' => ..., 'type' => ...), ...)
	public function getParams() {
		return $this->params->getArrayCopy();
	}

	public static function isNumericType($type) {
		return in_array($type, self::$numericTypes, true);
	}

	public static function isNumber($value) {
		return is_int($value) || is_float($value) || is_bool($value) || (is_string($value) && is_numeric(trim($value)));
	}

	// ------------------------------------------------------------------ expressions

	/**
	 * $node: from OrmParser. $aggregates: COUNT, SUM... allowed; $aliases:
	 * an unqualified name may be a select item (ORDER BY, GROUP BY, HAVING).
	 */
	public function expr(array $node, $aggregates = false, $aliases = false) {
		switch ($node['k']) {
			case 'col':
				if ($aliases && $node['t'] === null && ($item = $this->item($node['c']))) {
					if ($item['agg'] && !$aggregates) {
						throw new OrmException("{$node['c']} is an aggregate: not allowed here");
					}

					return $item;
				}

				return $this->column($node['t'], $node['c']);

			case 'star':
				throw new OrmException("* only stands alone in select()");

			case 'num':
				return array('sql' => $node['v'], 'type' => strpos($node['v'], '.') === false ? KPDO::TYPE_INTEGER : KPDO::TYPE_DECIMAL, 'agg' => false, 'field' => null, 'refs' => array());

			case 'str':
				return array('sql' => $this->bind($node['v'], KPDO::TYPE_VARCHAR), 'type' => KPDO::TYPE_VARCHAR, 'agg' => false, 'field' => null, 'refs' => array());

			case 'neg':
				$operand = $this->expr($node['e'], $aggregates, $aliases);

				return array('sql' => '(-' . $operand['sql'] . ')', 'type' => $operand['type'], 'agg' => $operand['agg'], 'field' => null, 'refs' => $operand['refs']);

			case 'op':
				$left = $this->expr($node['l'], $aggregates, $aliases);
				$right = $this->expr($node['r'], $aggregates, $aliases);

				$integers = in_array($left['type'], array(KPDO::TYPE_SMALLINT, KPDO::TYPE_INTEGER, KPDO::TYPE_BIGINT), true)
					&& in_array($right['type'], array(KPDO::TYPE_SMALLINT, KPDO::TYPE_INTEGER, KPDO::TYPE_BIGINT), true);

				return array(
					'sql'   => $this->dialect->arithmetic($node['o'], $left, $right),
					'type'  => $integers && $node['o'] !== '/' ? KPDO::TYPE_BIGINT : KPDO::TYPE_DECIMAL,
					'agg'   => $left['agg'] || $right['agg'],
					'field' => null,
					'refs'  => array_merge($left['refs'], $right['refs']),
				);

			case 'fn':
				return $this->call($node, $aggregates, $aliases);

			case 'null':
				return array('sql' => 'NULL', 'type' => null, 'agg' => false, 'field' => null, 'refs' => array());

			case 'val':
				return $this->value($node['v']);

			case 'case':
				$sql = 'CASE';
				$type = null;
				$agg = false;
				$refs = array();
				$branches = $node['w'];

				if ($node['e'] !== null) {
					$branches[] = array(null, $node['e']);
				}

				foreach ($branches as $branch) {
					if ($branch[0] !== null) {
						$condition = $this->boolean($branch[0], $aggregates, $aliases);
						$agg = $agg || $condition['agg'];
						$refs = array_merge($refs, $condition['refs']);
					}

					$result = $this->expr($branch[1], $aggregates, $aliases);
					$sql .= $branch[0] !== null ? ' WHEN ' . $condition['sql'] . ' THEN ' . $result['sql'] : ' ELSE ' . $result['sql'];
					$type = $type === null ? $result['type'] : $type;
					$agg = $agg || $result['agg'];
					$refs = array_merge($refs, $result['refs']);
				}

				return array('sql' => $sql . ' END', 'type' => $type, 'agg' => $agg, 'field' => null, 'refs' => $refs);

			case 'sub':
				// a subquery giving one value (OrmQuery::selectSub())
				$sub = $node['q']->compileSubquery($this, false);

				return array('sql' => '(' . $sub['sql'] . ')', 'type' => $sub['type'], 'agg' => false, 'field' => null, 'refs' => array());

			case 'cast':
				$operand = $this->expr($node['e'], $aggregates, $aliases);
				$types = array('INTEGER' => KPDO::TYPE_INTEGER, 'BIGINT' => KPDO::TYPE_BIGINT, 'DECIMAL' => KPDO::TYPE_DECIMAL, 'VARCHAR' => KPDO::TYPE_VARCHAR, 'CHAR' => KPDO::TYPE_CHAR, 'DATE' => KPDO::TYPE_DATE, 'TIME' => KPDO::TYPE_TIME, 'TIMESTAMP' => KPDO::TYPE_TIMESTAMP);

				return array('sql' => $this->dialect->cast($operand['sql'], $node['t'], $node['p'], $node['s']), 'type' => $types[$node['t']], 'agg' => $operand['agg'], 'field' => null, 'refs' => $operand['refs']);
		}

		throw new OrmException("Expression not understood");
	}

	// a value of an OrmExpr: bound with the type of what it is
	private function value($value) {
		if ($value === null) {
			return array('sql' => 'NULL', 'type' => null, 'agg' => false, 'field' => null, 'refs' => array());
		}

		$type = is_bool($value) || is_int($value) ? KPDO::TYPE_INTEGER : (is_float($value) ? KPDO::TYPE_DECIMAL : KPDO::TYPE_VARCHAR);

		return array('sql' => $this->bind($value, $type), 'type' => $type, 'agg' => false, 'field' => null, 'refs' => array());
	}

	/**
	 * A condition of OrmParser::boolean() (also inside CASE and IF):
	 * array('sql' => ..., 'agg' => ..., 'refs' => ...).
	 */
	public function boolean(array $node, $aggregates = false, $aliases = false) {
		$parts = array();

		switch ($node['k']) {
			case 'and':
			case 'or':
				$sqls = array();

				foreach ($node['items'] as $item) {
					$parts[] = $compiled = $this->boolean($item, $aggregates, $aliases);
					$sqls[] = $compiled['sql'];
				}

				$sql = '(' . implode(' ' . strtoupper($node['k']) . ' ', $sqls) . ')';
				break;

			case 'not':
				$parts[] = $compiled = $this->boolean($node['e'], $aggregates, $aliases);
				$sql = 'NOT (' . $compiled['sql'] . ')';
				break;

			case 'cmp':
				$parts[] = $left = $this->expr($node['l'], $aggregates, $aliases);
				$parts[] = $right = $this->expr($node['r'], $aggregates, $aliases);
				$this->comparable($left, $right, $node['l'], $node['r']);
				$sql = $left['sql'] . ' ' . $node['o'] . ' ' . $right['sql'];
				break;

			case 'isnull':
				$parts[] = $operand = $this->expr($node['e'], $aggregates, $aliases);
				$sql = $operand['sql'] . ($node['not'] ? ' IS NOT NULL' : ' IS NULL');
				break;

			case 'like':
				$parts[] = $operand = $this->expr($node['e'], $aggregates, $aliases);
				$parts[] = $pattern = $this->expr($node['p'], $aggregates, $aliases);
				$sql = $operand['sql'] . ($node['not'] ? ' NOT LIKE ' : ' LIKE ') . $pattern['sql'] . $this->dialect->likeEscape();
				break;

			case 'in':
				$parts[] = $operand = $this->expr($node['e'], $aggregates, $aliases);
				$sqls = array();

				foreach ($node['list'] as $i => $item) {
					$parts[] = $compiled = $this->expr($item, $aggregates, $aliases);
					$this->comparable($operand, $compiled, $node['e'], $item);
					$sqls[] = $compiled['sql'];
				}

				$sql = $operand['sql'] . ($node['not'] ? ' NOT IN (' : ' IN (') . implode(', ', $sqls) . ')';
				break;

			case 'between':
				$parts[] = $operand = $this->expr($node['e'], $aggregates, $aliases);
				$parts[] = $low = $this->expr($node['lo'], $aggregates, $aliases);
				$parts[] = $high = $this->expr($node['hi'], $aggregates, $aliases);
				$this->comparable($operand, $low, $node['e'], $node['lo']);
				$this->comparable($operand, $high, $node['e'], $node['hi']);
				$sql = $operand['sql'] . ($node['not'] ? ' NOT BETWEEN ' : ' BETWEEN ') . $low['sql'] . ' AND ' . $high['sql'];
				break;

			default:
				throw new OrmException("Condition not understood");
		}

		$agg = false;
		$refs = array();

		foreach ($parts as $part) {
			$agg = $agg || $part['agg'];
			$refs = array_merge($refs, $part['refs']);
		}

		return array('sql' => $sql, 'agg' => $agg, 'refs' => $refs);
	}

	// a number compared with a text that isn't one: DB2 refuses it, MySQL
	// answers something; refused here for both
	private function comparable(array $left, array $right, array $leftNode, array $rightNode) {
		foreach (array(array($left, $rightNode), array($right, $leftNode)) as $pair) {
			list($compiled, $other) = $pair;

			if (self::isNumericType($compiled['type']) && in_array($other['k'], array('str', 'val'), true) && is_string($other['v']) && !is_numeric(trim($other['v']))) {
				throw new OrmException(($compiled['field'] ? $compiled['field']->getName() : 'A number') . " compared with the text '{$other['v']}'");
			}
		}
	}

	private function call(array $node, $aggregates, $aliases) {
		$name = $node['n'];

		if (!isset(self::$functions[$name])) {
			throw new OrmException("Function not available: $name (see OrmCompiler::\$functions)");
		}

		list($min, $max, $type, $aggregate) = self::$functions[$name];

		if ($aggregate && !$aggregates) {
			throw new OrmException("$name() not allowed here: aggregates go in select(), having() and orderBy()");
		}

		if ($node['s'] && $name !== 'COUNT') {
			throw new OrmException("$name(*): only COUNT(*)");
		}

		if ($node['d'] && !$aggregate) {
			throw new OrmException("DISTINCT only in an aggregate, not in $name()");
		}

		$count = count($node['a']);

		if (!$node['s'] && ($count < $min || ($max >= 0 && $count > $max))) {
			throw new OrmException("$name() takes " . ($min === $max ? $min : "$min to " . ($max < 0 ? 'any' : $max)) . " argument(s), $count given");
		}

		$args = array();
		$refs = array();
		$hasAggregate = $aggregate;

		foreach ($node['a'] as $arg) {
			// no aggregate inside an aggregate
			$compiled = $this->expr($arg, $aggregates && !$aggregate, $aliases);

			$args[] = $compiled;
			$refs = array_merge($refs, $compiled['refs']);
			$hasAggregate = $hasAggregate || $compiled['agg'];
		}

		if ($type === 'arg') {
			$type = $args ? $args[0]['type'] : null;
		}

		return array(
			'sql'   => $this->dialect->call($name, $args, $node['d'], $node['s']),
			'type'  => $type,
			'agg'   => $hasAggregate,
			'field' => null,
			// the columns inside an aggregate don't need grouping
			'refs'  => $aggregate ? array() : $refs,
		);
	}

	// alias.NAME or NAME, in this query or, in a subquery, in the ones around it
	private function column($table, $name) {
		if ($table !== null) {
			$entry = $this->getTable($table);

			if (!$entry) {
				if ($this->parent) {
					return $this->parent->column($table, $name);
				}

				throw new OrmException("No table $table in the query");
			}

			$field = $entry['schema']->getField($name);

			if (!$field) {
				throw new OrmException("No column $name in {$entry['schema']->getName()}" . ($entry['alias'] !== $entry['schema']->getName() ? " ($table)" : ''));
			}

			return $this->columnExpr($entry, $field);
		}

		$found = array();

		foreach ($this->tables as $entry) {
			$field = $entry['schema']->getField($name);

			if ($field) {
				$found[] = array($entry, $field);
			}
		}

		if (count($found) > 1) {
			throw new OrmException("Column $name is in more tables of the query: write alias.$name");
		}

		if ($found) {
			return $this->columnExpr($found[0][0], $found[0][1]);
		}

		if ($this->parent) {
			return $this->parent->column(null, $name);
		}

		throw new OrmException("No column $name in the tables of the query");
	}

	private function columnExpr(array $entry, FieldSchema $field) {
		$sql = $entry['sql'] . '.' . $this->dialect->quote($field->getName());

		return array('sql' => $sql, 'type' => $field->getType(), 'agg' => false, 'field' => $field, 'refs' => array($sql));
	}

	// ------------------------------------------------------------------ conditions

	// the SQL of a condition of OrmConditions, null for an empty group
	public function condition(array $condition, $having = false) {
		switch ($condition['t']) {
			case 'group':
				$sql = $condition['group']->compileConditions($this, $having);

				if ($sql === null) {
					return null;
				}

				return $condition['not'] ? "NOT $sql" : $sql;

			case 'exists':
				return ($condition['not'] ? 'NOT ' : '') . 'EXISTS (' . $condition['query']->compileSubquery($this, true)['sql'] . ')';

			case 'col':
				$left = $this->expr($condition['expr'], $having, $having);
				$right = $this->expr($condition['right'], $having, $having);

				return $left['sql'] . ' ' . $condition['op'] . ' ' . $right['sql'];

			case 'bool':
				return $this->boolean($condition['expr'], $having, $having)['sql'];

			case 'cmp':
				if ($condition['value'] instanceof OrmExpr) {
					if (!in_array($condition['op'], array('=', '<>', '<', '<=', '>', '>='), true)) {
						throw new OrmException("An expression can only be compared with = <> < <= > >=, not {$condition['op']}");
					}

					$left = $this->expr($condition['expr'], $having, $having);
					$right = $this->expr(OrmParser::expression($condition['value']), $having, $having);

					return $left['sql'] . ' ' . $condition['op'] . ' ' . $right['sql'];
				}

				return $this->comparison($this->expr($condition['expr'], $having, $having), $condition['op'], $condition['value']);
		}

		throw new OrmException("Condition not understood");
	}

	private function comparison(array $left, $op, $value) {
		$column = $left['sql'];

		if ($value instanceof OrmQuery) {
			if (!in_array($op, array('=', '<>', '<', '<=', '>', '>=', 'IN', 'NOT IN'), true)) {
				throw new OrmException("A subquery can only be compared with = <> < <= > >= IN NOT IN, not $op");
			}

			return "$column $op (" . $value->compileSubquery($this, false)['sql'] . ")";
		}

		if ($value === null) {
			if ($op === '=') {
				return "$column IS NULL";
			}

			if ($op === '<>') {
				return "$column IS NOT NULL";
			}

			throw new OrmException("null can only be compared with = or <>");
		}

		if ($op === 'BETWEEN' || $op === 'NOT BETWEEN') {
			if (!is_array($value) || count($value) !== 2) {
				throw new OrmException("$op takes a list of two values");
			}

			$value = array_values($value);

			return "$column $op " . $this->operand($left, $op, $value[0]) . ' AND ' . $this->operand($left, $op, $value[1]);
		}

		if (is_array($value) || $op === 'IN' || $op === 'NOT IN') {
			if (!in_array($op, array('=', '<>', 'IN', 'NOT IN'), true)) {
				throw new OrmException("A list can only be compared with =, <>, IN or NOT IN");
			}

			$negate = $op === 'NOT IN' || $op === '<>';
			$items = array();

			foreach ((array) $value as $item) {
				if (self::isNumericType($left['type']) && !self::isNumber($item)) {
					continue;     // matches nothing
				}

				$items[] = $this->bind($item, $left['type']);
			}

			if (!$items) {
				return $negate ? '1 = 1' : '1 = 0';
			}

			return "$column " . ($negate ? 'NOT IN' : 'IN') . ' (' . implode(', ', $items) . ')';
		}

		switch ($op) {
			case 'LIKE':
			case 'NOT LIKE':
				return "$column $op " . $this->bind((string) $value, KPDO::TYPE_VARCHAR) . $this->dialect->likeEscape();

			case 'CONTAINS':
			case 'STARTS WITH':
			case 'ENDS WITH':
				$text = addcslashes((string) $value, '%_\\');
				$pattern = ($op === 'STARTS WITH' ? '' : '%') . $text . ($op === 'ENDS WITH' ? '' : '%');

				return "$column LIKE " . $this->bind($pattern, KPDO::TYPE_VARCHAR) . $this->dialect->likeEscape();
		}

		if (self::isNumericType($left['type']) && !self::isNumber($value) && $op === '=') {
			return '1 = 0';
		}

		return "$column $op " . $this->operand($left, $op, $value);
	}

	// a value compared with $left: a number for a numeric expression
	private function operand(array $left, $op, $value) {
		if (!is_scalar($value)) {
			throw new OrmException("Only scalar values in conditions");
		}

		if (self::isNumericType($left['type']) && !self::isNumber($value)) {
			$what = $left['field'] ? $left['field']->getName() : 'The expression';

			throw new OrmException("$what is numeric: the value compared with $op must be a number");
		}

		return $this->bind($value, $left['type']);
	}

	// ------------------------------------------------------------------ internals

	// the tables of a query are on the same server, reached as the same user
	// (connections of krs_databases with the same driver, host, port, user
	// and dialect): the databases of the tenants and the common one
	private function sameServer(TableSchema $schema) {
		if ($schema->getServer() !== $this->main->getServer()) {
			throw new OrmException("{$schema->getName()} is on connection #{$schema->getDatabaseId()} of krs_databases, {$this->main->getName()} on #{$this->main->getDatabaseId()}: the tables of a query must be on the same server (driver, host, port, user)");
		}
	}
}
?>
