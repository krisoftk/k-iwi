<?php
class ModelAdminUserUser extends Model {
	private function hashPassword($plain) {
		return array(
			'salt'     => '',
			'password' => Auth::hash_password($plain),
		);
	}

	public function addUser($data) {
		try {
			return $this->orm->transaction('krs_users', function ($orm) use ($data) {
				$hash = $this->hashPassword($data['password']);
				$registerDate = date('Y-m-d');

				$userId = $orm->table('krs_users')->insert(array(
					'FIRSTNAME'       => $data['firstname'],
					'LASTNAME'        => $data['lastname'],
					'USERNAME'        => $data['username'],
					'EMAIL'           => $data['email'],
					'SALT'            => $hash['salt'],
					'PASSWORD'        => $hash['password'],
					'REGISTER_DATA'   => $registerDate,
					'LAST_VISIT_DATA' => $registerDate,
					'ACTIVATION'      => $data['status'],
					'LANGUAGE'        => $this->language($data),
				));

				// an ID can come back (a partial restore, old MySQL versions after
				// a restart): the new user mustn't inherit a PIN, tag or API key
				// left by a deleted user with the same ID
				$this->deleteCredentials($userId);

				$this->saveUserGroups($userId, $data['usergroups']);
				$this->saveUserModule($userId, $data['module']);

				return $userId;
			});
		} catch (KPDOException $e) {
			$this->log->write($e);
		} catch (OrmException $e) {
			$this->log->write($e);
		}

		return false;
	}

	public function editUser($userId, $data) {
		try {
			$this->orm->transaction('krs_users', function ($orm) use ($userId, $data) {
				$row = array(
					'FIRSTNAME'  => $data['firstname'],
					'LASTNAME'   => $data['lastname'],
					'USERNAME'   => $data['username'],
					'EMAIL'      => $data['email'],
					'ACTIVATION' => $data['status'],
					'LANGUAGE'   => $this->language($data),
				);

				// The password is updated only if the field was filled in the
				// form: otherwise SALT/PASSWORD would be left with the hash of an
				// empty string at every user change.
				if (!empty($data['password'])) {
					$hash = $this->hashPassword($data['password']);
					$row['SALT'] = $hash['salt'];
					$row['PASSWORD'] = $hash['password'];
				}

				$orm->query('krs_users')->where('ID', $userId)->update($row);

				if (isset($data['usergroups'])) {
					$this->saveUserGroups($userId, $data['usergroups']);
				}

				if (isset($data['module'])) {
					$this->saveUserModule($userId, $data['module']);
				}
			});

			return true;
		} catch (KPDOException $e) {
			$this->log->write($e);
		} catch (OrmException $e) {
			$this->log->write($e);
		}

		return false;
	}

	private function saveUserGroups($userId, $groups) {
		$this->orm->query('krs_user_usergroup_map')->where('USER_ID', $userId)->delete();

		$rows = array();

		foreach (array_unique((array) $groups) as $groupId) {
			$rows[] = array('USER_ID' => $userId, 'GROUP_ID' => $groupId);
		}

		$this->orm->table('krs_user_usergroup_map')->insertMany($rows);
	}

	private function saveUserModule($userId, $moduleId) {
		$this->orm->query('krs_users_modules_map')->where('USER_ID', $userId)->delete();
		$this->orm->table('krs_users_modules_map')->insert(array('MODULE_ID' => $moduleId, 'USER_ID' => $userId));
	}

	public function deleteUser($userId) {
		$this->orm->transaction('krs_users', function ($orm) use ($userId) {
			// Also cleans up the mappings, otherwise orphan rows stay behind and make
			// the deleted user still look "assigned" to a group (e.g. they block
			// the deletion of the group in ModelAdminUserGroup::
			// getTotalUsersByGroupId()).
			$orm->query('krs_user_usergroup_map')->where('USER_ID', $userId)->delete();
			$orm->query('krs_users_modules_map')->where('USER_ID', $userId)->delete();

			$this->deleteCredentials($userId);

			$orm->query('krs_users')->where('ID', $userId)->delete();
		});
	}

	// "Default" in the form (empty value) is stored as NULL, like the users
	// who never chose and those of a deleted language (see
	// ModelAdminLocalisationLanguage).
	private function language($data) {
		return isset($data['language']) && $data['language'] !== '' ? $data['language'] : null;
	}

	// The other ways a user logs in: PIN / RFID tag (krs_users_auth) and API
	// keys, and the addresses they may log in from (krs_users_ip_rules).
	// Installations made before those tables may not have them yet: nothing
	// to delete there.
	private function deleteCredentials($userId) {
		foreach (array('krs_users_auth', 'krs_api_keys', 'krs_users_ip_rules') as $table) {
			if ($this->hasTable($table)) {
				$this->orm->query($table)->where('USER_ID', $userId)->delete();
			}
		}
	}

	// whether the installation has the IP access rules (tools/upgrade.php
	// adds them to the installations made before 2.0)
	public function hasIpAccess() {
		return $this->hasTable('krs_users_ip_rules');
	}

	// The IP access of the user (see Auth::auth_ip_allowed()): array('mode'
	// => 'all' | 'restricted', 'rules' => addresses and networks), null if
	// the installation doesn't have the rules. No enabled rules, or an "all"
	// rule, is 'all'.
	public function getIpAccess($userId) {
		if (!$this->hasIpAccess()) {
			return null;
		}

		$rows = $this->orm->query('krs_users_ip_rules')
			->select('TYPE', 'VALUE')
			->where('USER_ID', $userId)
			->where('ENABLED <>', 0)
			->orderBy('ID')
			->get();

		$all = true;
		$rules = array();

		foreach ($rows as $rule) {
			$type = strtolower(trim((string) $rule['TYPE']));

			if ($type === 'all') {
				return array('mode' => 'all', 'rules' => array());
			}

			$all = false;

			if ($type === 'single' || $type === 'cidr') {
				$rules[] = trim((string) $rule['VALUE']);
			}
		}

		return array('mode' => $all ? 'all' : 'restricted', 'rules' => $rules);
	}

	// Replaces the IP access of the user. 'all': one "all" rule (any
	// address: what K-iwi 2, which refuses users without rules, also
	// understands); 'restricted': one rule per address ("single") or network
	// ("cidr"), already checked by the controller. false if the installation
	// doesn't have the rules.
	public function setIpAccess($userId, $mode, array $rules) {
		if (!$this->hasIpAccess()) {
			return false;
		}

		if ($mode !== 'restricted') {
			$rules = array('');
		}

		$createdDate = (int) date('Ymd');
		$createdTime = date('H:i:s') . ':' . sprintf('%03d', (int) (microtime(true) * 1000) % 1000);
		$rows = array();

		foreach ($rules as $value) {
			$rows[] = array(
				'USER_ID'      => $userId,
				'TYPE'         => ($mode !== 'restricted') ? 'all' : ((strpos($value, '/') !== false) ? 'cidr' : 'single'),
				'VALUE'        => $value,
				'ENABLED'      => 1,
				'CREATED_DATE' => $createdDate,
				'CREATED_TIME' => $createdTime,
			);
		}

		$this->orm->transaction('krs_users_ip_rules', function ($orm) use ($userId, $rows) {
			$orm->query('krs_users_ip_rules')->where('USER_ID', $userId)->delete();
			$orm->table('krs_users_ip_rules')->insertMany($rows);
		});

		return true;
	}

	// a table registered and in the database (the ones of 2.0 may be missing)
	private function hasTable($table) {
		return $this->schema->hasTable($table) && $this->orm->schemaOf($table)->exists();
	}

	public function getUser($userId) {
		return $this->orm->query('krs_users')->where('ID', $userId)->first();
	}

	public function getUserByUsername($username) {
		return $this->orm->query('krs_users')->where('USERNAME', $username)->first();
	}

	public function getUsers($data = array()) {
		$query = $this->orm->query('krs_users');

		if (!empty($data['filter_autocomplete'])) {
			$needle = (string) $data['filter_autocomplete'];

			$query->whereAny(function ($q) use ($needle) {
				$q->where('FIRSTNAME CONTAINS', $needle)->where('LASTNAME CONTAINS', $needle)->where('USERNAME CONTAINS', $needle);
			});
		}

		$sortable = array('USERNAME', 'ACTIVATION', 'REGISTER_DATA');
		$sort = (isset($data['sort']) && in_array($data['sort'], $sortable, true)) ? $data['sort'] : 'USERNAME';
		$query->orderBy(array($sort => (isset($data['order']) && $data['order'] === 'DESC') ? 'DESC' : 'ASC'));

		if (isset($data['start']) || isset($data['limit'])) {
			$query->limit((!isset($data['limit']) || $data['limit'] < 1) ? 20 : (int) $data['limit'])
				->offset(max(0, isset($data['start']) ? (int) $data['start'] : 0));
		}

		return $query->get();
	}

	public function getTotalUsers() {
		return $this->orm->query('krs_users')->count();
	}

	public function getUserGroupByUserId($userId) {
		return $this->orm->query('krs_usergroups g')
			->join('krs_user_usergroup_map ug', 'ug.GROUP_ID', 'g.ID')
			->where('ug.USER_ID', $userId)
			->select('g.*')
			->get();
	}

	public function getModuleByUserId($userId) {
		// Each user has at most one associated module (saveUserModule writes a
		// single row), so a single row is correct here.
		return $this->orm->query('krs_users_modules_map um')
			->join('krs_modules m', 'm.ID', 'um.MODULE_ID')
			->where('um.USER_ID', $userId)
			->select('m.ID', 'm.NAME')
			->first();
	}
}
?>
