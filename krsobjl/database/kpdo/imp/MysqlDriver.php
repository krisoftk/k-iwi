<?php

class MysqlDriver implements iDriverDB {
	
	private $driver;
	private $host;
	private $port; 
	
	private $username;
	private $password;
	
	private $database;
	
	private $link = NULL;
	
	private $errorCode;
	private $errorInfo;
	
	private $inTransaction = FALSE;
	
	private $driver_option;
	
	private $result;
	
	// set by KPDO::setSqlMode(); null keeps the server's sql_mode
	public static $sqlMode = null;
	
	public function __construct($driver, $host, $port, $username, $password, $database = NULL) {
		$this->driver = $driver;
		$this->host = $host;
		$this->port = $port;
		$this->username = $username;
		$this->password = $password;
		$this->database = $database;
		
		// Since PHP 8.1 mysqli throws mysqli_sql_exception on every error instead
		// of returning false: the "=== FALSE" checks of this driver would no longer
		// fire and every SQL error would become fatal instead of a KPDOException
		// the callers can handle. Back to the behaviour the driver is written for.
		mysqli_report(MYSQLI_REPORT_OFF);

		if ($port != '' && isset($port)) {
			$this->link =  new mysqli($host, $username, $password, $database, (int)$port);
		} else {
			$this->link =  new mysqli($host, $username, $password, $database);
		}
		
		if (mysqli_connect_error()) {
			// the mysqli object of a failed connection can no longer be
			// queried (PHP 8: "mysqli object is already closed"), which would
			// hide the real reason: the connect_* functions are used instead
			$this->errorCode = mysqli_connect_errno();
			$this->errorInfo = array(0, mysqli_connect_errno(), mysqli_connect_error());
			
			throw new KPDOException('Connect Error: ' . mysqli_connect_error(), mysqli_connect_errno());
		} else {
			if ($database != "") {
				$this->selectSchema($database);
			}
			
			// utf8mb4, not utf8: in MySQL "utf8" is the 3-byte form, which
			// can't carry emoji and other 4-byte characters (the query fails)
			$this->link->set_charset("utf8mb4");

			$this->safeSqlMode();
		}
	}

	// The bound values are escaped with backslashes (real_escape_string) and
	// quoted with single quotes: a server whose sql_mode has
	// NO_BACKSLASH_ESCAPES would read \' as a backslash followed by the end of
	// the string (SQL injection), one with ANSI_QUOTES would take the double
	// quotes of the queries for identifiers. Both are removed from this
	// connection only, the server's setting stays as it is. A sql_mode
	// configured with KPDO::setSqlMode() replaces the server's, with the same
	// two modes left out.
	private function safeSqlMode() {
		if (self::$sqlMode !== null) {
			$modes = array_filter(array_map('trim', explode(',', strtoupper(self::$sqlMode))), function ($mode) {
				return preg_match('/^[A-Z_]+$/', $mode);
			});
		} else {
			$result = $this->link->query("SELECT @@SESSION.sql_mode");

			if (!$result) {
				return;
			}

			$row = $result->fetch_row();
			$modes = array_filter(explode(',', (string) $row[0]));
		}

		$safe = array_diff($modes, array('NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES', 'ANSI'));

		if (self::$sqlMode !== null || count($safe) !== count($modes)) {
			$this->link->query("SET SESSION sql_mode = '" . $this->link->real_escape_string(implode(',', $safe)) . "'");
		}
	}
	
	public function disconnect() {
		if (!$this->link->close()) {
			$this->errorCode = $this->link->errno;
			$this->errorInfo = array($this->link->sqlstate, $this->errorCode, $this->link->error);
			
			throw new KPDOException('Connect Error: ' . mysqli_connect_error(), mysqli_connect_errno());
		}
		return TRUE;
	}
	
	public function errorCode() {
		return $this->errorCode;
	}
	
	public function errorInfo() {
		return $this->errorInfo;
	}
	
	public function exec($statement) {
		if ($this->link->query($statement) === FALSE) {
			$this->errorCode = $this->link->errno;
			$this->errorInfo = array($this->link->sqlstate, $this->errorCode, $this->link->error);
			
			throw new KPDOException('SQL Error: ' . $statement . "<br>" . $this->link->error, $this->link->errno);
		}
		
		return  $this->link->affected_rows;
	}
	
	public function query($statement) {
		if (($this->result = $this->link->query($statement)) === FALSE) {
			$this->errorCode = $this->link->errno;
			$this->errorInfo = array($this->link->sqlstate, $this->errorCode, $this->link->error);
			
			throw new KPDOException('SQL Error: ' . $statement . "<br>" . $this->link->error, $this->link->errno);
		}
		
		return new MysqlStatement($statement, $this->result, $this->link);
	}
	
	public function prepare($statement, $driver_options = array()) {
		$stmt = new MysqlStatement($statement, NULL, $this->link);
		$stmt->setDriverOption($driver_options);
		return $stmt;
	}
	
	public function beginTransaction() {
		if (!$this->link->autocommit(FALSE)) {
			$this->inTransaction = FALSE;
			
			$this->errorCode = $this->link->errno;
			$this->errorInfo = array($this->link->sqlstate, $this->errorCode, $this->link->error);
			
			throw new KPDOException("Transaction Error" . $this->link->error, $this->link->errno);
		}
		$this->inTransaction = TRUE;
		return TRUE;
	}
	
	public function commit() {
		if (!$this->link->commit()) {
			$this->errorCode = $this->link->errno;
			$this->errorInfo = array($this->link->sqlstate, $this->errorCode, $this->link->error);
			
			throw new KPDOException("Transaction Error" . $this->link->error, $this->link->errno);
		}
		$this->endTransaction();
		return TRUE;
	}
	
	public function rollBack() {
		if (!$this->link->rollback()) {
			$this->errorCode = $this->link->errno;
			$this->errorInfo = array($this->link->sqlstate, $this->errorCode, $this->link->error);
						
			$e = new KPDOException("Transaction Error" . $this->link->error, $this->link->errno);
			// the transaction is over anyway: back to autocommit before throwing
			$this->endTransaction();
			throw $e;
		}
		$this->endTransaction();
		return TRUE;
	}
	
	// After commit or rollback the connection goes back to autocommit, as
	// before beginTransaction(): otherwise every write made afterwards in the
	// same request stayed in an implicit transaction that nobody committed,
	// and was lost when the connection closed (e.g. the session saved in
	// krs_session at the end of the request).
	private function endTransaction() {
		$this->link->autocommit(TRUE);
		$this->inTransaction = FALSE;
	}
	
	public function inTransaction() {
		return $this->inTransaction;
	}
	
	public function lastInsertId($name = NULL) {
		$stmt = $this->query("SELECT LAST_INSERT_ID() AS \"ID\"");
		$row = $stmt->fetch(KPDO::FETCH_ASSOC);
		$id = $row['ID'];
		return $id;
	}
	
	public function getDriverOption() {
		return $this->driver_option;
	}
	
	public function setDriverOption($driver_option) {
		$this->driver_option = $driver_option;
	}
	
	public function createTable($name, $fields, $drop = FALSE, $driver_options = array()) {
		$query = "";
		
		$pk = array();
		$uq = array();
		$index = array();
		
		$uq_group = "";
		$index_group = "";
		
		if ($drop) {
			$query = "DROP TABLE IF EXISTS $name;";
		}
		$query .= "CREATE TABLE IF NOT EXISTS $name (";
		foreach ($fields as $field) {
		    $query .= '`' . $field[0] . '`';
			switch ($field[1][0]) {
				case KPDO::TYPE_VARCHAR:
					$query .= " VARCHAR(" . $field[1][1] . ") ";
					break;
				case KPDO::TYPE_INTEGER:
					$query .= " INTEGER ";
					break;
				case KPDO::TYPE_BIGINT:
					$query .= " BIGINT ";
					break;
				case KPDO::TYPE_BLOB:
					$query .= " BLOB ";
					break;
				case KPDO::TYPE_CHAR:
					$query .= " CHAR(" . $field[1][1] . ") ";
					break;
				case KPDO::TYPE_CLOB:
					$query .= " TEXT ";
					break;
				case KPDO::TYPE_DATE:
					$query .= " DATE ";
					break;
				case KPDO::TYPE_DECIMAL:
					$query .= " DECIMAL(" . $field[1][1] . "," . $field[1][2] . ") ";
					break;
				case KPDO::TYPE_DOUBLE:
					$query .= " DOUBLE ";
					break;
				case KPDO::TYPE_FLOAT:
					$query .= " FLOAT ";
					break;
				case KPDO::TYPE_REAL:
					$query .= " REAL ";
					break;
				case KPDO::TYPE_SMALLINT:
					$query .= " SMALLINT ";
					break;
				case KPDO::TYPE_TIME:
					$query .= " TIME ";
					break;
				case KPDO::TYPE_TIMESTAMP:
					$query .= " TIMESTAMP ";
					break;
				case KPDO::TYPE_DATETIME:
					$query .= " DATETIME ";
					break;
				case KPDO::TYPE_BOOLEAN:
					$query .= " BOOLEAN ";
					break;
				case KPDO::TYPE_TEXT:
					$query .= " TEXT ";
					break;
				default: {
					$this->errorCode = $this->link->errno;
					$this->errorInfo = array($this->link->sqlstate, $this->errorCode, $this->link->error);
						
					throw new KPDOException("SQL Error: Tipo " . $field[1][0] . "non definito.");
				}
				break;
			}

			if (isset($field[2])) {
				if (($field[2] & KPDO::NOT_NULL) == KPDO::NOT_NULL) {
					$query .= " NOT NULL ";
				} 
				if (($field[2] & KPDO::AUTO_INCREMENT) == KPDO::AUTO_INCREMENT) {
					$query .= " AUTO_INCREMENT ";
				}
				if (($field[2] & KPDO::PRIMARY_KEY) == KPDO::PRIMARY_KEY) {
					$pk[] = $field[0];
				}
				if (($field[2] & KPDO::UNIQUE) == KPDO::UNIQUE) {
					$uq[] = $field[0];
					$uq_group .= $field[0]."_";
				}
				if (($field[2] & KPDO::INDEX) == KPDO::INDEX) {
					$index[] = $field[0];
					$index_group .= $field[0]."_";
				}
			}

			// DEFAULT, if the field gives one (see KPDO::defaultClause())
			$link = $this->link;
			$query .= KPDO::defaultClause($field, function ($text) use ($link) {
				return "'" . $link->real_escape_string($text) . "'";
			});
			
			$query .= ",";
		}
		
		if(isset($pk) && (count($pk) > 0)) {
			$query .= "PRIMARY KEY( ";
			foreach ($pk as $field) {
			    $query .= '`' . $field . "`,";
			}
			
			$query = substr($query, 0, -1);
			
			$query .= "),";
		}
		if(isset($uq) && (count($uq) > 0)) {
			$query .= "UNIQUE KEY $uq_group ( ";
			foreach ($uq as $field) {
			    $query .= '`' . $field . "`,";
			}
			
			$query = substr($query, 0, -1);
			
			$query .= "),";
		} 
		if(isset($index) && (count($index) > 0)) {
			$query .= "INDEX $index_group ( ";
			foreach ($index as $field) {
			    $query .= '`' . $field . "`,";
			}
				
			$query = substr($query, 0, -1);
				
			$query .= "),";
		}
		
		$query = substr($query, 0, -1);
		
		// the tables made by K-iwi hold any character, whatever the
		// database's default charset
		$query .= ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
		
		return $this->exec($query);
	}
	
	public function createSchema($schema, $drop = FALSE) {
		$this->beginTransaction();
		try {
			if ($drop) {	
				$this->exec("DROP SCHEMA IF EXISTS $schema");
			}
			$this->exec("CREATE SCHEMA IF NOT EXISTS $schema");
		} catch (KPDOException $e) {
				 $this->rollBack();
				 return FALSE;
		}
		
		return $this->commit();
	}
	
	public function selectSchema($schema) {
		if (!$this->link->select_db($schema)) {
			$this->errorCode = $this->link->errno;
			$this->errorInfo = array($this->link->sqlstate, $this->errorCode, $this->link->error);
			
			throw new KPDOException("SQL Error: Impossibile selezionare il database " . $schema . ".<br>" . $this->link->error, $this->link->errno);
		}
		$this->database = $schema;
	}
	
	public function deleteTable($name) {
		$this->exec("DROP TABLE IF EXISTS $name;");
	}
	
	public function describeTable($name) {
		$stmt = $this->query("DESCRIBE " . $name);
		
		$fields = array();
		while ($result = $stmt->fetch()) {
			$fields[] = array('field' => $result['Field'], 'type' => $result['Type'], 'is_null' => $result['Null'], 'key' => $result['Key'], 'default_value' => ($result['Default'])? $result['Default'] : '', 'extra' => $result['Extra'],
				// the default as the server reports it: null when the column has none
				// (default_value above turns null, '' and '0' all into '')
				'default' => $result['Default']);
		}
		
		return $fields;
	}

	public function quoteIdentifier($name) {
		return '`' . str_replace('`', '``', (string) $name) . '`';
	}
}
?>
