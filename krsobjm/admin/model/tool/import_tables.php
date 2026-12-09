<?php
class ModelAdminToolImportTables extends Model {
	public function addDatabase($data) {
		$id = $this->orm->table('krs_databases')->insert(array(
			'TYPE'      => $data['type'],
			'NAME'      => $data['name'],
			'IP'        => $data['ip'],
			'PORT'      => $data['port'],
			'USERNAME'  => $data['username'],
			'PASSWORD'  => $data['password'],
			'MODULE_ID' => $data['module_id'],
		));

		// written only when chosen: an installation not upgraded to 2.0
		// (tools/upgrade.php) doesn't have the column
		if (isset($data['dialect']) && $data['dialect'] !== '') {
			$this->schema->reload();     // the row was just added
			$this->schema->setDatabaseOptions($id, array('dialect' => $data['dialect']));
		}
	}

	public function addTable($data) {
		// The table form has no module: 0 (no module), as for the framework's
		// own tables. An empty string in these integer columns is refused by
		// MySQL/MariaDB in strict mode (their default), so the import failed.
		$this->orm->table('krs_tables')->insert(array(
			'NAME'        => $data['name'],
			'DATABASE_ID' => (int) $data['database_id'],
			'MODULE_ID'   => (isset($data['module_id']) && $data['module_id'] !== '') ? (int) $data['module_id'] : 0,
		));
	}
}
?>
