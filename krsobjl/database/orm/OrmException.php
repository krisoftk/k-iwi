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
	private $row;

	// $row: the position of the row among the ones written together
	// (OrmTable::insertMany()), null for a single row
	public function __construct($table, array $errors, $row = null) {
		$this->table = (string) $table;
		$this->errors = $errors;
		$this->row = $row === null ? null : (int) $row;

		parent::__construct("Invalid row " . ($row === null ? '' : "$row ") . "for $table: " . implode(', ', array_map(function ($column, $error) {
			return $column . ' (' . $error['rule'] . ')';
		}, array_keys($errors), $errors)));
	}

	public function getTable() {
		return $this->table;
	}

	// the position of the row in insertMany() (0 = the first), null otherwise
	public function getRow() {
		return $this->row;
	}

	// column => array('rule' => ..., 'param' => ...)
	public function getErrors() {
		return $this->errors;
	}

	/**
	 * column => the error as a message for the user, from the strings
	 * error_rule_<rule> of $language (the site's main language file has
	 * them): "%s" takes the parameters of the rule, in
	 * order; the values of 'in' as a single list.
	 */
	public function getMessages($language) {
		$messages = array();

		foreach ($this->errors as $column => $error) {
			$param = $error['param'];

			if ($error['rule'] === 'in') {
				$param = implode(', ', (array) $param);
			}

			$params = $param === null ? array() : array_values((array) $param);
			$text = $language->get('error_rule_' . $error['rule']);

			// a text with a different number of "%s" (an old translation)
			// is shown as it is rather than throwing ValueError
			$messages[$column] = substr_count($text, '%s') === count($params) && strpos(str_replace('%s', '', $text), '%') === false
				? vsprintf($text, $params)
				: $text;
		}

		return $messages;
	}
}
?>
