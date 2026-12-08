<?php
/**
 * An expression of OrmQuery with values from PHP in place of its ?, in the
 * order they come: made by Orm::expr().
 *
 *   $orm->expr('QTY + ?', $qty)                         in update()
 *   $orm->expr('CASE WHEN STATUS = ? THEN 1 ELSE 0 END AS OPEN', $status)   in select()
 *   ->where($orm->expr('PRICE * ? > MAX_PRICE', $rate))
 *
 * The values are bound, never written into the SQL: a value is a scalar or
 * null. A text with a ? and no value, or a value without its ?, throws
 * OrmException when the query is built.
 */
final class OrmExpr {
	private $text;
	private $values;

	public function __construct($text, array $values = array()) {
		if (!is_string($text)) {
			throw new OrmException("expr(): the expression is a text, not " . gettype($text));
		}

		foreach ($values as $value) {
			if ($value !== null && !is_scalar($value)) {
				throw new OrmException("expr(): the values are scalars or null, not " . gettype($value));
			}
		}

		$this->text = $text;
		$this->values = array_values($values);
	}

	public function getText() {
		return $this->text;
	}

	public function getValues() {
		return $this->values;
	}
}
?>
