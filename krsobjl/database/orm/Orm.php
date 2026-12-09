<?php
/**
 * Reading and writing the rows of the registered tables without writing SQL.
 *
 * One table, by key or by conditions (OrmTable):
 *
 *   $orders = $this->orm->table('orders');              // OrmTable
 *   $order  = $orders->find(12);                        // row (array) or null
 *   $open   = $orders->findBy(array('STATUS' => 'open', 'TOTAL >=' => 100), 'DATE DESC', 20);
 *   $id     = $orders->insert(array('USER_ID' => 3, 'TOTAL' => '99.90'));
 *   $orders->update($id, array('STATUS' => 'paid'));
 *   $orders->delete($id);
 *
 * Any query, joins, groups and aggregates included (OrmQuery):
 *
 *   $rows = $this->orm->query('orders o')
 *       ->select('o.ID', 'c.NAME AS CUSTOMER', 'o.TOTAL')
 *       ->join('customers c', 'c.ID', 'o.CUSTOMER_ID')
 *       ->where('o.STATUS', 'open')
 *       ->orderBy('o.DATE DESC')->limit(20)
 *       ->get();
 *
 * Built on $this->schema: every table and column name is checked against
 * the table's structure before it goes into SQL, every value is bound, and
 * every row is validated (FieldSchema::validate()) before it's written.
 * The SQL is written for the database the tables are on (OrmDialect:
 * MySQL/MariaDB, DB2 for IBM i), so the same code runs on either. Rows are
 * plain arrays, as everywhere else in K-iwi.
 *
 * Tables per tenant (one set of tables for each company, customer...: see
 * SchemaRepository): the queries of forTenant($tenant) use that tenant's
 * tables; the other tables are the same for everybody and can be joined to
 * them, on the same server:
 *
 *   $orm = $this->orm->forTenant($companyId);
 *   $items = $orm->query('items i')->join('krs_users u', 'u.ID', 'i.USER_ID')->get();
 *
 * It doesn't check permissions: that's the controller's job (ACCESS and
 * $this->user->can_run()), as with the models.
 *
 * Available as $this->orm in controllers and models.
 */
final class Orm {
	private $registry;
	private $tables = array();
	private $tenant = null;

	public function __construct($registry) {
		$this->registry = $registry;
	}

	/**
	 * The table registered with this name or alias (see
	 * SchemaRepository::table()). Throws OrmException if there's none or it's
	 * turned off (TableSchema::isActive()).
	 *
	 * @return OrmTable
	 */
	public function table($name, $module = null) {
		$schema = $this->schemaOf($name, $module, false);
		$key = $schema->getId() . '|' . $schema->getTenant();

		if (!isset($this->tables[$key]) || $this->tables[$key]->getSchema() !== $schema) {
			$this->tables[$key] = new OrmTable($this, $schema);
		}

		return $this->tables[$key];
	}

	/**
	 * The same ORM, for the tables of the tenant $tenant (letters, digits
	 * and _: a company ID...). Without it a table per tenant is refused.
	 * OrmException if $tenant isn't valid.
	 *
	 * @return Orm
	 */
	public function forTenant($tenant) {
		if (!SchemaRepository::isTenant($tenant)) {
			throw new OrmException("Not a tenant (letters, digits and _, at most 32): " . (is_scalar($tenant) ? $tenant : gettype($tenant)));
		}

		$orm = clone $this;
		$orm->tenant = (string) $tenant;
		$orm->tables = array();

		return $orm;
	}

	// the tenant of forTenant(), null if none
	public function getTenant() {
		return $this->tenant;
	}

	/**
	 * A query on the table $table ('orders', 'orders o', 'orders AS o'):
	 * see OrmQuery. With $module, every table of the query is looked for
	 * among the ones of that module first, then among all.
	 *
	 * @return OrmQuery
	 */
	public function query($table, $module = null) {
		return new OrmQuery($this, $table, $module);
	}

	/**
	 * A query on the rows of another query, read as a table called $alias:
	 * its columns are the ones $query selects (see OrmQuery::joinSub()).
	 *
	 *   $this->orm->fromSub($this->orm->query('lines')->select('ORDER_ID', 'SUM(AMOUNT) AS TOTAL')->groupBy('ORDER_ID'), 't')
	 *       ->where('t.TOTAL >', 1000)->count();
	 *
	 * @return OrmQuery
	 */
	public function fromSub(OrmQuery $query, $alias, $module = null) {
		return new OrmQuery($this, $query, $module, $alias);
	}

	/**
	 * An expression with values from PHP in place of its ?: for select(),
	 * where(), orderBy(), update()... (see OrmExpr). The values are bound.
	 *
	 *   $this->orm->query('stock')->where('ID', $id)->update(array('QTY' => $this->orm->expr('QTY - ?', $used)));
	 *
	 * @return OrmExpr
	 */
	public function expr($text, ...$values) {
		return new OrmExpr($text, $values);
	}

	/**
	 * A query written by hand, once per database, in
	 * krsobjm/<module>/sql/<name>.php (see OrmNamedQuery): for what
	 * query() can't say.
	 *
	 *   $this->orm->named('shop/sales_by_agent', array('from' => $from))->get();
	 *
	 * @return OrmNamedQuery
	 */
	public function named($name, array $params = array()) {
		return new OrmNamedQuery($this, $name, $params);
	}

	/**
	 * Runs $work($orm) in a transaction on the connection of $table: committed
	 * if it returns, rolled back if it throws (and the exception goes on).
	 * Returns what $work returns. Inside a transaction already open on the
	 * same connection, $work just runs in it. Only the writes on that
	 * connection are part of it: the tables of other databases aren't.
	 *
	 * The ODBC driver doesn't do transactions yet (on IBM i they need the
	 * files to be journaled): there $work runs without one.
	 */
	public function transaction($table, callable $work) {
		$connection = $this->schemaOf($table, null, false)->getConnection();

		if (!$connection) {
			throw new OrmException("No connection for $table");
		}

		if ($connection->inTransaction()) {
			return call_user_func($work, $this);
		}

		$connection->beginTransaction();

		try {
			$result = call_user_func($work, $this);
		} catch (Throwable $e) {
			if ($connection->inTransaction()) {
				$connection->rollBack();
			}

			throw $e;
		}

		if ($connection->inTransaction()) {
			$connection->commit();
		}

		return $result;
	}

	/**
	 * The SQL dialect of the connection the table is on (see
	 * SchemaRepository::dialect()). OrmException if it's unknown.
	 *
	 * @return OrmDialect
	 */
	public function dialect(TableSchema $schema) {
		$name = $this->registry->get('schema')->dialect($schema->getDatabaseId());
		$dialect = $name === null ? null : OrmDialect::get($name);

		if (!$dialect) {
			throw new OrmException("Connection #{$schema->getDatabaseId()} of {$schema->getName()}: " . ($name === null
				? "unknown SQL dialect; declare it (krs_databases.DIALECT: " . implode(', ', OrmDialect::names()) . ")"
				: "SQL dialect $name not available (" . implode(', ', OrmDialect::names()) . ")"));
		}

		return $dialect;
	}

	/**
	 * The schema of an active registered table; with $module, among the
	 * module's tables (and, if $fallback, then among all). A table per
	 * tenant: the one of the tenant of forTenant().
	 *
	 * @return TableSchema
	 */
	public function schemaOf($name, $module = null, $fallback = true) {
		$repository = $this->registry->get('schema');
		$schema = $repository->table($name, $module, $this->tenant);

		if (!$schema && $module !== null && $fallback) {
			$schema = $repository->table($name, null, $this->tenant);
		}

		if (!$schema) {
			throw new OrmException("Table not registered: $name");
		}

		if ($schema->isPerTenant() && $schema->getTenant() === null) {
			throw new OrmException("{$schema->getRegisteredName()} is a table per tenant: \$this->orm->forTenant(...)");
		}

		if (!$schema->isActive()) {
			throw new OrmException("Table turned off: {$schema->getName()}");
		}

		return $schema;
	}
}
?>
