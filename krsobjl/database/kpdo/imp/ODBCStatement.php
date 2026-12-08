<?php
class ODBCStatement implements iStatement {
//
//ODBC table select syntax:
//      Power IBM   : LIBRARY.TABLE (ex: QGPL.TABLE). In the ODBC.ini config leave blank database option
//      Mssql       : TABLE (ex: table). In the ODBC.ini config set database option to the database name
//
	private $queryString;
	private $queryStringCount;
	private $result;
	private $link;
	
	private $bindColumn = array();
	private $bindParam = array();
	private $bindTable = array();
	
	private $errorCode;
	private $errorInfo;
	
	private $driver_options;
	
	private $fetch_style = KPDO::FETCH_ASSOC;
	private $fetchAll_style = KPDO::FETCH_ASSOC;
	
	private $num_row;

	// limit(): rows to skip, at most how many to give (null: all); while
	// reading: rows still to skip, rows given so far
	private $offset = 0;
	private $max = null;
	private $skip = 0;
	private $given = 0;
	
	function __construct($queryString, $result = NULL, $link = NULL) {
		$this->queryString = $queryString;
		$this->result = $result;
		$this->link = $link;
	}
	
	function getDriverOption() {
		return $this->driver_options;
	}
	
	function setDriverOption($driver_options) {
		$this->driver_options = $driver_options;
	}
	
	function fetch($fetch_style = NULL) {
		if (!isset($fetch_style)) {
			 $fetch_style = $this->fetch_style;
		}
		
		switch ($fetch_style) {
			case KPDO::FETCH_NUM:
				$row = $this->nextRow(PDO::FETCH_NUM);
			break;
			case KPDO::FETCH_ASSOC:
				$row = $this->nextRow(PDO::FETCH_ASSOC);
			break;
			case KPDO::FETCH_BOTH:
				$row = $this->nextRow(PDO::FETCH_BOTH);
			break;
			case KPDO::FETCH_OBJECT:
				$row = $this->nextRow(PDO::FETCH_OBJ);
			break;
			default:
				throw new KPDOException("Fetch style non corretto");
			break;
		}
		
		if($row) {
			foreach ($this->bindColumn as $column => $bind) {
				if(isset($row[$column])) {
					$bind[1] = $row[$column];
				} else {
					throw new KPDOException("Bind Error: Colonna $column non esiste");
				}
			}
		}
		
		return $row;
	}
	
	function fetchAll($fetch_style = NULL) {
		if (!isset($fetch_style)) {
			$fetch_style = $this->fetchAll_style;
		}
		
		$rows = array();
		$style = false;
		
		switch ($fetch_style) {
			case KPDO::FETCH_NUM:
				$style = PDO::FETCH_NUM;
				break;
			case KPDO::FETCH_ASSOC:
				$style = PDO::FETCH_ASSOC;
				break;
			case KPDO::FETCH_BOTH:
				$style = PDO::FETCH_BOTH;
				break;
			default:
				throw new KPDOException("Fetch style non corretto");
				break;
		}
		
		if ($style) {
			while ($row = $this->nextRow($style)) {
				$rows[] = $row;
			}
		}
		
		return $rows;
	}
	
	function bindColumn($column, &$param) {
		$temp = array();
		$temp[1] =& $param;
		$this->bindColumn[$column] = $temp;
	}
	
	function bindParam($parameter, &$variable, $data_type) {
		$temp = array();
		$temp["param"] = $parameter;
		$temp["value"] =& $variable;
		$temp["type"] = $data_type;
		$this->bindParam[$parameter] = $temp;
	}
	
	function bindTable($parameter, $variable, $as = NULL) {
		$temp = array();
		$temp["param"] = $parameter;
		$temp["value"] = preg_split('/[.]/', $variable);
		$temp["as"] = $as;
		$this->bindTable[$parameter] = $temp;
	}
	
	function errorCode() {
		return $this->errorCode;
	}
	
	function errorInfo() {
		return $this->errorInfo;
	}
	
	function execute($input_parameters = NULL, $debug = false) {
		$query = $this->queryString;
		
		uasort($this->bindTable, function($a, $b) {
			return strlen($b["param"]) - strlen($a["param"]);
		});
		
		foreach ($this->bindTable as $table) {
			$param = $table["param"];
			if(substr($param, 0, 2) != "t:") {
				$param = "t:".$param;
			}
	
			$database = '';
			$tabella = '';
			$db_tb = '';
	
			if (count($table["value"]) == 2) {
				$database = $table["value"][0];
				$tabella = $table["value"][1];
				$db_tb = $database . ".\"" . $tabella . "\"";
			} else {
				$tabella = $table["value"][0];
				$db_tb = "\"" . $tabella . "\"";
			}
			
			if (!is_null($table["as"])) {
				$value = $db_tb . " AS " . $table["as"];
			} else {
				$value = $db_tb;
			}
				
			$query = str_replace($param, $value, $query, $count);
	
			if ($count == 0) {
				throw new KPDOException("Bind Error: Paramentro $param non presente");
			}
				
			$pos = stripos($query, "insert");
			if ($pos !== FALSE && $pos == 0) {
				$this->driver_options['table'] = $tabella;
				$pdo = $this->driver_options['pdo'];
				$pdo->setDriverOption($this->driver_options);
			}
		}
			
		$values = array();

		foreach ($this->bindParam as $parameter) {
			$param = $parameter["param"];
			if(substr($param, 0, 1) != ":") {
				$param = ":".$param;
			}

			switch ($parameter["type"]) {
				// Standard SQL string literal: the quote is doubled. Backslashes
				// escape nothing there, so addslashes() (used before for times and
				// timestamps) left the quote open.
				case KPDO::TYPE_VARCHAR:
				case KPDO::TYPE_CHAR:
				case KPDO::TYPE_TEXT:
				case KPDO::TYPE_DATE:
				case KPDO::TYPE_DATETIME:
				case KPDO::TYPE_TIME:
				case KPDO::TYPE_TIMESTAMP:
					$value = "'" . str_replace("'", "''", (string) $parameter["value"]) . "'";
				break;
				default:
					$value = $this->numericLiteral($param, $parameter["value"]);
				break;
			}
	
			$values[$param] = $value;
		}

		$query = $this->replaceParams($query, $values);
		
		if ($debug) {
			trigger_error($query);
		}
		
		$this->result = $this->link->query($query);
		$this->queryStringCount = $query;
		$this->skip = $this->offset;
		$this->given = 0;
		if($this->result === FALSE){
			$this->errorCode = $this->link->errorCode();
			$this->errorInfo = $this->link->errorInfo();		
 			throw new KPDOException('SQL Error: ' . $query. 'Error Code: '. print_r($this->errorCode,true). 'Error Info: '.print_r($this->errorInfo,true));
		}
		
		return TRUE;
	}
	
	function columnCount() {
		return $this->result->columnCount();
	}
	
	function rowCount() {
		$pos = stripos($this->queryStringCount, "select");
		if ($pos !== FALSE && $pos == 0) {
			$query = 'SELECT COUNT(*) AS "cnt" FROM (' . $this->queryStringCount . ') AS "temp"';
			$result = $this->link->query($query);
		
			$r = $result->fetch(PDO::FETCH_ASSOC);
			return $r['cnt'];
		} else {
			return $this->result->rowCount();
		}
	}
	
	/**
	 * From the $n-th row (0 = the first), at most $m rows. Not written into
	 * the query, whose syntax differs from database to database (and on DB2
	 * for IBM i from version to version): the first $n rows are read and
	 * dropped, and the reading stops after $m. Call it before execute().
	 * The ORM pages in the query itself (see OrmDialect).
	 */
	function limit($n, $m) {
		$this->offset = max(0, (int) $n);
		$this->max = max(0, (int) $m);
	}

	// the next row within limit(), false when there are no more
	private function nextRow($style) {
		if ($this->max !== null && $this->given >= $this->max) {
			return false;
		}

		while ($this->skip > 0) {
			$this->skip--;

			if ($this->result->fetch(PDO::FETCH_NUM) === false) {
				$this->skip = 0;

				return false;
			}
		}

		$row = $this->result->fetch($style);

		if ($row !== false) {
			$this->given++;
		}

		return $row;
	}

	// Replaces all the parameters in a single pass over the original query.
	// Replacing them one at a time, a value containing the name of another
	// parameter (e.g. the text ":id") was replaced in turn, breaking the
	// quotes. The alternation is sorted by the longest name, so ":id_user"
	// isn't taken for ":id".
	private function replaceParams($query, $values) {
		if (!$values) {
			return $query;
		}

		$names = array_keys($values);

		usort($names, function ($a, $b) {
			return strlen($b) - strlen($a);
		});

		$pattern = '/' . implode('|', array_map(function ($name) {
			return preg_quote($name, '/');
		}, $names)) . '/';

		$found = array();

		$query = preg_replace_callback($pattern, function ($match) use ($values, &$found) {
			$found[$match[0]] = true;

			return $values[$match[0]];
		}, $query);

		foreach ($names as $name) {
			if (!isset($found[$name])) {
				throw new KPDOException("Bind Error: Paramentro $name non presente");
			}
		}

		return $query;
	}

	// Value for a numeric (or anyway non-text) parameter: it goes into the
	// query without quotes, so it must really be a number. null or an empty
	// string become NULL (they used to produce an invalid query); anything
	// else is rejected instead of being put raw into the query (SQL injection).
	private function numericLiteral($param, $value) {
		if (is_bool($value)) {
			return $value ? '1' : '0';
		}

		if ($value === null || (is_string($value) && trim($value) === '')) {
			return 'NULL';
		}

		if (is_int($value) || is_float($value) || (is_string($value) && is_numeric(trim($value)))) {
			return trim((string) $value);
		}

		throw new KPDOException("Bind Error: valore non numerico per il parametro $param");
	}
}