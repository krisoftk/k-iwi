<?php
/**
 * Session of the command line (tools/cli.php): the same interface as
 * SessionCookie and SessionDB, but the data lives only in memory for the
 * current run. Nothing is read from or written to krs_session or the
 * sessions folder, and no PHP session is started.
 */
class SessionMemory {
	public $data = array();

	public function getId() {
		return '';
	}

	public function destroy() {
		$this->data = array();

		return true;
	}
}
?>
