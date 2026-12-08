<?php
/**
 * Conditions of an OrmQuery (and of its groups): all must hold, or (a
 * group of whereAny()) at least one.
 *
 *   ->where('STATUS', 'open')                    STATUS = 'open'
 *   ->where('TOTAL >=', 100)                     operator after the expression
 *   ->where('NOTE', null)                        NOTE IS NULL ('NOTE <>' => IS NOT NULL)
 *   ->where('ID', array(1, 2, 3))                ID IN (1, 2, 3)  (empty list: nothing matches)
 *   ->where('DATE BETWEEN', array($from, $to))
 *   ->where('NAME STARTS WITH', $text)           also CONTAINS, ENDS WITH: % and _ in
 *                                                $text are plain characters
 *   ->where('NAME LIKE', 'A%')                   the pattern as it is; \ escapes % and _
 *   ->where('YEAR(o.DATE)', 2026)                any expression on the left (see OrmParser)
 *   ->where(array('STATUS' => 'open', 'TOTAL >=' => 100))
 *   ->where('CUSTOMER_ID IN', $subquery)         an OrmQuery selecting one column
 *   ->whereColumn('o.TOTAL >', 'o.PAID')         compares two expressions
 *   ->where("o.TOTAL > o.PAID OR o.NOTE IS NULL")  a whole condition (see
 *                                                OrmParser): texts in it are bound
 *   ->where($orm->expr('o.TOTAL > ? * o.QTY', $price))   with values from PHP
 *   ->where('o.TOTAL >', $orm->expr('o.PAID * ?', 2))    an expression as the value
 *   ->whereAny(function ($q) { $q->where(...)->where(...); })   ( ... OR ... )
 *   ->whereAll(function ($q) { ... })            ( ... AND ... ), e.g. inside whereAny()
 *   ->whereNot(function ($q) { ... })            NOT ( ... AND ... )
 *   ->whereExists($subquery), ->whereNotExists($subquery)
 *
 * Operators: = <> != < <= > >= LIKE, NOT LIKE, IN, NOT IN, BETWEEN,
 * NOT BETWEEN, CONTAINS, STARTS WITH, ENDS WITH. Values are bound, never
 * written into the SQL. A value that isn't a number, compared with = or IN
 * to a numeric column, matches nothing; with the other operators it throws
 * OrmException. A group left empty adds no condition.
 */
class OrmConditions {
	protected $orm;
	protected $glue;
	protected $conditions = array();

	public function __construct(Orm $orm, $glue = 'AND') {
		$this->orm = $orm;
		$this->glue = $glue;
	}

	public function where($condition, $value = null) {
		if (func_num_args() === 1) {
			if (is_string($condition) || $condition instanceof OrmExpr) {
				$this->conditions[] = array('t' => 'bool', 'expr' => OrmParser::boolean($condition));

				return $this;
			}

			if (!is_array($condition)) {
				throw new OrmException("where() with one argument takes a condition, or an array of condition => value");
			}

			foreach ($condition as $text => $item) {
				if (!is_string($text)) {
					throw new OrmException("where(): the keys of the array are conditions, not " . gettype($text));
				}

				$this->where($text, $item);
			}

			return $this;
		}

		$parsed = OrmParser::condition($condition);

		self::checkValue($value);

		$this->conditions[] = array('t' => 'cmp', 'expr' => $parsed['expr'], 'op' => $parsed['op'], 'value' => $value);

		return $this;
	}

	public function whereColumn($left, $right) {
		$parsed = OrmParser::condition($left);

		if (!in_array($parsed['op'], array('=', '<>', '<', '<=', '>', '>='), true)) {
			throw new OrmException("whereColumn(): only = <> < <= > >=, not {$parsed['op']}");
		}

		$this->conditions[] = array('t' => 'col', 'expr' => $parsed['expr'], 'op' => $parsed['op'], 'right' => OrmParser::expression($right));

		return $this;
	}

	public function whereAny(callable $build) {
		return $this->group('OR', $build, false);
	}

	public function whereAll(callable $build) {
		return $this->group('AND', $build, false);
	}

	public function whereNot(callable $build) {
		return $this->group('AND', $build, true);
	}

	public function whereExists(OrmQuery $query) {
		$this->conditions[] = array('t' => 'exists', 'query' => $query, 'not' => false);

		return $this;
	}

	public function whereNotExists(OrmQuery $query) {
		$this->conditions[] = array('t' => 'exists', 'query' => $query, 'not' => true);

		return $this;
	}

	// ------------------------------------------------------------------ internals

	public function hasConditions() {
		return (bool) $this->conditions;
	}

	// the SQL of the conditions, null if there are none (OrmCompiler)
	public function compileConditions(OrmCompiler $compiler, $having = false) {
		$parts = array();

		foreach ($this->conditions as $condition) {
			$sql = $compiler->condition($condition, $having);

			if ($sql !== null) {
				$parts[] = $sql;
			}
		}

		if (!$parts) {
			return null;
		}

		return count($parts) === 1 ? $parts[0] : '(' . implode(' ' . $this->glue . ' ', $parts) . ')';
	}

	private function group($glue, callable $build, $not) {
		$group = new OrmConditions($this->orm, $glue);

		call_user_func($build, $group);

		$this->conditions[] = array('t' => 'group', 'group' => $group, 'not' => $not);

		return $this;
	}

	private static function checkValue($value) {
		if ($value === null || is_scalar($value) || $value instanceof OrmQuery || $value instanceof OrmExpr) {
			return;
		}

		if (is_array($value)) {
			foreach ($value as $item) {
				if (!is_scalar($item)) {
					throw new OrmException("Only scalar values in a list");
				}
			}

			return;
		}

		throw new OrmException("Values of conditions: null, scalars, lists of scalars, an OrmQuery or an OrmExpr, not " . gettype($value));
	}
}
?>
