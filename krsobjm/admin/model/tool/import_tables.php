<?php
class ModelAdminToolImportTables extends Model {
	public function addDatabase($data) {
		$db = UtilityDB::getDBfromTable('krs_databases');

		$stmt = $db->prepare('INSERT INTO t:table (TYPE, NAME, IP, PORT, USERNAME, PASSWORD, MODULE_ID)
			VALUES (:type, :name, :ip, :port, :username, :password, :module_id)');
		$stmt->bindTable('table', 'krs_databases');
		$stmt->bindParam('type', $data['type'], KPDO::TYPE_VARCHAR);
		$stmt->bindParam('name', $data['name'], KPDO::TYPE_VARCHAR);
		$stmt->bindParam('ip', $data['ip'], KPDO::TYPE_VARCHAR);
		$stmt->bindParam('port', $data['port'], KPDO::TYPE_VARCHAR);
		$stmt->bindParam('username', $data['username'], KPDO::TYPE_VARCHAR);
		$stmt->bindParam('password', $data['password'], KPDO::TYPE_VARCHAR);
		$stmt->bindParam('module_id', $data['module_id'], KPDO::TYPE_INTEGER);
		$stmt->execute();

		// written only when chosen: an installation not upgraded to 2.0
		// (tools/upgrade.php) doesn't have the column
		if (isset($data['dialect']) && $data['dialect'] !== '') {
			$id = $db->lastInsertId();

			$this->schema->reload();     // the row was just added
			$this->schema->setDatabaseOptions($id, array('dialect' => $data['dialect']));
		}
	}

	public function addTable($data) {
		$db = UtilityDB::getDBfromTable('krs_tables');

		$stmt = $db->prepare('INSERT INTO t:table (NAME, DATABASE_ID, MODULE_ID) VALUES (:name, :database_id, :module_id)');
		$stmt->bindTable('table', 'krs_tables');
		// The table form has no module: 0 (no module), as for the framework's
		// own tables. An empty string in these integer columns is refused by
		// MySQL/MariaDB in strict mode (their default), so the import failed.
		$databaseId = (int) $data['database_id'];
		$moduleId = (isset($data['module_id']) && $data['module_id'] !== '') ? (int) $data['module_id'] : 0;

		$stmt->bindParam('name', $data['name'], KPDO::TYPE_VARCHAR);
		$stmt->bindParam('database_id', $databaseId, KPDO::TYPE_INTEGER);
		$stmt->bindParam('module_id', $moduleId, KPDO::TYPE_INTEGER);
		$stmt->execute();
	}
}
?>
