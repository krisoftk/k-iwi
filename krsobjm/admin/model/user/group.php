<?php
class ModelAdminUserGroup extends Model {
	public function addUserGroup($data) {
		return $this->orm->transaction('krs_usergroups', function ($orm) use ($data) {
			$groupId = $orm->table('krs_usergroups')->insert(array('PARENT_ID' => 0, 'NAME' => $data['name']));

			$this->saveProgs($groupId, $data['progs']);
			$this->saveModule($groupId, $data['module']);

			return $groupId;
		});
	}

	public function editUserGroup($groupId, $data) {
		$this->orm->transaction('krs_usergroups', function ($orm) use ($groupId, $data) {
			$orm->query('krs_usergroups')->where('ID', $groupId)->update(array('NAME' => $data['name']));

			$this->saveProgs($groupId, $data['progs']);
			$this->saveModule($groupId, $data['module']);
		});
	}

	// $progs: program id => array('read' => 1, 'write' => 1, 'delete' => 1),
	// the levels ticked in the form (EXECUTION_ENABLED is "delete"). A
	// program with no level ticked isn't saved.
	private function saveProgs($groupId, $progs) {
		$this->orm->query('krs_progs_usergroups_map')->where('GROUP_ID', $groupId)->delete();

		$rows = array();

		foreach ((array) $progs as $id => $levels) {
			$progId = (int) $id;
			$read = empty($levels['read']) ? 0 : 1;
			$write = empty($levels['write']) ? 0 : 1;
			$delete = empty($levels['delete']) ? 0 : 1;

			if ($progId > 0 && ($read || $write || $delete)) {
				$rows[] = array('PROG_ID' => $progId, 'GROUP_ID' => $groupId, 'READ_ENABLED' => $read, 'WRITE_ENABLED' => $write, 'EXECUTION_ENABLED' => $delete);
			}
		}

		$this->orm->table('krs_progs_usergroups_map')->insertMany($rows);
	}

	private function saveModule($groupId, $moduleId) {
		$this->orm->query('krs_usergroups_modules_map')->where('USERGROUP_ID', $groupId)->delete();
		$this->orm->table('krs_usergroups_modules_map')->insert(array('MODULE_ID' => $moduleId, 'USERGROUP_ID' => $groupId));
	}

	// The mappings go too: left behind, a new group that got the same ID
	// back (a partial restore, old MySQL versions after a restart) would
	// silently inherit its module (e.g. admin access) and its permissions.
	public function deleteUserGroup($groupId) {
		$this->orm->transaction('krs_usergroups', function ($orm) use ($groupId) {
			foreach (array('krs_progs_usergroups_map' => 'GROUP_ID', 'krs_usergroups_modules_map' => 'USERGROUP_ID', 'krs_user_usergroup_map' => 'GROUP_ID') as $table => $column) {
				$orm->query($table)->where($column, $groupId)->delete();
			}

			$orm->query('krs_usergroups')->where('ID', $groupId)->delete();
		});
	}

	public function getUserGroup($id) {
		return $this->orm->query('krs_usergroups')->where('ID', $id)->first();
	}

	public function getUserGroups($data = array()) {
		$query = $this->orm->query('krs_usergroups g')
			->join('krs_usergroups_modules_map um', 'um.USERGROUP_ID', 'g.ID')
			->join('krs_modules m', 'm.ID', 'um.MODULE_ID')
			->select('g.*', 'm.NAME AS MODULE_NAME');

		$sortable = array('NAME', 'MODULE_NAME');
		$sort = (isset($data['sort']) && in_array($data['sort'], $sortable, true)) ? $data['sort'] : 'MODULE_NAME';
		$query->orderBy(array($sort => (isset($data['order']) && $data['order'] === 'DESC') ? 'DESC' : 'ASC'));

		if (isset($data['start']) || isset($data['limit'])) {
			$query->limit((!isset($data['limit']) || $data['limit'] < 1) ? 20 : (int) $data['limit'])
				->offset(max(0, isset($data['start']) ? (int) $data['start'] : 0));
		}

		return $query->get();
	}

	public function getTotalUserGroups() {
		return $this->orm->query('krs_usergroups')->count();
	}

	public function getProgByGroupId($id) {
		return $this->orm->query('krs_progs p')
			->join('krs_progs_usergroups_map pg', 'pg.PROG_ID', 'p.ID')
			->where('pg.GROUP_ID', $id)
			->select('p.*', 'pg.READ_ENABLED', 'pg.WRITE_ENABLED', 'pg.EXECUTION_ENABLED')
			->get();
	}

	public function getModuleByGroupId($id) {
		return $this->orm->query('krs_usergroups_modules_map um')
			->join('krs_modules m', 'm.ID', 'um.MODULE_ID')
			->where('um.USERGROUP_ID', $id)
			->select('m.ID', 'm.NAME')
			->first();
	}

	public function getTotalUsersByGroupId($id) {
		return $this->orm->query('krs_user_usergroup_map')->where('GROUP_ID', $id)->count();
	}
}
?>
