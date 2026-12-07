<?php
/**
 * A column of a table known to the framework (see SchemaRepository): its
 * structure as the database reports it, and the metadata of krs_fields
 * when the table has them (the framework's own tables do; the tables
 * registered with Admin > Tools > Import Tables usually don't).
 *
 * getType() is a KPDO type (KPDO::TYPE_VARCHAR, KPDO::TYPE_INTEGER...),
 * usable as it is in bindParam().
 *
 * validate() checks a value against the column (type, length, range, null)
 * and against the rules of its type (krs_types.BASE_VALIDATION) and its own
 * (krs_fields.VALIDATION, winning over a type rule of the same name),
 * separated by "|":
 *
 *   required             a value that isn't empty (spaces don't count)
 *   email, url           an e-mail address, an http(s) URL
 *   integer, numeric     a whole number, any number
 *   date, datetime, time YYYY-MM-DD, YYYY-MM-DD HH:MM[:SS], HH:MM[:SS]
 *   min:N, max:N         numeric value at least/at most N
 *   minlength:N, maxlength:N   at least/at most N characters
 *   in:a,b,c             one of the values listed
 *
 * e.g. "required|email|maxlength:100". An empty value ('' or null) passes
 * every rule but required: whether it's allowed is up to required and to the
 * column.
 */
final class FieldSchema {
	private $name;
	private $type;
	private $dbType;
	private $length;
	private $scale;
	private $unsigned;
	private $nullable;
	private $primaryKey;
	private $unique;
	private $index;
	private $autoIncrement;
	private $default;
	private $metadata;
	private $position;
	private $reference;
	private $rules;
	private $typeRules;

	/**
	 * $data: name, type (KPDO type), db_type, length, scale, unsigned,
	 * nullable, primary_key, unique, index, auto_increment, default (null =
	 * none), metadata (row of krs_fields + krs_types, or null), position,
	 * type_rules (rules of its krs_types row, as parseRules() returns them).
	 */
	public function __construct(array $data) {
		$this->name          = (string) $data['name'];
		$this->type          = (string) $data['type'];
		$this->dbType        = isset($data['db_type']) ? (string) $data['db_type'] : '';
		$this->length        = isset($data['length']) ? $data['length'] : null;
		$this->scale         = isset($data['scale']) ? $data['scale'] : null;
		$this->unsigned      = !empty($data['unsigned']);
		$this->nullable      = !empty($data['nullable']);
		$this->primaryKey    = !empty($data['primary_key']);
		$this->unique        = !empty($data['unique']);
		$this->index         = !empty($data['index']);
		$this->autoIncrement = !empty($data['auto_increment']);
		$this->default       = array_key_exists('default', $data) ? $data['default'] : null;
		$this->metadata      = isset($data['metadata']) ? $data['metadata'] : null;
		$this->position      = isset($data['position']) ? (int) $data['position'] : 0;

		$meta = $this->metadata ? $this->metadata : array();

		$refTable = isset($meta['REF_TABLE']) ? trim((string) $meta['REF_TABLE']) : '';
		$this->reference = $refTable === '' ? null : array('table' => $refTable, 'field' => isset($meta['REF_FIELD']) ? trim((string) $meta['REF_FIELD']) : '');

		// rules written by hand in the database: the unknown ones are ignored
		$this->typeRules = isset($data['type_rules']) && is_array($data['type_rules']) ? $data['type_rules'] : array();
		$this->rules = array_merge($this->typeRules, self::parseRules(isset($meta['VALIDATION']) ? (string) $meta['VALIDATION'] : '', false));
	}

	public function getName() {
		return $this->name;
	}

	// KPDO type (KPDO::TYPE_*), for bindParam()
	public function getType() {
		return $this->type;
	}

	// the type as the database names it (e.g. "varchar(45)", "int(11) unsigned"),
	// '' when only the metadata of krs_fields are known
	public function getDbType() {
		return $this->dbType;
	}

	// characters (text) or digits (numbers), null if not declared
	public function getLength() {
		return $this->length;
	}

	// decimal digits (DECIMAL), null if not declared
	public function getScale() {
		return $this->scale;
	}

	public function isUnsigned() {
		return $this->unsigned;
	}

	public function isNullable() {
		return $this->nullable;
	}

	public function isPrimaryKey() {
		return $this->primaryKey;
	}

	public function isUnique() {
		return $this->unique;
	}

	public function isIndex() {
		return $this->index;
	}

	public function isAutoIncrement() {
		return $this->autoIncrement;
	}

	public function hasDefault() {
		return $this->default !== null;
	}

	// the default value as text, null if the column has none
	public function getDefault() {
		return $this->default;
	}

	public function isNumeric() {
		return in_array($this->type, array(KPDO::TYPE_SMALLINT, KPDO::TYPE_INTEGER, KPDO::TYPE_BIGINT, KPDO::TYPE_DECIMAL, KPDO::TYPE_REAL, KPDO::TYPE_FLOAT, KPDO::TYPE_DOUBLE, KPDO::TYPE_BOOLEAN), true);
	}

	public function isText() {
		return in_array($this->type, array(KPDO::TYPE_CHAR, KPDO::TYPE_VARCHAR, KPDO::TYPE_TEXT, KPDO::TYPE_CLOB), true);
	}

	public function isDate() {
		return in_array($this->type, array(KPDO::TYPE_DATE, KPDO::TYPE_TIME, KPDO::TYPE_DATETIME, KPDO::TYPE_TIMESTAMP), true);
	}

	// a value must be given on insert: not null, no default, not filled by the database
	public function isRequired() {
		return !$this->nullable && $this->default === null && !$this->autoIncrement;
	}

	public function hasMetadata() {
		return $this->metadata !== null;
	}

	// the row of krs_fields (with TYPE_NAME and TYPE_PARAM of krs_types), or null
	public function getMetadata() {
		return $this->metadata;
	}

	// 1-based position of the column in the table
	public function getPosition() {
		return $this->position;
	}

	// array('table' => ..., 'field' => ... ('' = its primary key)) of the
	// column this one refers to (metadata REF_TABLE/REF_FIELD), null if none
	public function getReference() {
		return $this->reference;
	}

	// the validation rules, of its type and its own: rule => parameter (null if none)
	public function getRules() {
		return $this->rules;
	}

	// the rules that come from its type (krs_types.BASE_VALIDATION)
	public function getTypeRules() {
		return $this->typeRules;
	}

	public function hasRule($rule) {
		return array_key_exists($rule, $this->rules);
	}

	// the values an ENUM/SET column allows, null for any other column
	public function getAllowedValues() {
		if (!preg_match("/^(enum|set)\\s*\\((.*)\\)/is", $this->dbType, $match)) {
			return null;
		}

		preg_match_all("/'((?:[^']|'')*)'/", $match[2], $values);

		return str_replace("''", "'", $values[1]);
	}

	/**
	 * Checks a value against the column and its rules. null is the SQL NULL:
	 * an error ('required') if the column isn't nullable, unless the database
	 * fills it (auto-increment).
	 *
	 * Returns null if the value is valid, otherwise the first error found as
	 * array('rule' => ..., 'param' => ...): a rule of the metadata, or one of
	 * the column: 'required', 'type' (not a scalar), 'integer', 'numeric',
	 * 'range' (param: array(min, max)), 'digits' (DECIMAL; param: array(integer
	 * digits, decimal digits)), 'maxlength', 'in' (ENUM, param: the values),
	 * 'date', 'datetime', 'time'.
	 */
	public function validate($value) {
		if ($value === null) {
			if ((!$this->nullable && !$this->autoIncrement) || $this->hasRule('required')) {
				return self::error('required');
			}

			return null;
		}

		if (is_bool($value)) {
			$value = $value ? '1' : '0';
		} elseif (is_int($value) || is_float($value)) {
			$value = (string) $value;
		} elseif (!is_string($value)) {
			return self::error('type');
		}

		if ($this->hasRule('required') && trim($value) === '') {
			return self::error('required');
		}

		$error = $this->validateColumn($value);

		if ($error || $value === '') {
			return $error;
		}

		return $this->validateRules($value);
	}

	/**
	 * "required|maxlength:45|in:a,b" -> array('required' => null, 'maxlength'
	 * => '45', 'in' => array('a', 'b')). With $strict (the default) an unknown
	 * rule or a bad parameter makes it return false; otherwise they're left out.
	 */
	public static function parseRules($text, $strict = true) {
		$rules = array();

		foreach (explode('|', (string) $text) as $part) {
			$part = trim($part);

			if ($part === '') {
				continue;
			}

			$colon = strpos($part, ':');
			$name = strtolower($colon === false ? $part : trim(substr($part, 0, $colon)));
			$param = $colon === false ? null : trim(substr($part, $colon + 1));

			switch ($name) {
				case 'required': case 'email': case 'url': case 'integer': case 'numeric': case 'date': case 'datetime': case 'time':
					$ok = $param === null;
					break;
				case 'min': case 'max':
					$ok = $param !== null && is_numeric($param);
					break;
				case 'minlength': case 'maxlength':
					$ok = $param !== null && ctype_digit($param);
					break;
				case 'in':
					$ok = $param !== null && $param !== '';

					if ($ok) {
						$param = array_map('trim', explode(',', $param));
					}
					break;
				default:
					$ok = false;
			}

			if ($ok) {
				$rules[$name] = $param;
			} elseif ($strict) {
				return false;
			}
		}

		return $rules;
	}

	// rules as parseRules() returns them -> "required|maxlength:45|in:a,b"
	public static function formatRules(array $rules) {
		$parts = array();

		foreach ($rules as $name => $param) {
			$parts[] = $name . ($param === null ? '' : ':' . (is_array($param) ? implode(',', $param) : $param));
		}

		return implode('|', $parts);
	}

	// ------------------------------------------------------------------ internals

	private static function error($rule, $param = null) {
		return array('rule' => $rule, 'param' => $param);
	}

	// the checks that come from the column itself
	private function validateColumn($value) {
		$base = strtolower(preg_replace('/[^a-z].*$/is', '', $this->dbType));

		switch ($this->type) {
			case KPDO::TYPE_SMALLINT: case KPDO::TYPE_INTEGER: case KPDO::TYPE_BIGINT: case KPDO::TYPE_BOOLEAN:
				if ($value === '' && $this->nullable) {
					return null;
				}

				if (!preg_match('/^[+-]?[0-9]+$/', $value)) {
					return self::error('integer');
				}

				$range = $this->integerRange($base);

				if (!self::digitsBetween($value, $range[0], $range[1])) {
					return self::error('range', $range);
				}
				return null;

			case KPDO::TYPE_DECIMAL:
				if ($value === '' && $this->nullable) {
					return null;
				}

				if (!preg_match('/^[+-]?([0-9]*)(?:\.([0-9]*))?$/', $value, $match) || ($match[1] === '' && (!isset($match[2]) || $match[2] === ''))) {
					return self::error('numeric');
				}

				if ($this->length !== null) {
					$scale = (int) $this->scale;
					$integer = ltrim($match[1], '0');
					$decimals = isset($match[2]) ? rtrim($match[2], '0') : '';

					if (strlen($integer) > $this->length - $scale || strlen($decimals) > $scale) {
						return self::error('digits', array($this->length - $scale, $scale));
					}
				}
				return null;

			case KPDO::TYPE_FLOAT: case KPDO::TYPE_DOUBLE: case KPDO::TYPE_REAL:
				if ($value === '' && $this->nullable) {
					return null;
				}

				return is_numeric($value) && is_finite((float) $value) ? null : self::error('numeric');

			case KPDO::TYPE_DATE:
				return ($value === '' && $this->nullable) || self::isDateValue($value) ? null : self::error('date');

			case KPDO::TYPE_DATETIME: case KPDO::TYPE_TIMESTAMP:
				return ($value === '' && $this->nullable) || self::isDateTimeValue($value) ? null : self::error('datetime');

			case KPDO::TYPE_TIME:
				return ($value === '' && $this->nullable) || preg_match('/^-?[0-9]{1,3}:[0-5][0-9](:[0-5][0-9])?$/', $value) ? null : self::error('time');
		}

		// text and binary
		$allowed = $this->getAllowedValues();

		if ($allowed !== null && $base === 'enum') {
			return ($value === '' && $this->nullable) || in_array($value, $allowed, true) ? null : self::error('in', $allowed);
		}

		if (in_array($base, array('binary', 'varbinary', 'tinyblob', 'blob', 'tinytext', 'text'), true)) {
			$bytes = array('tinyblob' => 255, 'tinytext' => 255, 'blob' => 65535, 'text' => 65535);
			$max = isset($bytes[$base]) ? $bytes[$base] : $this->length;

			return $max === null || strlen($value) <= $max ? null : self::error('maxlength', $max);
		}

		if ($this->length !== null && $this->isText() && $allowed === null && self::length($value) > $this->length) {
			return self::error('maxlength', $this->length);
		}

		return null;
	}

	// the checks of the metadata rules, on a value that isn't ''
	private function validateRules($value) {
		foreach ($this->rules as $rule => $param) {
			switch ($rule) {
				case 'email':
					$ok = filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
					break;
				case 'url':
					$ok = filter_var($value, FILTER_VALIDATE_URL) !== false && preg_match('#^https?://#i', $value);
					break;
				case 'integer':
					$ok = (bool) preg_match('/^[+-]?[0-9]+$/', $value);
					break;
				case 'numeric':
					$ok = is_numeric($value);
					break;
				case 'date':
					$ok = self::isDateValue($value);
					break;
				case 'datetime':
					$ok = self::isDateTimeValue($value);
					break;
				case 'time':
					$ok = (bool) preg_match('/^[0-9]{1,2}:[0-5][0-9](:[0-5][0-9])?$/', $value);
					break;
				case 'min':
					$ok = is_numeric($value) && (float) $value >= (float) $param;
					break;
				case 'max':
					$ok = is_numeric($value) && (float) $value <= (float) $param;
					break;
				case 'minlength':
					$ok = self::length($value) >= (int) $param;
					break;
				case 'maxlength':
					$ok = self::length($value) <= (int) $param;
					break;
				case 'in':
					$ok = in_array($value, $param, true);
					break;
				default:
					$ok = true;
			}

			if (!$ok) {
				return self::error($rule, $param);
			}
		}

		return null;
	}

	// array(min, max) as strings, from the type the database reports
	private function integerRange($base) {
		$signed = array(
			'tinyint'   => array('-128', '127'),
			'smallint'  => array('-32768', '32767'),
			'mediumint' => array('-8388608', '8388607'),
			'bigint'    => array('-9223372036854775808', '9223372036854775807'),
		);
		$unsigned = array('tinyint' => '255', 'smallint' => '65535', 'mediumint' => '16777215', 'bigint' => '18446744073709551615');

		if ($base === '' || $base === 'year' || $base === 'bit') {
			// known from krs_fields only: as KPDO creates them
			$base = array(KPDO::TYPE_SMALLINT => 'smallint', KPDO::TYPE_BIGINT => 'bigint', KPDO::TYPE_BOOLEAN => 'tinyint')[$this->type] ?? 'int';
		}

		if ($base === 'bool' || $base === 'boolean') {
			$base = 'tinyint';
		}

		if ($this->unsigned) {
			return array('0', isset($unsigned[$base]) ? $unsigned[$base] : '4294967295');
		}

		return isset($signed[$base]) ? $signed[$base] : array('-2147483648', '2147483647');
	}

	// $value (an integer as text) between $min and $max (as text), at any size
	private static function digitsBetween($value, $min, $max) {
		$value = self::normalizeInteger($value);

		return self::compareIntegers($value, $min) >= 0 && self::compareIntegers($value, $max) <= 0;
	}

	private static function normalizeInteger($value) {
		$negative = $value[0] === '-';
		$digits = ltrim(ltrim($value, '+-'), '0');

		return $digits === '' ? '0' : ($negative ? '-' : '') . $digits;
	}

	private static function compareIntegers($a, $b) {
		$negativeA = $a[0] === '-';
		$negativeB = $b[0] === '-';

		if ($negativeA !== $negativeB) {
			return $negativeA ? -1 : 1;
		}

		$a = ltrim($a, '-');
		$b = ltrim($b, '-');
		$result = strlen($a) === strlen($b) ? strcmp($a, $b) : (strlen($a) < strlen($b) ? -1 : 1);
		$result = $result < 0 ? -1 : ($result > 0 ? 1 : 0);

		return $negativeA ? -$result : $result;
	}

	private static function isDateValue($value) {
		return preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
	}

	private static function isDateTimeValue($value) {
		return preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2})[ T]([01][0-9]|2[0-3]):[0-5][0-9](:[0-5][0-9])?$/', $value, $m) && self::isDateValue($m[1]);
	}

	// characters, as MySQL counts them for utf8mb4 columns (iconv is one of
	// the required extensions, mbstring isn't); bytes if it isn't valid UTF-8
	private static function length($value) {
		$length = @iconv_strlen($value, 'UTF-8');

		return $length === false ? strlen($value) : $length;
	}
}
?>
