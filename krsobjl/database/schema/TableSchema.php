<?php
/**
 * A table registered in krs_tables, as SchemaRepository describes it: where
 * it is (module, connection of krs_databases) and its columns (FieldSchema),
 * in the order of the table.
 *
 * A table per tenant (a company, a customer...: {tenant} in its registered
 * name, app_{tenant}_items, or in the database name of its connection,
 * shop_{tenant}) is one TableSchema per tenant, with the names filled in
 * (SchemaRepository::table($name, $module, $tenant)); without a tenant it's
 * the template: no connection, and the columns of krs_fields only.
 */
final class TableSchema {
	private $repository;
	private $id;
	private $name;
	private $alias;
	private $active;
	private $databaseId;
	private $moduleId;
	private $module;
	private $fields = array();
	private $fieldsByLowerName = array();
	private $exists;
	private $readOnly;
	private $registeredName;
	private $tenant;
	private $perTenant;
	private $schemaName;
	private $server;

	/**
	 * $data: id, name, alias ('' if none), active (the table and its
	 * connection aren't turned off), database_id, module_id, module (name, ''
	 * if none),
	 * exists (false when the table is registered but the database doesn't
	 * have it: the fields then come from krs_fields only), read_only (the
	 * table or its connection is marked IS_READ_ONLY); for the tables per
	 * tenant: registered_name (with {tenant}), per_tenant, tenant (null for
	 * the template); schema_name (the database of the connection, the tenant
	 * filled in), server (what makes two connections the same server).
	 */
	public function __construct(SchemaRepository $repository, array $data, array $fields) {
		$this->repository = $repository;
		$this->id         = (int) $data['id'];
		$this->name       = (string) $data['name'];
		$this->alias      = isset($data['alias']) ? (string) $data['alias'] : '';
		$this->active     = !array_key_exists('active', $data) || !empty($data['active']);
		$this->databaseId = (int) $data['database_id'];
		$this->moduleId   = (int) $data['module_id'];
		$this->module     = (string) $data['module'];
		$this->exists     = !empty($data['exists']);
		$this->readOnly   = !empty($data['read_only']);
		$this->registeredName = isset($data['registered_name']) ? (string) $data['registered_name'] : $this->name;
		$this->perTenant  = !empty($data['per_tenant']);
		$this->tenant     = isset($data['tenant']) ? (string) $data['tenant'] : null;
		$this->schemaName = isset($data['schema_name']) ? (string) $data['schema_name'] : '';
		$this->server     = isset($data['server']) ? (string) $data['server'] : '#' . $this->databaseId;

		foreach ($fields as $field) {
			$this->fields[$field->getName()] = $field;
			$this->fieldsByLowerName[strtolower($field->getName())] = $field;
		}
	}

	public function getId() {
		return $this->id;
	}

	// the name in the database: for a table per tenant, the tenant's
	public function getName() {
		return $this->name;
	}

	// the name in krs_tables: for a table per tenant, with {tenant}
	public function getRegisteredName() {
		return $this->registeredName;
	}

	// {tenant} in the name of the table or of its connection's database
	public function isPerTenant() {
		return $this->perTenant;
	}

	// the tenant of a table per tenant, null for the template and the others
	public function getTenant() {
		return $this->tenant;
	}

	// the database (MySQL) or library (IBM i) the table is in: the name of its
	// connection in krs_databases, the tenant filled in
	public function getSchemaName() {
		return $this->schemaName;
	}

	// equal for the tables whose connections reach the same server as the
	// same user: one query can use them all (see OrmCompiler)
	public function getServer() {
		return $this->server;
	}

	// the other name SchemaRepository::table() finds it by (krs_tables.ALIAS),
	// '' if none
	public function getAlias() {
		return $this->alias;
	}

	// false: the table or its connection is turned off (IS_ACTIVE = 0 in
	// krs_tables or krs_databases): the ORM refuses it
	public function isActive() {
		return $this->active;
	}

	public function getDatabaseId() {
		return $this->databaseId;
	}

	public function getModuleId() {
		return $this->moduleId;
	}

	// name of the module the table belongs to, '' for none
	public function getModule() {
		return $this->module;
	}

	// false: registered, but the database doesn't have the table
	public function exists() {
		return $this->exists;
	}

	// marked read-only in krs_tables or in krs_databases (its connection): the
	// framework's data layer doesn't write to it
	public function isReadOnly() {
		return $this->readOnly;
	}

	// the KPDO connection the table lives on (krs_databases), shared by all
	// the tables of the same database during the request; null for the
	// template of a table per tenant
	public function getConnection() {
		if ($this->perTenant && $this->tenant === null) {
			return null;
		}

		return $this->repository->connection($this->databaseId, $this->tenant);
	}

	/**
	 * A table that is a query (OrmQuery::fromSub(), joinSub()), on the same
	 * connection and server as this one: $fields its columns. Read-only, not
	 * registered (id 0), no key, no reference.
	 *
	 * @return TableSchema
	 */
	public function derived($name, array $fields) {
		return new TableSchema($this->repository, array(
			'id'          => 0,
			'name'        => $name,
			'database_id' => $this->databaseId,
			'module_id'   => $this->moduleId,
			'module'      => $this->module,
			'exists'      => true,
			'read_only'   => true,
			'tenant'      => $this->tenant,
			'per_tenant'  => false,
			'schema_name' => $this->schemaName,
			'server'      => $this->server,
		), $fields);
	}

	// a query used as a table (see derived())
	public function isDerived() {
		return $this->id === 0;
	}

	/**
	 * @return FieldSchema[] name => field, in the order of the table
	 */
	public function getFields() {
		return $this->fields;
	}

	public function getFieldNames() {
		return array_keys($this->fields);
	}

	// case-insensitive, as MySQL column names are; null if there's no such column
	public function getField($name) {
		$key = strtolower((string) $name);

		return isset($this->fieldsByLowerName[$key]) ? $this->fieldsByLowerName[$key] : null;
	}

	public function hasField($name) {
		return $this->getField($name) !== null;
	}

	/**
	 * @return FieldSchema[] the columns of the primary key, in table order
	 */
	public function getPrimaryKey() {
		return array_values(array_filter($this->fields, function ($field) {
			return $field->isPrimaryKey();
		}));
	}

	// the only column of the primary key, null if there's none or more than one
	public function getSinglePrimaryKey() {
		$key = $this->getPrimaryKey();

		return count($key) === 1 ? $key[0] : null;
	}

	// the column filled by the database (AUTO_INCREMENT), null if none
	public function getAutoIncrementField() {
		foreach ($this->fields as $field) {
			if ($field->isAutoIncrement()) {
				return $field;
			}
		}

		return null;
	}

	/**
	 * The columns that refer to another table (metadata REF_TABLE):
	 * name => array('table' => ..., 'field' => ... ('' = its primary key)).
	 */
	public function getReferences() {
		$references = array();

		foreach ($this->fields as $name => $field) {
			if ($field->getReference()) {
				$references[$name] = $field->getReference();
			}
		}

		return $references;
	}

	/**
	 * Checks a row before writing it: column name => value. On insert
	 * ($insert true) the columns that must have a value and are missing are
	 * errors too; on update only the columns given are checked. A column the
	 * table doesn't have is an error ('unknown').
	 *
	 * Returns column name => array('rule' => ..., 'param' => ...) for each
	 * column in error (see FieldSchema::validate()), empty if the row is valid.
	 */
	public function validate(array $row, $insert = true) {
		$errors = array();
		$given = array();

		foreach ($row as $name => $value) {
			$field = $this->getField($name);

			if (!$field) {
				$errors[$name] = array('rule' => 'unknown', 'param' => null);
				continue;
			}

			$given[$field->getName()] = true;

			$error = $field->validate($value);

			if ($error) {
				$errors[$field->getName()] = $error;
			}
		}

		if ($insert) {
			foreach ($this->fields as $name => $field) {
				if (!isset($given[$name]) && ($field->isRequired() || $field->hasRule('required'))) {
					$errors[$name] = array('rule' => 'required', 'param' => null);
				}
			}
		}

		return $errors;
	}
}
?>
