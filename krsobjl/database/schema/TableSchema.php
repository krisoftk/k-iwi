<?php
/**
 * A table registered in krs_tables, as SchemaRepository describes it: where
 * it is (module, connection of krs_databases) and its columns (FieldSchema),
 * in the order of the table.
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

	/**
	 * $data: id, name, alias ('' if none), active (the table and its
	 * connection aren't turned off), database_id, module_id, module (name, ''
	 * if none),
	 * exists (false when the table is registered but the database doesn't
	 * have it: the fields then come from krs_fields only), read_only (the
	 * table or its connection is marked IS_READ_ONLY).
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

		foreach ($fields as $field) {
			$this->fields[$field->getName()] = $field;
			$this->fieldsByLowerName[strtolower($field->getName())] = $field;
		}
	}

	public function getId() {
		return $this->id;
	}

	public function getName() {
		return $this->name;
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
	// the tables of the same database during the request
	public function getConnection() {
		return $this->repository->connection($this->databaseId);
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
