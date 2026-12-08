<?php
/**
 * Reads the small expression language of OrmQuery into trees: the names
 * are checked later, against the tables of the query (OrmQuery::compile()).
 *
 *   column        NAME, alias.NAME (letters, digits, _ $ # @)
 *   all columns   *, alias.*                       (select only)
 *   number        12, 3.50                         (written into the SQL)
 *   text          'it''s'                          (bound as a parameter)
 *   NULL
 *   value         ?                                (a value of an OrmExpr, bound)
 *   function      UPPER(NAME), COUNT(*), COUNT(DISTINCT NAME)...
 *                 (only those of OrmCompiler::$functions)
 *   arithmetic    + - * / and parentheses
 *   CASE WHEN condition THEN expr [WHEN ...] [ELSE expr] END
 *   CASE expr WHEN expr THEN expr [WHEN ...] [ELSE expr] END
 *   IF(condition, expr, expr)                      (a CASE)
 *   CAST(expr AS type)   INTEGER, BIGINT, DECIMAL(p[, s]), VARCHAR(n),
 *                        CHAR(n), DATE, TIME, TIMESTAMP
 *
 * Conditions (where() with the whole condition, CASE, IF): expr = <> != < <=
 * > >= expr, expr IS [NOT] NULL, expr [NOT] LIKE expr, expr [NOT] IN (expr,
 * ...), expr [NOT] BETWEEN expr AND expr, joined with AND, OR, NOT and
 * parentheses.
 *
 * Nodes are arrays with 'k' (kind):
 *
 *   col   't' => qualifier or null, 'c' => name
 *   star  't' => qualifier or null
 *   num   'v' => the number as written
 *   str   'v' => the text
 *   null
 *   val   'v' => a value of an OrmExpr (scalar or null)
 *   fn    'n' => upper-case name, 'a' => arguments, 'd' => DISTINCT, 's' => (*)
 *   op    'o' => + - * /, 'l' and 'r' => operands
 *   neg   'e' => operand
 *   case  'w' => array(array(condition, expr), ...), 'e' => ELSE expr or null
 *   cast  'e' => expr, 't' => type, 'p', 's' => length/precision, scale or null
 *
 * and for conditions:
 *
 *   cmp      'o' => = <> < <= > >=, 'l', 'r'
 *   isnull   'e', 'not'
 *   like     'e', 'p' => pattern, 'not'
 *   in       'e', 'list' => exprs, 'not'
 *   between  'e', 'lo', 'hi', 'not'
 *   and, or  'items' => conditions
 *   not      'e' => condition
 *
 * Anything else (quotes around names, other operators, SQL keywords)
 * throws OrmException: nothing written by the caller reaches the SQL as it
 * is.
 */
final class OrmParser {
	// the operators of a condition, as written after the expression; '=' if none
	private static $operators = array(
		'=', '<>', '!=', '<', '<=', '>', '>=',
		'LIKE', 'NOT LIKE', 'IN', 'NOT IN', 'BETWEEN', 'NOT BETWEEN',
		'CONTAINS', 'STARTS WITH', 'ENDS WITH',
	);

	// the types of CAST: name => array(min, max number of parameters)
	private static $castTypes = array(
		'INTEGER' => array(0, 0), 'BIGINT' => array(0, 0), 'DECIMAL' => array(1, 2),
		'VARCHAR' => array(1, 1), 'CHAR' => array(1, 1),
		'DATE' => array(0, 0), 'TIME' => array(0, 0), 'TIMESTAMP' => array(0, 0),
	);

	// words of the language: never a column
	private static $keywords = array('AND', 'OR', 'NOT', 'IS', 'IN', 'LIKE', 'BETWEEN', 'CASE', 'WHEN', 'THEN', 'ELSE', 'END', 'AS', 'DISTINCT');

	private $text;
	private $tokens;
	private $pos = 0;

	// the values of an OrmExpr, and how many ? have taken one
	private $values = array();
	private $used = 0;

	// $text: a string, or an OrmExpr (its text, its values for the ?)
	private function __construct($text) {
		if ($text instanceof OrmExpr) {
			$this->values = $text->getValues();
			$text = $text->getText();
		}

		if (!is_string($text)) {
			throw new OrmException("Expected a text, got " . gettype($text));
		}

		$this->text = $text;
		$this->tokens = self::tokenize($text);
	}

	// one expression
	public static function expression($text) {
		$parser = new self($text);
		$node = $parser->parseExpression();
		$parser->expectEnd();

		return $node;
	}

	// "expr [AS alias], ...": array(array('expr' => node, 'alias' => name or null), ...)
	public static function selectItems($text) {
		$parser = new self($text);
		$items = array();

		do {
			$expr = $parser->parseSelectExpression();
			$alias = null;

			if ($parser->isWord('AS')) {
				$parser->pos++;
				$alias = $parser->expectName();
			}

			$items[] = array('expr' => $expr, 'alias' => $alias);
		} while ($parser->accept(','));

		$parser->expectEnd();

		return $items;
	}

	// "expr [ASC|DESC], ...": array(array('expr' => node, 'dir' => 'ASC'|'DESC'), ...)
	public static function orderItems($text) {
		$parser = new self($text);
		$items = array();

		do {
			$expr = $parser->parseExpression();
			$dir = 'ASC';

			if ($parser->isWord('ASC') || $parser->isWord('DESC')) {
				$dir = strtoupper($parser->tokens[$parser->pos++][1]);
			}

			$items[] = array('expr' => $expr, 'dir' => $dir);
		} while ($parser->accept(','));

		$parser->expectEnd();

		return $items;
	}

	// "expr, expr...": nodes
	public static function expressions($text) {
		$parser = new self($text);
		$items = array();

		do {
			$items[] = $parser->parseExpression();
		} while ($parser->accept(','));

		$parser->expectEnd();

		return $items;
	}

	// a whole condition: "a.X > b.Y OR a.Z IS NULL" (see above)
	public static function boolean($text) {
		$parser = new self($text);
		$node = $parser->parseBool();
		$parser->expectEnd();

		return $node;
	}

	// "expr [operator]": array('expr' => node, 'op' => operator, '!=' as '<>')
	public static function condition($text) {
		$parser = new self($text);
		$expr = $parser->parseExpression();

		$words = array();

		while ($parser->pos < count($parser->tokens)) {
			$words[] = strtoupper($parser->tokens[$parser->pos++][1]);
		}

		$parser->checkValuesUsed();

		$op = $words ? implode(' ', $words) : '=';

		if (!in_array($op, self::$operators, true)) {
			throw new OrmException("Operator not allowed: $op (in \"$text\")");
		}

		return array('expr' => $expr, 'op' => $op === '!=' ? '<>' : $op);
	}

	// ------------------------------------------------------------------ grammar

	// * and alias.* only stand alone, as select items
	private function parseSelectExpression() {
		if ($this->is('op', '*')) {
			$this->pos++;

			return array('k' => 'star', 't' => null);
		}

		if ($this->is('name') && $this->isAt($this->pos + 1, 'punct', '.') && $this->isAt($this->pos + 2, 'op', '*')) {
			$table = $this->tokens[$this->pos][1];
			$this->pos += 3;

			return array('k' => 'star', 't' => $table);
		}

		return $this->parseExpression();
	}

	private function parseExpression() {
		$node = $this->parseTerm();

		while ($this->is('op', '+') || $this->is('op', '-')) {
			$op = $this->tokens[$this->pos++][1];
			$node = array('k' => 'op', 'o' => $op, 'l' => $node, 'r' => $this->parseTerm());
		}

		return $node;
	}

	private function parseTerm() {
		$node = $this->parseUnary();

		while ($this->is('op', '*') || $this->is('op', '/')) {
			$op = $this->tokens[$this->pos++][1];
			$node = array('k' => 'op', 'o' => $op, 'l' => $node, 'r' => $this->parseUnary());
		}

		return $node;
	}

	private function parseUnary() {
		if ($this->accept('-', 'op')) {
			$operand = $this->parseUnary();

			return $operand['k'] === 'num' && $operand['v'][0] !== '-'
				? array('k' => 'num', 'v' => '-' . $operand['v'])
				: array('k' => 'neg', 'e' => $operand);
		}

		return $this->parsePrimary();
	}

	private function parsePrimary() {
		$token = $this->current();

		switch ($token[0]) {
			case 'num':
				$this->pos++;

				return array('k' => 'num', 'v' => $token[1]);
			case 'str':
				$this->pos++;

				return array('k' => 'str', 'v' => $token[1]);
			case 'punct':
				if ($token[1] === '(') {
					$this->pos++;
					$node = $this->parseExpression();
					$this->expect(')');

					return $node;
				}

				if ($token[1] === '?') {
					$this->pos++;

					if ($this->used >= count($this->values)) {
						throw new OrmException("More ? than values in \"{$this->text}\" (values go with \$orm->expr())");
					}

					return array('k' => 'val', 'v' => $this->values[$this->used++]);
				}
				break;
			case 'name':
				$word = strtoupper($token[1]);

				if ($word === 'NULL') {
					$this->pos++;

					return array('k' => 'null');
				}

				if ($word === 'CASE') {
					$this->pos++;

					return $this->parseCase();
				}

				if (in_array($word, self::$keywords, true)) {
					break;
				}

				$this->pos++;

				if ($this->accept('(')) {
					if ($word === 'CAST') {
						return $this->parseCast();
					}

					if ($word === 'IF') {
						return $this->parseIf();
					}

					return $this->parseCall($word);
				}

				if ($this->accept('.')) {
					return array('k' => 'col', 't' => $token[1], 'c' => $this->expectName());
				}

				return array('k' => 'col', 't' => null, 'c' => $token[1]);
		}

		throw $this->error();
	}

	// after "NAME("
	private function parseCall($name) {
		$node = array('k' => 'fn', 'n' => $name, 'a' => array(), 'd' => false, 's' => false);

		if ($this->is('op', '*') && $this->isAt($this->pos + 1, 'punct', ')')) {
			$this->pos += 2;
			$node['s'] = true;

			return $node;
		}

		if ($this->accept(')')) {
			return $node;
		}

		if ($this->isWord('DISTINCT')) {
			$this->pos++;
			$node['d'] = true;
		}

		do {
			$node['a'][] = $this->parseExpression();
		} while ($this->accept(','));

		$this->expect(')');

		return $node;
	}

	// after "CASE"
	private function parseCase() {
		$operand = $this->isWord('WHEN') ? null : $this->parseExpression();
		$node = array('k' => 'case', 'w' => array(), 'e' => null);

		while ($this->acceptWord('WHEN')) {
			$condition = $operand === null ? $this->parseBool() : array('k' => 'cmp', 'o' => '=', 'l' => $operand, 'r' => $this->parseExpression());
			$this->expectWord('THEN');
			$node['w'][] = array($condition, $this->parseExpression());
		}

		if (!$node['w']) {
			throw $this->error();
		}

		if ($this->acceptWord('ELSE')) {
			$node['e'] = $this->parseExpression();
		}

		$this->expectWord('END');

		return $node;
	}

	// after "IF(": IF(condition, then, else) is a CASE
	private function parseIf() {
		$condition = $this->parseBool();
		$this->expect(',');
		$then = $this->parseExpression();
		$this->expect(',');
		$else = $this->parseExpression();
		$this->expect(')');

		return array('k' => 'case', 'w' => array(array($condition, $then)), 'e' => $else);
	}

	// after "CAST("
	private function parseCast() {
		$expr = $this->parseExpression();
		$this->expectWord('AS');

		$type = strtoupper($this->expectName());
		$type = $type === 'INT' ? 'INTEGER' : $type;

		if (!isset(self::$castTypes[$type])) {
			throw new OrmException("CAST to $type not available (" . implode(', ', array_keys(self::$castTypes)) . ")");
		}

		$params = array();

		if ($this->accept('(')) {
			do {
				if (!$this->is('num') || strpos($this->current()[1], '.') !== false) {
					throw $this->error();
				}

				$params[] = (int) $this->tokens[$this->pos++][1];
			} while ($this->accept(','));

			$this->expect(')');
		}

		list($min, $max) = self::$castTypes[$type];

		if (count($params) < $min || count($params) > $max) {
			throw new OrmException("CAST to $type: " . ($max === 0 ? "no length" : "give " . ($min === $max ? "its length" : "precision and scale")) . " (in \"{$this->text}\")");
		}

		$p = isset($params[0]) ? $params[0] : null;
		$scale = isset($params[1]) ? $params[1] : ($type === 'DECIMAL' ? 0 : null);

		if (($type === 'DECIMAL' && ($p < 1 || $p > 31 || $scale > $p)) || (($type === 'VARCHAR' || $type === 'CHAR') && ($p < 1 || $p > 32000))) {
			throw new OrmException("CAST to $type: length out of range (in \"{$this->text}\")");
		}

		$this->expect(')');

		return array('k' => 'cast', 'e' => $expr, 't' => $type, 'p' => $p, 's' => $scale);
	}

	// ------------------------------------------------------------------ conditions

	private function parseBool() {
		$items = array($this->parseAnd());

		while ($this->acceptWord('OR')) {
			$items[] = $this->parseAnd();
		}

		return count($items) === 1 ? $items[0] : array('k' => 'or', 'items' => $items);
	}

	private function parseAnd() {
		$items = array($this->parseNot());

		while ($this->acceptWord('AND')) {
			$items[] = $this->parseNot();
		}

		return count($items) === 1 ? $items[0] : array('k' => 'and', 'items' => $items);
	}

	private function parseNot() {
		if ($this->acceptWord('NOT')) {
			return array('k' => 'not', 'e' => $this->parseNot());
		}

		return $this->parsePredicate();
	}

	// a comparison, or a condition in parentheses: "(a + b) > 3" is the
	// first, "(a = 1 OR b = 2)" the second
	private function parsePredicate() {
		if ($this->is('punct', '(')) {
			$start = $this->pos;
			$used = $this->used;

			try {
				return $this->parseComparison($this->parseExpression());
			} catch (OrmException $e) {
				$this->pos = $start + 1;
				$this->used = $used;
			}

			$node = $this->parseBool();
			$this->expect(')');

			return $node;
		}

		return $this->parseComparison($this->parseExpression());
	}

	private function parseComparison(array $left) {
		if ($this->is('op') && in_array($this->current()[1], array('=', '<>', '!=', '<', '<=', '>', '>='), true)) {
			$op = $this->tokens[$this->pos++][1];

			return array('k' => 'cmp', 'o' => $op === '!=' ? '<>' : $op, 'l' => $left, 'r' => $this->parseExpression());
		}

		if ($this->acceptWord('IS')) {
			$not = $this->acceptWord('NOT');
			$this->expectWord('NULL');

			return array('k' => 'isnull', 'e' => $left, 'not' => $not);
		}

		$not = false;

		if ($this->isWord('NOT') && ($this->isWordAt($this->pos + 1, 'LIKE') || $this->isWordAt($this->pos + 1, 'IN') || $this->isWordAt($this->pos + 1, 'BETWEEN'))) {
			$this->pos++;
			$not = true;
		}

		if ($this->acceptWord('LIKE')) {
			return array('k' => 'like', 'e' => $left, 'p' => $this->parseExpression(), 'not' => $not);
		}

		if ($this->acceptWord('IN')) {
			$this->expect('(');
			$list = array();

			do {
				$list[] = $this->parseExpression();
			} while ($this->accept(','));

			$this->expect(')');

			return array('k' => 'in', 'e' => $left, 'list' => $list, 'not' => $not);
		}

		if ($this->acceptWord('BETWEEN')) {
			$low = $this->parseExpression();
			$this->expectWord('AND');

			return array('k' => 'between', 'e' => $left, 'lo' => $low, 'hi' => $this->parseExpression(), 'not' => $not);
		}

		throw $this->error();
	}

	// ------------------------------------------------------------------ tokens

	// array(kind, text): name, num, str (the text without quotes), op, punct
	private static function tokenize($text) {
		$tokens = array();
		$length = strlen($text);
		$pos = 0;

		while ($pos < $length) {
			if (!preg_match('/\G(?:(\s+)|([A-Za-z_$#@][A-Za-z0-9_$#@]*)|([0-9]+(?:\.[0-9]+)?)|\'((?:[^\']|\'\')*)\'|(<=|>=|<>|!=|[=<>+\-*\/])|([(),.?]))/A', $text, $match, 0, $pos)) {
				throw new OrmException("Not understood: \"$text\" (at \"" . substr($text, $pos, 20) . "\")");
			}

			$pos += strlen($match[0]);

			if (isset($match[2]) && $match[2] !== '') {
				$tokens[] = array('name', $match[2]);
			} elseif (isset($match[3]) && $match[3] !== '') {
				$tokens[] = array('num', $match[3]);
			} elseif (isset($match[4]) && ($match[4] !== '' || $match[0] === "''")) {
				$tokens[] = array('str', str_replace("''", "'", $match[4]));
			} elseif (isset($match[5]) && $match[5] !== '') {
				$tokens[] = array('op', $match[5]);
			} elseif (isset($match[6]) && $match[6] !== '') {
				$tokens[] = array('punct', $match[6]);
			}
		}

		return $tokens;
	}

	private function current() {
		return isset($this->tokens[$this->pos]) ? $this->tokens[$this->pos] : array('end', '');
	}

	private function is($kind, $text = null) {
		return $this->isAt($this->pos, $kind, $text);
	}

	private function isAt($pos, $kind, $text = null) {
		return isset($this->tokens[$pos]) && $this->tokens[$pos][0] === $kind && ($text === null || $this->tokens[$pos][1] === $text);
	}

	private function isWord($word) {
		return $this->isWordAt($this->pos, $word);
	}

	private function isWordAt($pos, $word) {
		return $this->isAt($pos, 'name') && strcasecmp($this->tokens[$pos][1], $word) === 0;
	}

	private function acceptWord($word) {
		if ($this->isWord($word)) {
			$this->pos++;

			return true;
		}

		return false;
	}

	private function expectWord($word) {
		if (!$this->acceptWord($word)) {
			throw $this->error();
		}
	}

	private function accept($text, $kind = 'punct') {
		if ($this->is($kind, $text)) {
			$this->pos++;

			return true;
		}

		return false;
	}

	private function expect($text) {
		if (!$this->accept($text)) {
			throw $this->error();
		}
	}

	private function expectName() {
		if (!$this->is('name')) {
			throw $this->error();
		}

		return $this->tokens[$this->pos++][1];
	}

	private function expectEnd() {
		if ($this->pos < count($this->tokens)) {
			throw $this->error();
		}

		$this->checkValuesUsed();
	}

	private function checkValuesUsed() {
		if ($this->used < count($this->values)) {
			throw new OrmException(count($this->values) . " value(s) for " . $this->used . " ? in \"{$this->text}\"");
		}
	}

	private function error() {
		$token = $this->current();

		return new OrmException("Not understood: \"{$this->text}\"" . ($token[0] === 'end' ? ' (incomplete)' : " (at \"{$token[1]}\")"));
	}
}
?>
