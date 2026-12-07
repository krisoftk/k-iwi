<?php
/**
 * A misuse of the data layer: a table that isn't registered, a column the
 * table doesn't have, a write to a read-only table, a key that doesn't fit
 * the primary key. A programming error, not a user's: it's not meant to be
 * shown to the user.
 */
class OrmException extends RuntimeException {
}

/**
 * A row that can't be written: getErrors() has, for each column in error,
 * array('rule' => ..., 'param' => ...) (see FieldSchema::validate()), to be
 * turned into messages for the user.
 */
class OrmValidationException extends OrmException {
	private $table;
	private $errors;

	public function __construct($table, array $errors) {
		$this->table = (string) $table;
		$this->errors = $errors;

		parent::__construct("Invalid row for $table: " . implode(', ', array_map(function ($column, $error) {
			return $column . ' (' . $error['rule'] . ')';
		}, array_keys($errors), $errors)));
	}

	public function getTable() {
		return $this->table;
	}

	// column => array('rule' => ..., 'param' => ...)
	public function getErrors() {
		return $this->errors;
	}
}
?>
