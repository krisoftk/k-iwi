<?php
/**
 * A query written by hand, once per database, in a file of its module: for
 * what OrmQuery can't say (a function of one database, a statement of its
 * own). It is the only SQL a module with a strict policy (see SqlGuard)
 * can run, and it all sits in one place to read: krsobjm/<module>/sql/.
 *
 * krsobjm/shop/sql/sales_by_agent.php:
 *
 *   return array(
 *       'table'  => 'orders',                  // registered: its connection runs it
 *       'params' => array('from' => 'DATE', 'agents' => 'INTEGER[]'),
 *       'mysql'  => "SELECT o.AGENT_ID, GROUP_CONCAT(o.CODE) AS CODES
 *                    FROM {{orders}} o WHERE o.DATE >= :from AND o.AGENT_ID IN (:agents)
 *                    GROUP BY o.AGENT_ID",
 *       'db2i'   => "SELECT o.AGENT_ID, LISTAGG(o.CODE, ',') AS CODES ...",
 *   );
 *
 *   $rows = $this->orm->named('shop/sales_by_agent', array('from' => $from, 'agents' => $ids))->get();
 *
 * - table: the registered table whose connection runs the query (for a
 *   table per tenant, the tenant's of Orm::forTenant());
 * - {{name}}: a registered table (name or alias, also app_{tenant}_items),
 *   written as the database calls it, for the tenant, on the same server;
 * - params: name => KPDO type (INTEGER, DECIMAL, VARCHAR, DATE...); a type
 *   ending in [] takes a list, written as one placeholder each (an empty
 *   list is refused). Every :name of the SQL is declared, every declared
 *   one is used and given, and nothing else is given: OrmException.
 * - a text for each dialect it runs on (mysql, db2i): OrmException on a
 *   connection whose dialect has none.
 *
 * Values are bound. A statement that isn't a SELECT (or WITH) on a
 * read-only table is refused.
 */
final class OrmNamedQuery {
	private static $files = array();

	private $orm;
	private $name;
	private $definition;
	private $params;

	public function __construct(Orm $orm, $name, array $params = array()) {
		$this->orm = $orm;
		$this->name = $name;
		$this->definition = self::load($name);
		$this->params = $params;
	}

	// the rows, column => value
	public function get() {
		$rows = $this->run()->fetchAll(KPDO::FETCH_ASSOC);

		return is_array($rows) ? $rows : array();
	}

	// the first row, null if there's none
	public function first() {
		$row = $this->run()->fetch(KPDO::FETCH_ASSOC);

		return $row ? $row : null;
	}

	// the first value of the first row, null if there's none
	public function value() {
		$row = $this->first();

		return $row ? reset($row) : null;
	}

	// for a statement that changes rows: how many
	public function execute() {
		return $this->run()->rowCount();
	}

	/**
	 * array('sql' => ..., 'params' => placeholder => value): the statement
	 * as it would be sent, to look at.
	 */
	public function toSql() {
		$built = $this->build();
		$params = array();

		foreach ($built['compiler']->getParams() as $param) {
			$params[$param['name']] = $param['value'];
		}

		return array('sql' => $built['sql'], 'params' => $params);
	}

	/**
	 * The definition of a named query: 'module/name' => the array of its
	 * file. OrmException when the name, the file or its content is wrong.
	 */
	public static function load($name) {
		if (!is_string($name) || !preg_match('#^([A-Za-z0-9_]+)/([A-Za-z0-9_]+)$#', $name, $match)) {
			throw new OrmException("Named query: 'module/name', not " . (is_string($name) ? "'$name'" : gettype($name)));
		}

		$file = DIR_MODULE . $match[1] . '/sql/' . $match[2] . '.php';

		if (!array_key_exists($file, self::$files)) {
			if (!is_file($file)) {
				throw new OrmException("Named query $name: no file krsobjm/{$match[1]}/sql/{$match[2]}.php");
			}

			$definition = include $file;
			self::$files[$file] = self::checkDefinition($name, $definition);
		}

		return self::$files[$file];
	}

	/**
	 * The problems of a definition, for tools/check_sql.php: a list of
	 * texts, empty when it's right.
	 */
	public static function problems($name, $definition) {
		try {
			self::checkDefinition($name, $definition);
		} catch (OrmException $e) {
			return array($e->getMessage());
		}

		return array();
	}

	// ------------------------------------------------------------------ internals

	private static function checkDefinition($name, $definition) {
		if (!is_array($definition)) {
			throw new OrmException("Named query $name: the file returns an array");
		}

		foreach (array_keys($definition) as $key) {
			if (!in_array($key, array_merge(array('table', 'params'), OrmDialect::names()), true)) {
				throw new OrmException("Named query $name: unknown key '$key' (table, params, " . implode(', ', OrmDialect::names()) . ")");
			}
		}

		if (!isset($definition['table']) || !is_string($definition['table']) || $definition['table'] === '') {
			throw new OrmException("Named query $name: 'table' is the registered table whose connection runs it");
		}

		$params = isset($definition['params']) ? $definition['params'] : array();

		if (!is_array($params)) {
			throw new OrmException("Named query $name: 'params' is name => type");
		}

		foreach ($params as $param => $type) {
			if (!is_string($param) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $param)) {
				throw new OrmException("Named query $name: parameter name not allowed: $param");
			}

			if (!is_string($type) || !defined('KPDO::TYPE_' . strtoupper(preg_replace('/\[\]$/', '', $type)))) {
				throw new OrmException("Named query $name: :$param has no KPDO type (INTEGER, DECIMAL, VARCHAR, DATE...)");
			}
		}

		$texts = 0;

		foreach (OrmDialect::names() as $dialect) {
			if (!isset($definition[$dialect])) {
				continue;
			}

			if (!is_string($definition[$dialect]) || trim($definition[$dialect]) === '') {
				throw new OrmException("Named query $name: the $dialect text is empty");
			}

			$used = array();

			try {
				$parts = self::split($definition[$dialect]);
			} catch (OrmException $e) {
				throw new OrmException("Named query $name ($dialect): " . preg_replace('/^Named query: /', '', $e->getMessage()));
			}

			foreach ($parts as $part) {
				if ($part[0] === 'param') {
					$used[$part[1]] = true;
				}
			}

			foreach (array_keys($used) as $param) {
				if (!array_key_exists($param, $params)) {
					throw new OrmException("Named query $name ($dialect): :$param isn't declared in 'params'");
				}
			}

			foreach (array_keys($params) as $param) {
				if (!isset($used[$param])) {
					throw new OrmException("Named query $name ($dialect): :$param is declared but not used");
				}
			}

			$texts++;
		}

		if (!$texts) {
			throw new OrmException("Named query $name: no text for any dialect (" . implode(', ', OrmDialect::names()) . ")");
		}

		$definition['params'] = $params;

		return $definition;
	}

	/**
	 * The text in pieces: array('sql', text), array('param', name),
	 * array('table', registered name). Quoted texts and names are left
	 * as they are; a -- or /* comment is refused (it could hide a :name).
	 */
	private static function split($sql) {
		$parts = array();
		$plain = '';
		$length = strlen($sql);

		for ($i = 0; $i < $length; $i++) {
			$char = $sql[$i];

			if ($char === "'" || $char === '"' || $char === '`') {
				$end = $i + 1;

				while ($end < $length) {
					if ($sql[$end] === $char) {
						if ($end + 1 < $length && $sql[$end + 1] === $char) {
							$end += 2;
							continue;
						}

						break;
					}

					if ($sql[$end] === '\\' && $char === "'") {
						$end++;
					}

					$end++;
				}

				if ($end >= $length) {
					throw new OrmException("Named query: a quote not closed");
				}

				$plain .= substr($sql, $i, $end - $i + 1);
				$i = $end;
				continue;
			}

			// # is a comment on MySQL, a letter of a name on IBM i (MR#F)
			if (($char === '-' && substr($sql, $i, 2) === '--') || ($char === '/' && substr($sql, $i, 2) === '/*') || ($char === '#' && ($i === 0 || !preg_match('/[A-Za-z0-9_$#@]/', $sql[$i - 1])))) {
				throw new OrmException("Named query: no comments in the SQL (-- /* #)");
			}

			if ($char === ':' && preg_match('/\G:([A-Za-z_][A-Za-z0-9_]*)/', $sql, $match, 0, $i) && ($i === 0 || $sql[$i - 1] !== ':')) {
				$parts[] = array('sql', $plain);
				$parts[] = array('param', $match[1]);
				$plain = '';
				$i += strlen($match[0]) - 1;
				continue;
			}

			if ($char === '{' && preg_match('/\G\{\{((?:[A-Za-z0-9_$#@]|\{tenant\})+)\}\}/', $sql, $match, 0, $i)) {
				$parts[] = array('sql', $plain);
				$parts[] = array('table', $match[1]);
				$plain = '';
				$i += strlen($match[0]) - 1;
				continue;
			}

			$plain .= $char;
		}

		$parts[] = array('sql', $plain);

		return $parts;
	}

	private function build() {
		$definition = $this->definition;
		$main = $this->orm->schemaOf($definition['table']);
		$dialect = $this->orm->dialect($main);

		if (!isset($definition[$dialect->getName()])) {
			throw new OrmException("Named query {$this->name}: no text for " . $dialect->getName() . " (the dialect of {$main->getName()})");
		}

		foreach (array_keys($this->params) as $param) {
			if (!array_key_exists($param, $definition['params'])) {
				throw new OrmException("Named query {$this->name}: no parameter :$param");
			}
		}

		$compiler = new OrmCompiler($dialect, $main);
		$sql = '';

		foreach (self::split($definition[$dialect->getName()]) as $part) {
			switch ($part[0]) {
				case 'sql':
					$sql .= $part[1];
					break;

				case 'table':
					$sql .= $compiler->tableSql($this->orm->schemaOf($part[1]));
					break;

				case 'param':
					$sql .= $this->placeholder($compiler, $part[1], $definition['params'][$part[1]]);
					break;
			}
		}

		$verb = strtoupper(preg_match('/^\s*\(*\s*([A-Za-z]+)/', $sql, $match) ? $match[1] : '');

		if ($main->isReadOnly() && $verb !== 'SELECT' && $verb !== 'WITH') {
			throw new OrmException("Named query {$this->name}: {$main->getName()} is read-only");
		}

		return array('sql' => $sql, 'compiler' => $compiler, 'main' => $main);
	}

	private function placeholder(OrmCompiler $compiler, $param, $type) {
		if (!array_key_exists($param, $this->params)) {
			throw new OrmException("Named query {$this->name}: a value for :$param is needed");
		}

		$value = $this->params[$param];
		$list = substr($type, -2) === '[]';
		$type = constant('KPDO::TYPE_' . strtoupper($list ? substr($type, 0, -2) : $type));

		if (!$list) {
			if ($value !== null && !is_scalar($value)) {
				throw new OrmException("Named query {$this->name}: :$param takes a scalar or null");
			}

			return $value === null ? 'NULL' : $compiler->bind($value, $type);
		}

		if (!is_array($value) || !$value) {
			throw new OrmException("Named query {$this->name}: :$param takes a list that isn't empty");
		}

		$placeholders = array();

		foreach ($value as $item) {
			if (!is_scalar($item)) {
				throw new OrmException("Named query {$this->name}: :$param takes a list of scalars");
			}

			$placeholders[] = $compiler->bind($item, $type);
		}

		return implode(', ', $placeholders);
	}

	private function run() {
		$built = $this->build();
		$connection = $built['main']->getConnection();

		if (!$connection) {
			throw new OrmException("No connection for {$built['main']->getName()}");
		}

		$stmt = $connection->prepare($built['sql']);
		$params = $built['compiler']->getParams();

		// bindParam() keeps a reference: each value has its own slot
		foreach ($params as $i => $param) {
			$stmt->bindParam($param['name'], $params[$i]['value'], $param['type']);
		}

		$stmt->execute();

		return $stmt;
	}
}
?>
