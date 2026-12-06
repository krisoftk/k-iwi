<?php
/**
 * A column of a table known to the framework (see SchemaRepository): its
 * structure as the database reports it, and the metadata of krs_fields
 * when the table has them (the framework's own tables do; the tables
 * registered with Admin > Tools > Import Tables usually don't).
 *
 * getType() is a KPDO type (KPDO::TYPE_VARCHAR, KPDO::TYPE_INTEGER...),
 * usable as it is in bindParam().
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

	/**
	 * $data: name, type (KPDO type), db_type, length, scale, unsigned,
	 * nullable, primary_key, unique, index, auto_increment, default (null =
	 * none), metadata (row of krs_fields + krs_types, or null), position.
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
}
?>
