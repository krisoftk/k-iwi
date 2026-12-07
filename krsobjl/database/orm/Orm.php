<?php
/**
 * Reading and writing the rows of the registered tables without writing SQL:
 *
 *   $orders = $this->orm->table('orders');              // OrmTable
 *   $order  = $orders->find(12);                        // row (array) or null
 *   $open   = $orders->findBy(array('STATUS' => 'open', 'TOTAL >=' => 100), 'DATE DESC', 20);
 *   $id     = $orders->insert(array('USER_ID' => 3, 'TOTAL' => '99.90'));
 *   $orders->update($id, array('STATUS' => 'paid'));
 *   $orders->delete($id);
 *
 * Built on $this->schema: every table and column name is checked against
 * the table's structure before it goes into SQL, every value is bound, and
 * every row is validated (FieldSchema::validate()) before it's written.
 * Rows are plain arrays, as everywhere else in K-iwi.
 *
 * It doesn't check permissions: that's the controller's job (ACCESS and
 * $this->user->can_run()), as with the models.
 *
 * Available as $this->orm in controllers and models.
 */
final class Orm {
	private $registry;
	private $tables = array();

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
		$schema = $this->registry->get('schema')->table($name, $module);

		if (!$schema) {
			throw new OrmException("Table not registered: $name");
		}

		if (!$schema->isActive()) {
			throw new OrmException("Table turned off: {$schema->getName()}");
		}

		$key = $schema->getId();

		if (!isset($this->tables[$key]) || $this->tables[$key]->getSchema() !== $schema) {
			$this->tables[$key] = new OrmTable($this, $schema);
		}

		return $this->tables[$key];
	}
}
?>
