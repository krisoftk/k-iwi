<?php
/**
 * Reads the small expression language of OrmQuery into trees: the names
 * are checked later, against the tables of the query (OrmQuery::compile()).
 *
 *   column        NAME, alias.NAME (letters, digits, _ $ # @)
 *   all columns   *, alias.*                       (select only)
 *   number        12, 3.50                         (written into the SQL)
 *   text          'it''s'                          (bound as a parameter)
 *   function      UPPER(NAME), COUNT(*), COUNT(DISTINCT NAME)...
 *                 (only those of OrmQuery::$functions)
 *   arithmetic    + - * / and parentheses
 *
 * Nodes are arrays with 'k' (kind):
 *
 *   col   't' => qualifier or null, 'c' => name
 *   star  't' => qualifier or null
 *   num   'v' => the number as written
 *   str   'v' => the text
 *   fn    'n' => upper-case name, 'a' => arguments, 'd' => DISTINCT, 's' => (*)
 *   op    'o' => + - * /, 'l' and 'r' => operands
 *   neg   'e' => operand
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

	private $text;
	private $tokens;
	private $pos = 0;

	private function __construct($text) {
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

	// "expr [operator]": array('expr' => node, 'op' => operator, '!=' as '<>')
	public static function condition($text) {
		$parser = new self($text);
		$expr = $parser->parseExpression();

		$words = array();

		while ($parser->pos < count($parser->tokens)) {
			$words[] = strtoupper($parser->tokens[$parser->pos++][1]);
		}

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
				break;
			case 'name':
				$this->pos++;

				if ($this->accept('(')) {
					return $this->parseCall(strtoupper($token[1]));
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

	// ------------------------------------------------------------------ tokens

	// array(kind, text): name, num, str (the text without quotes), op, punct
	private static function tokenize($text) {
		$tokens = array();
		$length = strlen($text);
		$pos = 0;

		while ($pos < $length) {
			if (!preg_match('/\G(?:(\s+)|([A-Za-z_$#@][A-Za-z0-9_$#@]*)|([0-9]+(?:\.[0-9]+)?)|\'((?:[^\']|\'\')*)\'|(<=|>=|<>|!=|[=<>+\-*\/])|([(),.]))/A', $text, $match, 0, $pos)) {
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
		return $this->is('name') && strcasecmp($this->tokens[$this->pos][1], $word) === 0;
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
	}

	private function error() {
		$token = $this->current();

		return new OrmException("Not understood: \"{$this->text}\"" . ($token[0] === 'end' ? ' (incomplete)' : " (at \"{$token[1]}\")"));
	}
}
?>
