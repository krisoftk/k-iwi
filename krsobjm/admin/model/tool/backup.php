<?php
/**
 * Admin > Tools > Backup / Restore: the backup of the framework database is
 * DatabaseBackup, part of the framework (it writes SQL by hand).
 */
class ModelAdminToolBackup extends Model {
	private $backup;

	public function dir() {
		return $this->backup()->dir();
	}

	public function isWritable() {
		return $this->backup()->isWritable();
	}

	public function isSupported() {
		return $this->backup()->isSupported();
	}

	public function databaseName() {
		return $this->backup()->databaseName();
	}

	public function tables() {
		return $this->backup()->tables();
	}

	public function create($tables, $kind = 'backup') {
		return $this->backup()->create($tables, $kind);
	}

	public function backups() {
		return $this->backup()->backups();
	}

	public function path($name) {
		return $this->backup()->path($name);
	}

	public function delete($name) {
		return $this->backup()->delete($name);
	}

	public function storeUpload($tmpName, &$error, &$line = 0) {
		return $this->backup()->storeUpload($tmpName, $error, $line);
	}

	public function verify($path, &$error, &$line = 0) {
		return $this->backup()->verify($path, $error, $line);
	}

	public function restore($path, &$line = 0) {
		return $this->backup()->restore($path, $line);
	}

	private function backup() {
		if (!$this->backup) {
			$this->backup = new DatabaseBackup($this->config);
		}

		return $this->backup;
	}
}
?>
