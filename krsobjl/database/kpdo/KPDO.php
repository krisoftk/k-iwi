<?php
class KPDO implements iKPDO {
	
	private $driver;
	
	// sql_mode of the MySQL connections opened from now on, e.g. from the
	// database.sql_mode setting, e.g. "NO_ENGINE_SUBSTITUTION" to turn off the
	// strict mode for applications written for servers without it; null or ""
	// keep the server's. NO_BACKSLASH_ESCAPES and ANSI_QUOTES are always left out.
	public static function setSqlMode($mode) {
		MysqlDriver::$sqlMode = trim((string) $mode) === '' ? null : (string) $mode;
	}
	
	public function __construct($driver, $host, $port, $username, $password, $database = NULL) {
		switch (strtolower($driver)) {
			case "mysql":
				$this->driver = new MysqlDriver($driver, $host, $port, $username, $password, $database);
			break;
			case "odbc":
				$this->driver = new ODBCDriver($driver, $host, $port, $username, $password, $database);
			break;
			default:
				throw new KPDOException("Driver Error: Il driver \"$driver\" specificato non è installato");
			break;
		}
	}
	
	/**
	 * Tries a connection: '' if it opens, otherwise the reason. Nothing is
	 * run on it; the warnings of a failed attempt don't reach the log (the
	 * reason is in the message).
	 */
	public static function testConnection($driver, $host, $port, $username, $password, $database = NULL) {
		set_error_handler(function () {
			return true;
		});

		try {
			$db = new KPDO($driver, $host, $port, $username, $password, $database);
			$db->disconnect();

			$error = '';
		} catch (Throwable $e) {
			$error = $e->getMessage();
		}

		restore_error_handler();

		return $error;
	}

	public function beginTransaction() {
		return $this->driver->beginTransaction();
	}
	
	public function commit() {
		return $this->driver->commit();
	}
	
	public function disconnect() {
		return $this->driver->disconnect();
	}
	
	public function errorCode() {
		return $this->driver->errorCode();
	}
	
	public function errorInfo() {
		return $this->driver->errorInfo();
	}
	
	public function exec($statement) {
		self::guard('exec');
		return $this->driver->exec($statement);
	}
	
	public function getDriverOption() {
		return $this->driver->getDriverOption();
	}
	
	public function inTransaction() {
		return $this->driver->inTransaction();
	}
	
	public function lastInsertId($name = NULL) {
		return $this->driver->lastInsertId($name);
	}
	
	public function prepare($statement, $driver_options = array()) {
		self::guard('prepare');
		return $this->driver->prepare($statement, $driver_options);
	}
	
	public function query($statement) {
		self::guard('query');
		return $this->driver->query($statement);
	}
	
	public function rollBack() {
		return $this->driver->rollBack();
	}
	
	public function setDriverOption($driver_option) {
		$this->driver->setDriverOption($driver_option);
	}
	
	/**
	 * Creates a table. $fields: one array per column,
	 *
	 *   array(name, array(KPDO type, length[, scale]), attributes[, default])
	 *
	 * attributes: KPDO::NOT_NULL | PRIMARY_KEY | UNIQUE | INDEX | AUTO_INCREMENT;
	 * default: see defaultClause() (no 4th element = no DEFAULT).
	 */
	public function createTable($name, $fields, $drop = FALSE, $driver_options = array()) {
		self::guard('createTable');
		$this->driver->createTable($name, $fields, $drop, $driver_options);
	} 

	/**
	 * The DEFAULT clause of a column of createTable(), '' when the field gives
	 * no default (no 4th element). The default is a PHP value:
	 *
	 * - null: DEFAULT NULL, only for a column that can be null;
	 * - for the numeric types (and BOOLEAN) a number, a numeric string or a
	 *   bool, written as a number;
	 * - 'CURRENT_TIMESTAMP' for TIMESTAMP and DATETIME columns: the time of
	 *   the insert;
	 * - anything else: text, made into an SQL string by the driver's $quote.
	 *
	 * Ignored on an auto-increment column (the database fills it). A default
	 * the column can't have throws KPDOException: the table isn't created
	 * with a different one.
	 */
	public static function defaultClause($field, $quote) {
		if (!is_array($field) || !array_key_exists(3, $field)) {
			return '';
		}

		$name = (string) $field[0];
		$type = is_array($field[1]) ? $field[1][0] : $field[1];
		$attributes = isset($field[2]) ? (int) $field[2] : 0;
		$value = $field[3];

		if (($attributes & self::AUTO_INCREMENT) == self::AUTO_INCREMENT) {
			return '';
		}

		if ($value === null) {
			if (($attributes & self::NOT_NULL) == self::NOT_NULL) {
				throw new KPDOException("Default NULL for the NOT NULL column $name");
			}

			return ' DEFAULT NULL ';
		}

		if (!is_scalar($value)) {
			throw new KPDOException("Default of $name: not a scalar value");
		}

		$numeric = array(self::TYPE_SMALLINT, self::TYPE_INTEGER, self::TYPE_BIGINT, self::TYPE_DECIMAL, self::TYPE_DOUBLE, self::TYPE_FLOAT, self::TYPE_REAL, self::TYPE_BOOLEAN);

		if (in_array($type, $numeric, true)) {
			if (is_bool($value)) {
				return ' DEFAULT ' . ($value ? '1' : '0') . ' ';
			}

			$number = trim((string) $value);

			// as written in SQL: nothing but a number gets into the statement
			if (!preg_match('/^[+-]?([0-9]+(\.[0-9]*)?|\.[0-9]+)([eE][+-]?[0-9]+)?$/', $number)) {
				throw new KPDOException("Default of $name: not a number: $number");
			}

			return ' DEFAULT ' . $number . ' ';
		}

		if (($type === self::TYPE_TIMESTAMP || $type === self::TYPE_DATETIME) && strtoupper(trim((string) $value)) === 'CURRENT_TIMESTAMP') {
			return ' DEFAULT CURRENT_TIMESTAMP ';
		}

		return ' DEFAULT ' . call_user_func($quote, is_bool($value) ? ($value ? '1' : '0') : (string) $value) . ' ';
	}
	
	public function createSchema($schema, $drop = FALSE) {
		self::guard('createSchema');
		$this->driver->createSchema($schema, $drop);
	}
	
	public function selectSchema($schema) {
		$this->driver->selectSchema($schema);
	}
	
	public function deleteTable($name) {
		self::guard('deleteTable');
		$this->driver->deleteTable($name);
	}
	
	public function describeTable($name) {
		return $this->driver->describeTable($name);
	}

	public function quoteIdentifier($name) {
		return $this->driver->quoteIdentifier($name);
	}

	// the SQL policy of the module that called (see SqlGuard): the frame
	// above the public method of KPDO
	private static function guard($what) {
		$trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);

		if (isset($trace[1]['file'])) {
			SqlGuard::check($what, $trace[1]['file'], isset($trace[1]['line']) ? $trace[1]['line'] : 0);
		}
	}
}
