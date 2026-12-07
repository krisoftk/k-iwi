<?php
class ModelAdminUserUser extends Model {
	private function hashPassword($plain) {
		return array(
			'salt'     => '',
			'password' => Auth::hash_password($plain),
		);
	}

	public function addUser($data) {
		$db = UtilityDB::getDBfromTable('krs_users');

		try {
			$hash = $this->hashPassword($data['password']);
			$language = $this->hasLanguage($data);

			$stmt = $db->prepare('INSERT INTO t:users
				(FIRSTNAME, LASTNAME, USERNAME, EMAIL, SALT, PASSWORD, REGISTER_DATA, LAST_VISIT_DATA, ACTIVATION, LANGUAGE)
				VALUES
				(:firstname, :lastname, :username, :email, :salt, :password, :register_data, :last_visit_data, :activation, ' . ($language ? ':language' : 'NULL') . ')');
			$stmt->bindTable('users', 'krs_users');
			$stmt->bindParam('firstname', $data['firstname'], KPDO::TYPE_VARCHAR);
			$stmt->bindParam('lastname', $data['lastname'], KPDO::TYPE_VARCHAR);
			$stmt->bindParam('username', $data['username'], KPDO::TYPE_VARCHAR);
			$stmt->bindParam('email', $data['email'], KPDO::TYPE_VARCHAR);
			$stmt->bindParam('salt', $hash['salt'], KPDO::TYPE_VARCHAR);
			$stmt->bindParam('password', $hash['password'], KPDO::TYPE_VARCHAR);
			$registerDate = date('Y-m-d');
			$stmt->bindParam('register_data', $registerDate, KPDO::TYPE_VARCHAR);
			$stmt->bindParam('last_visit_data', $registerDate, KPDO::TYPE_VARCHAR);
			$stmt->bindParam('activation', $data['status'], KPDO::TYPE_VARCHAR);

			if ($language) {
				$stmt->bindParam('language', $data['language'], KPDO::TYPE_VARCHAR);
			}

			$stmt->execute();

			$userId = $db->lastInsertId();

			// an ID can come back (a partial restore, old MySQL versions after
			// a restart): the new user mustn't inherit a PIN, tag or API key
			// left by a deleted user with the same ID
			$this->deleteCredentials($db, $userId);

			$this->saveUserGroups($db, $userId, $data['usergroups']);
			$this->saveUserModule($db, $userId, $data['module']);

			return $userId;
		} catch (KPDOException $e) {
			$this->log->write($e);

			return false;
		}
	}

	public function editUser($userId, $data) {
		$db = UtilityDB::getDBfromTable('krs_users');

		try {
			$language = $this->hasLanguage($data);

			$stmt = $db->prepare('UPDATE t:users
				SET FIRSTNAME = :firstname, LASTNAME = :lastname, USERNAME = :username, EMAIL = :email, ACTIVATION = :activation, LANGUAGE = ' . ($language ? ':language' : 'NULL') . '
				WHERE ID = :id');
			$stmt->bindTable('users', 'krs_users');
			$stmt->bindParam('firstname', $data['firstname'], KPDO::TYPE_VARCHAR);
			$stmt->bindParam('lastname', $data['lastname'], KPDO::TYPE_VARCHAR);
			$stmt->bindParam('username', $data['username'], KPDO::TYPE_VARCHAR);
			$stmt->bindParam('email', $data['email'], KPDO::TYPE_VARCHAR);
			$stmt->bindParam('activation', $data['status'], KPDO::TYPE_VARCHAR);

			if ($language) {
				$stmt->bindParam('language', $data['language'], KPDO::TYPE_VARCHAR);
			}

			$stmt->bindParam('id', $userId, KPDO::TYPE_VARCHAR);
			$stmt->execute();

			// The password is updated only if the field was filled in the
			// form: otherwise SALT/PASSWORD would be left with the hash of an
			// empty string at every user change.
			if (!empty($data['password'])) {
				$hash = $this->hashPassword($data['password']);

				$stmtPassword = $db->prepare('UPDATE t:users SET SALT = :salt, PASSWORD = :password WHERE ID = :id');
				$stmtPassword->bindTable('users', 'krs_users');
				$stmtPassword->bindParam('salt', $hash['salt'], KPDO::TYPE_VARCHAR);
				$stmtPassword->bindParam('password', $hash['password'], KPDO::TYPE_VARCHAR);
				$stmtPassword->bindParam('id', $userId, KPDO::TYPE_VARCHAR);
				$stmtPassword->execute();
			}

			if (isset($data['usergroups'])) {
				$this->saveUserGroups($db, $userId, $data['usergroups']);
			}

			if (isset($data['module'])) {
				$this->saveUserModule($db, $userId, $data['module']);
			}

			return true;
		} catch (KPDOException $e) {
			$this->log->write($e);

			return false;
		}
	}

	private function saveUserGroups($db, $userId, $groups) {
		$stmt = $db->prepare('DELETE FROM t:user_usergroup_map WHERE USER_ID = :user_id');
		$stmt->bindTable('user_usergroup_map', 'krs_user_usergroup_map');
		$stmt->bindParam('user_id', $userId, KPDO::TYPE_VARCHAR);
		$stmt->execute();

		$groupId = '';
		$stmt = $db->prepare('INSERT INTO t:user_usergroup_map (USER_ID, GROUP_ID) VALUES (:user_id, :group_id)');
		$stmt->bindTable('user_usergroup_map', 'krs_user_usergroup_map');
		$stmt->bindParam('user_id', $userId, KPDO::TYPE_INTEGER);
		$stmt->bindParam('group_id', $groupId, KPDO::TYPE_INTEGER);

		foreach (array_unique($groups) as $groupId) {
			$stmt->execute();
		}
	}

	private function saveUserModule($db, $userId, $moduleId) {
		$stmt = $db->prepare('DELETE FROM t:users_modules_map WHERE USER_ID = :user_id');
		$stmt->bindTable('users_modules_map', 'krs_users_modules_map');
		$stmt->bindParam('user_id', $userId, KPDO::TYPE_VARCHAR);
		$stmt->execute();

		$stmt = $db->prepare('INSERT INTO t:users_modules_map (MODULE_ID, USER_ID) VALUES (:module_id, :user_id)');
		$stmt->bindTable('users_modules_map', 'krs_users_modules_map');
		$stmt->bindParam('user_id', $userId, KPDO::TYPE_INTEGER);
		$stmt->bindParam('module_id', $moduleId, KPDO::TYPE_INTEGER);
		$stmt->execute();
	}

	public function deleteUser($userId) {
		$db = UtilityDB::getDBfromTable('krs_users');

		// Also cleans up the mappings, otherwise orphan rows stay behind and make
		// the deleted user still look "assigned" to a group (e.g. they block
		// the deletion of the group in ModelAdminUserGroup::
		// getTotalUsersByGroupId()).
		$stmt = $db->prepare('DELETE FROM t:user_usergroup_map WHERE USER_ID = :user_id');
		$stmt->bindTable('user_usergroup_map', 'krs_user_usergroup_map');
		$stmt->bindParam('user_id', $userId, KPDO::TYPE_VARCHAR);
		$stmt->execute();

		$stmt = $db->prepare('DELETE FROM t:users_modules_map WHERE USER_ID = :user_id');
		$stmt->bindTable('users_modules_map', 'krs_users_modules_map');
		$stmt->bindParam('user_id', $userId, KPDO::TYPE_VARCHAR);
		$stmt->execute();

		$this->deleteCredentials($db, $userId);

		$stmt = $db->prepare('DELETE FROM t:users WHERE ID = :id');
		$stmt->bindTable('users', 'krs_users');
		$stmt->bindParam('id', $userId, KPDO::TYPE_VARCHAR);
		$stmt->execute();
	}

	// "Default" in the form (empty value) is stored as NULL, like the users
	// who never chose and those of a deleted language (see
	// ModelAdminLocalisationLanguage): KPDO would turn null into ''.
	private function hasLanguage($data) {
		return isset($data['language']) && $data['language'] !== '';
	}

	// The other ways a user logs in: PIN / RFID tag (krs_users_auth) and API
	// keys, and the addresses they may log in from (krs_users_ip_rules).
	// Installations made before those tables may not have them yet: nothing
	// to delete there.
	private function deleteCredentials($db, $userId) {
		foreach (array('krs_users_auth', 'krs_api_keys', 'krs_users_ip_rules') as $table) {
			try {
				$stmt = $db->prepare('DELETE FROM t:credentials WHERE USER_ID = :user_id');
				$stmt->bindTable('credentials', $table);
				$stmt->bindParam('user_id', $userId, KPDO::TYPE_INTEGER);
				$stmt->execute();
			} catch (KPDOException $e) {
				// table missing
			}
		}
	}

	// whether the installation has the IP access rules (tools/upgrade.php
	// adds them to the installations made before 2.0)
	public function hasIpAccess() {
		return $this->ipRulesDb() !== null;
	}

	// The IP access of the user (see Auth::auth_ip_allowed()): array('mode'
	// => 'all' | 'restricted', 'rules' => addresses and networks), null if
	// the installation doesn't have the rules. No enabled rules, or an "all"
	// rule, is 'all'.
	public function getIpAccess($userId) {
		$db = $this->ipRulesDb();

		if (!$db) {
			return null;
		}

		$stmt = $db->prepare("SELECT TYPE, VALUE FROM t:ip_rules WHERE USER_ID = :user_id AND ENABLED <> 0 ORDER BY ID");
		$stmt->bindTable('ip_rules', 'krs_users_ip_rules');
		$stmt->bindParam('user_id', $userId, KPDO::TYPE_INTEGER);
		$stmt->execute();

		$all = true;
		$rules = array();

		while (($rule = $stmt->fetch(KPDO::FETCH_ASSOC))) {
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
		$db = $this->ipRulesDb();

		if (!$db) {
			return false;
		}

		$stmt = $db->prepare('DELETE FROM t:ip_rules WHERE USER_ID = :user_id');
		$stmt->bindTable('ip_rules', 'krs_users_ip_rules');
		$stmt->bindParam('user_id', $userId, KPDO::TYPE_INTEGER);
		$stmt->execute();

		if ($mode !== 'restricted') {
			$rules = array('');
		}

		$type = '';
		$value = '';
		$enabled = 1;
		$createdDate = (int) date('Ymd');
		$createdTime = date('H:i:s') . ':' . sprintf('%03d', (int) (microtime(true) * 1000) % 1000);

		$stmt = $db->prepare('INSERT INTO t:ip_rules (USER_ID, TYPE, VALUE, ENABLED, CREATED_DATE, CREATED_TIME) VALUES (:user_id, :type, :value, :enabled, :created_date, :created_time)');
		$stmt->bindTable('ip_rules', 'krs_users_ip_rules');
		$stmt->bindParam('user_id', $userId, KPDO::TYPE_INTEGER);
		$stmt->bindParam('type', $type, KPDO::TYPE_VARCHAR);
		$stmt->bindParam('value', $value, KPDO::TYPE_VARCHAR);
		$stmt->bindParam('enabled', $enabled, KPDO::TYPE_INTEGER);
		$stmt->bindParam('created_date', $createdDate, KPDO::TYPE_INTEGER);
		$stmt->bindParam('created_time', $createdTime, KPDO::TYPE_VARCHAR);

		foreach ($rules as $value) {
			$type = ($mode !== 'restricted') ? 'all' : ((strpos($value, '/') !== false) ? 'cidr' : 'single');
			$stmt->execute();
		}

		return true;
	}

	// the connection of krs_users_ip_rules, null if it isn't registered
	private function ipRulesDb() {
		$schema = $this->schema;

		return ($schema && $schema->hasTable('krs_users_ip_rules')) ? $schema->connectionFor('krs_users_ip_rules') : null;
	}

	public function getUser($userId) {
		$db = UtilityDB::getDBfromTable('krs_users');
		$stmt = $db->prepare('SELECT * FROM t:users WHERE ID = :id');
		$stmt->bindTable('users', 'krs_users');
		$stmt->bindParam('id', $userId, KPDO::TYPE_VARCHAR);
		$stmt->execute();

		return $stmt->fetch();
	}

	public function getUserByUsername($username) {
		$db = UtilityDB::getDBfromTable('krs_users');
		$stmt = $db->prepare('SELECT * FROM t:users WHERE USERNAME = :username');
		$stmt->bindTable('users', 'krs_users');
		$stmt->bindParam('username', $username, KPDO::TYPE_VARCHAR);
		$stmt->execute();

		return $stmt->fetch();
	}

	public function getUsers($data = array()) {
		$db = UtilityDB::getDBfromTable('krs_users');

		$sql = 'SELECT * FROM t:users';

		// search text always as a parameter: it used to go into the query as it
		// was (and without quotes, so the query didn't even work)
		if (!empty($data['filter_autocomplete'])) {
			$sql .= " WHERE (FIRSTNAME LIKE :needle OR LASTNAME LIKE :needle OR USERNAME LIKE :needle)";
		}

		$sortable = array('USERNAME', 'ACTIVATION', 'REGISTR_DATA');
		$sql .= ' ORDER BY ' . ((isset($data['sort']) && in_array($data['sort'], $sortable)) ? $data['sort'] : 'USERNAME');
		$sql .= (isset($data['order']) && $data['order'] === 'DESC') ? ' DESC' : ' ASC';

		$stmt = $db->prepare($sql);
		$stmt->bindTable('users', 'krs_users');

		if (!empty($data['filter_autocomplete'])) {
			$needle = '%' . $data['filter_autocomplete'] . '%';
			$stmt->bindParam('needle', $needle, KPDO::TYPE_VARCHAR);
		}

		if (isset($data['start']) || isset($data['limit'])) {
			$start = max(0, (int) $data['start']);
			$limit = ($data['limit'] < 1) ? 20 : $data['limit'];

			$stmt->limit($start, $limit);
		}

		$stmt->execute();

		return $stmt->fetchAll();
	}

	public function getTotalUsers() {
		$db = UtilityDB::getDBfromTable('krs_users');
		$stmt = $db->prepare('SELECT COUNT(*) AS total FROM t:users');
		$stmt->bindTable('users', 'krs_users');
		$stmt->execute();

		$row = $stmt->fetch();

		return $row['total'];
	}

	public function getUserGroupByUserId($userId) {
		$db = UtilityDB::getDBfromTable('krs_usergroups');
		$stmt = $db->prepare('SELECT g.* FROM t:usergroups, t:user_usergroup_map WHERE g.ID = ug.GROUP_ID AND ug.USER_ID = :user_id');
		$stmt->bindTable('usergroups', 'krs_usergroups', 'g');
		$stmt->bindTable('user_usergroup_map', 'krs_user_usergroup_map', 'ug');
		$stmt->bindParam('user_id', $userId, KPDO::TYPE_INTEGER);
		$stmt->execute();

		return $stmt->fetchAll();
	}

	public function getModuleByUserId($userId) {
		$db = UtilityDB::getDBfromTable('krs_users_modules_map');
		$stmt = $db->prepare('SELECT m.ID, m.NAME FROM t:users_modules, t:modules WHERE um.USER_ID = :id AND um.MODULE_ID = m.ID');
		$stmt->bindTable('modules', 'krs_modules', 'm');
		$stmt->bindTable('users_modules', 'krs_users_modules_map', 'um');
		$stmt->bindParam('id', $userId, KPDO::TYPE_VARCHAR);
		$stmt->execute();

		// Each user has at most one associated module (saveUserModule writes a
		// single row), so a single row is correct here.
		return $stmt->fetch();
	}
}
?>
