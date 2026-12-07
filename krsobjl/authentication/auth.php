<?php
class Auth {
	private $registry;
	private $session;
	private $log;
	private $config;
	private $attemptsDb = null;
	private $loginBlocked = false;
	
	public function __construct($registry) {
		$this->registry = $registry;
		$this->session = $registry->get('session');
		$this->log = $registry->get('log');
		$this->config = $registry->get('config');
	}
	
	// Password hashing with password_hash() (bcrypt today, whatever PHP picks
	// as its default tomorrow): slow to brute-force and with the salt inside
	// the hash, so the SALT column stays empty. The only place hashes are made.
	public static function hash_password($password) {
		return password_hash($password, PASSWORD_DEFAULT);
	}

	// Accepts both password_hash() hashes and those of earlier installations,
	// sha1(SALT . sha1(SALT . sha1(password))), which are converted at the
	// first successful login (see auth_check_user_login).
	private function verify_password($db_user, $password) {
		if (password_get_info($db_user['PASSWORD'])['algo']) {
			return password_verify($password, $db_user['PASSWORD']);
		}

		return hash_equals((string) $db_user['PASSWORD'], sha1($db_user['SALT'] . sha1($db_user['SALT'] . sha1($password))));
	}

	public function auth_check_user_login($username, $password) {
		$this->loginBlocked = false;

		if (!($db = UtilityDB::getDBfromTable("krs_users"))) {
			return false;
		}

		$ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';

		// Too many recent failures (see too_many_failures): the password
		// isn't even checked until the window has passed
		if ($this->too_many_failures($username, $ip)) {
			$this->loginBlocked = true;

			return false;
		}

		$stmt_user = $db->prepare("SELECT * FROM t:krs_users WHERE USERNAME = :username");
		$stmt_user->bindTable("krs_users", "krs_users");
		$stmt_user->bindParam(":username", $username, KPDO::TYPE_VARCHAR);
		$stmt_user->execute();

		$db_user = $stmt_user->fetch(KPDO::FETCH_ASSOC);

		// Request escapes the single quote too (&#039;) since 1.0: usernames
		// saved before kept a plain '. Same for the password, which was hashed
		// as it arrived: it is checked in the old form too and hashed again.
		$legacyQuote = false;

		if (!$db_user && strpos($username, '&#039;') !== false) {
			$legacy = str_replace('&#039;', "'", $username);

			$stmt_user->bindParam(":username", $legacy, KPDO::TYPE_VARCHAR);
			$stmt_user->execute();

			$db_user = $stmt_user->fetch(KPDO::FETCH_ASSOC);
			$username = $legacy;
		}

		if (!$db_user) {
			// Unknown user: a hash is computed anyway, so the response takes
			// the same time and doesn't reveal which usernames exist (bcrypt
			// makes the difference easy to measure).
			password_verify($password, '$2y$12$' . str_repeat('a', 53));

			$this->record_failed_login($username, $ip);

			return false;
		}

		$valid = $this->verify_password($db_user, $password);

		if (!$valid && strpos($password, '&#039;') !== false && $this->verify_password($db_user, str_replace('&#039;', "'", $password))) {
			$valid = true;
			$legacyQuote = true;
		}

		if ($username != $db_user['USERNAME'] || !$valid) {
			$this->record_failed_login($username, $ip);

			return false;
		}

		$this->clear_failed_logins($username, $ip);

		// user disabled by an admin (ACTIVATION) -> right credentials
		// but the login is refused anyway
		if (empty($db_user['ACTIVATION'])) {
			return false;
		}

		if ($legacyQuote || !password_get_info($db_user['PASSWORD'])['algo'] || password_needs_rehash($db_user['PASSWORD'], PASSWORD_DEFAULT)) {
			$hash = self::hash_password($password);
			$salt = '';

			$stmt_rehash = $db->prepare("UPDATE t:krs_users SET SALT = :salt, PASSWORD = :password WHERE ID = :id");
			$stmt_rehash->bindTable("krs_users", "krs_users");
			$stmt_rehash->bindParam(":salt", $salt, KPDO::TYPE_VARCHAR);
			$stmt_rehash->bindParam(":password", $hash, KPDO::TYPE_VARCHAR);
			$stmt_rehash->bindParam(":id", $db_user['ID'], KPDO::TYPE_INTEGER);
			$stmt_rehash->execute();
		}

		return $this->auth_get_details($db_user['ID']);
	}

	// true if the last auth_check_user_login was refused because of too many
	// failed attempts (the controllers show a different message)
	public function auth_login_blocked() {
		return $this->loginBlocked;
	}

	// Login attempt limit (brute force): after login_max_attempts failures
	// within login_lockout_minutes for the same username + IP pair, logins of
	// that pair are refused until the end of the window. The pair, and not the
	// IP alone, because behind a proxy every user comes from the same address;
	// and not the username alone, because anyone could lock someone else's
	// account.
	// Two wider limits, much higher, catch what the pair misses: one IP
	// trying many usernames (password spraying) and one username tried from
	// many IPs (distributed attack). The second can lock the account for
	// the window: it takes login_max_attempts_user failures, far more than
	// anyone types by mistake.
	private function too_many_failures($username, $ip) {
		return $this->count_failed_logins($username, $ip) >= $this->login_max_attempts()
			|| ($ip !== '' && $this->count_failed_logins(null, $ip) >= $this->login_limit('setting.login_max_attempts_ip', 50))
			|| $this->count_failed_logins($username, null) >= $this->login_limit('setting.login_max_attempts_user', 100);
	}

	private function login_limit($key, $default) {
		$value = $this->config ? (int) $this->config->get($key) : 0;

		return $value > 0 ? $value : $default;
	}

	private function login_max_attempts() {
		$value = $this->config ? (int) $this->config->get('setting.login_max_attempts') : 0;

		return $value > 0 ? $value : 5;
	}

	public function login_lockout_minutes() {
		$value = $this->config ? (int) $this->config->get('setting.login_lockout_minutes') : 0;

		return $value > 0 ? $value : 15;
	}

	// Table of the attempts, created on first use on installations made before
	// it existed (on new ones the installer creates it).
	private function login_attempts_db() {
		global $db;

		if ($this->attemptsDb === null) {
			UtilityDB::ensureTable($db, 'krs_login_attempts', array(
				array('ID',       KPDO::TYPE_INTEGER, null,  KPDO::PRIMARY_KEY|KPDO::NOT_NULL|KPDO::AUTO_INCREMENT),
				array('USERNAME', KPDO::TYPE_VARCHAR, '255', KPDO::NOT_NULL),
				array('IP',       KPDO::TYPE_VARCHAR, '255', KPDO::NOT_NULL),
				array('TIME',     KPDO::TYPE_INTEGER, null,  KPDO::NOT_NULL),
			));

			$this->attemptsDb = UtilityDB::getDBfromTable('krs_login_attempts');
		}

		return $this->attemptsDb;
	}

	// failures within the window; null = any username / any IP
	private function count_failed_logins($username, $ip) {
		$db = $this->login_attempts_db();
		$since = time() - $this->login_lockout_minutes() * 60;

		$stmt = $db->prepare("SELECT COUNT(*) AS TOTAL FROM t:krs_login_attempts WHERE TIME > :since"
			. ($username !== null ? " AND USERNAME = :username" : "")
			. ($ip !== null ? " AND IP = :ip" : ""));
		$stmt->bindTable("krs_login_attempts", "krs_login_attempts");
		$stmt->bindParam(":since", $since, KPDO::TYPE_INTEGER);

		if ($username !== null) {
			$stmt->bindParam(":username", $username, KPDO::TYPE_VARCHAR);
		}

		if ($ip !== null) {
			$stmt->bindParam(":ip", $ip, KPDO::TYPE_VARCHAR);
		}

		$stmt->execute();

		$row = $stmt->fetch(KPDO::FETCH_ASSOC);

		return $row ? (int) $row['TOTAL'] : 0;
	}

	private function record_failed_login($username, $ip) {
		$db = $this->login_attempts_db();
		$now = time();
		$expired = $now - $this->login_lockout_minutes() * 60;

		// cleanup: attempts outside the window are no longer needed
		$stmt = $db->prepare("DELETE FROM t:krs_login_attempts WHERE TIME <= :expired");
		$stmt->bindTable("krs_login_attempts", "krs_login_attempts");
		$stmt->bindParam(":expired", $expired, KPDO::TYPE_INTEGER);
		$stmt->execute();

		$stmt = $db->prepare("INSERT INTO t:krs_login_attempts (USERNAME, IP, TIME) VALUES (:username, :ip, :time)");
		$stmt->bindTable("krs_login_attempts", "krs_login_attempts");
		$stmt->bindParam(":username", $username, KPDO::TYPE_VARCHAR);
		$stmt->bindParam(":ip", $ip, KPDO::TYPE_VARCHAR);
		$stmt->bindParam(":time", $now, KPDO::TYPE_INTEGER);
		$stmt->execute();
	}

	private function clear_failed_logins($username, $ip) {
		$db = $this->login_attempts_db();

		$stmt = $db->prepare("DELETE FROM t:krs_login_attempts WHERE USERNAME = :username AND IP = :ip");
		$stmt->bindTable("krs_login_attempts", "krs_login_attempts");
		$stmt->bindParam(":username", $username, KPDO::TYPE_VARCHAR);
		$stmt->bindParam(":ip", $ip, KPDO::TYPE_VARCHAR);
		$stmt->execute();
	}

	// PIN and RFID tag: looked up by their hash, as there's no username to
	// pair them with. A short PIN has so few combinations that no hash
	// would resist offline: the protection is the limit on wrong attempts
	// from the same IP, as for passwords (code_login_blocked). Terminals
	// are often shared, so it's the per-IP limit, not the pair one.
	public function auth_check_user_pin($pin) {
		return $this->code_login($pin, 'PIN', '[pin]');
	}

	public function auth_check_user_rfid($tag) {
		return $this->code_login($tag, 'TAG', '[rfid]');
	}

	private function code_login($code, $column, $kind) {
		$this->loginBlocked = false;

		$ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';

		if ($this->count_failed_logins($kind, $ip) >= $this->login_limit('setting.login_max_attempts_ip', 50)) {
			$this->loginBlocked = true;

			return false;
		}

		$details = $this->find_user_by_code($code, $column);

		if (!$details) {
			$this->record_failed_login($kind, $ip);
		}

		return $details;
	}

	private function find_user_by_code($code, $column) {
		$hash = sha1($code);
	
		if (($db = UtilityDB::getDBfromTable("krs_users_auth"))) {
				
			$stmt_user = $db->prepare("SELECT * FROM t:krs_users_auth WHERE " . ($column === 'TAG' ? 'TAG' : 'PIN') . " = :hash");
			$stmt_user->bindTable("krs_users_auth", "krs_users_auth");
			$stmt_user->bindParam(":hash", $hash, KPDO::TYPE_VARCHAR);
				
			$stmt_user->execute();
				
			if (($db_user = $stmt_user->fetch(KPDO::FETCH_ASSOC))) {
				$details = $this->auth_get_details($db_user['USER_ID']);

				// same check as auth_check_user_login: a disabled user
				// can't get in with a PIN or a tag either
				if (empty($details['ACTIVATION'])) {
					return false;
				}

				return $details;
			} else {
				return false;
			}
		}
	}

	// Machine-to-machine calls (APIs, the scheduler's cron): the key isn't
	// stored in clear but as a SHA-256 hash in krs_api_keys. Looking up the
	// hash of a random 256-bit key leaks nothing through response times, so
	// no constant-time comparison is needed.
	public function auth_check_api_key($key) {
		if (!is_string($key) || strlen($key) < 32) {
			return false;
		}

		$hash = hash('sha256', $key);

		if (($db = UtilityDB::getDBfromTable("krs_api_keys"))) {

			$stmt_key = $db->prepare("SELECT * FROM t:krs_api_keys WHERE KEY_HASH = :hash AND ACTIVE = 1");
			$stmt_key->bindTable("krs_api_keys", "krs_api_keys");
			$stmt_key->bindParam(":hash", $hash, KPDO::TYPE_VARCHAR);
			$stmt_key->execute();

			if (($db_key = $stmt_key->fetch(KPDO::FETCH_ASSOC))) {
				$details = $this->auth_get_details($db_key['USER_ID']);

				// same check as auth_check_user_login: the key of a disabled
				// user is no longer valid
				if (empty($details['ACTIVATION'])) {
					return false;
				}

				$now = date('Y-m-d H:i:s');

				$stmt_used = $db->prepare("UPDATE t:krs_api_keys SET LAST_USED = :now WHERE ID = :id");
				$stmt_used->bindTable("krs_api_keys", "krs_api_keys");
				$stmt_used->bindParam(":now", $now, KPDO::TYPE_VARCHAR);
				$stmt_used->bindParam(":id", $db_key['ID'], KPDO::TYPE_INTEGER);
				$stmt_used->execute();

				return $details;
			}
		}

		return false;
	}

	// Active user with the given username, with their groups, without any
	// password: only for the command line (tools/cli.php), where whoever runs
	// PHP on the server is already trusted (they can read config.ini).
	public function auth_get_active_user($username) {
		if (!is_string($username) || $username === '' || !($db = UtilityDB::getDBfromTable("krs_users"))) {
			return false;
		}

		$stmt_user = $db->prepare("SELECT ID FROM t:krs_users WHERE USERNAME = :username");
		$stmt_user->bindTable("krs_users", "krs_users");
		$stmt_user->bindParam(":username", $username, KPDO::TYPE_VARCHAR);
		$stmt_user->execute();

		$db_user = $stmt_user->fetch(KPDO::FETCH_ASSOC);

		if (!$db_user) {
			return false;
		}

		$details = $this->auth_get_details($db_user['ID']);

		// same check as the login and the API keys: a disabled user can't run
		return ($details && !empty($details['ACTIVATION'])) ? $details : false;
	}

	// Per-user IP access (krs_users_ip_rules, Admin > Users > IP access):
	// whether the user may work from the address of this request. That's
	// REMOTE_ADDR, already the real client's behind a proxy listed in
	// setting.trusted_proxies (see apply_trusted_proxies()): the X-Forwarded-*
	// headers of anyone else are never believed. Checked at the login, at
	// every request of a session and for every API key; not on the command
	// line, which has no address. $context only goes into the log line of a
	// refusal. If the rules can't be read the answer is no.
	public function auth_ip_allowed($user_id, $context = '') {
		$ip = isset($_SERVER['REMOTE_ADDR']) ? self::plain_ip((string) $_SERVER['REMOTE_ADDR']) : '';
		$rules = $this->ip_rules($user_id);

		$allowed = ($rules !== null) && self::ip_rules_allow($ip, $rules);

		if (!$allowed && $this->log) {
			$this->log->write('IP access: user #' . (int) $user_id . ' refused from ' . ($ip !== '' ? $ip : '(no address)') . ($context !== '' ? ' (' . $context . ')' : ''));
		}

		return $allowed;
	}

	// $rules: the enabled rules of a user, each array('TYPE' => ..., 'VALUE'
	// => ...). No rules, or an "all" rule: any address. Otherwise the address
	// must match a "single" (an IP) or "cidr" (IP/prefix) rule, IPv4 or IPv6;
	// malformed values and unknown types match nothing.
	public static function ip_rules_allow($ip, array $rules) {
		if (!$rules) {
			return true;
		}

		$networks = array();

		foreach ($rules as $rule) {
			$type = strtolower(trim((string) $rule['TYPE']));
			$value = trim((string) $rule['VALUE']);

			if ($type === 'all') {
				return true;
			}

			if (($type === 'single' || $type === 'cidr') && is_ip_network($value)) {
				$networks[] = $value;
			}
		}

		$ip = self::plain_ip((string) $ip);

		return $ip !== '' && ip_in_networks($ip, $networks);
	}

	// an IPv4 address written as IPv6 (::ffff:192.0.2.1, on dual-stack
	// servers) as plain IPv4, so the IPv4 rules match it
	private static function plain_ip($ip) {
		if (stripos($ip, '::ffff:') === 0 && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
			return substr($ip, 7);
		}

		return $ip;
	}

	// The enabled rules of the user, null if they can't be read. An
	// installation without the table (not upgraded to 2.0 yet) has none.
	private function ip_rules($user_id) {
		$schema = $this->registry ? $this->registry->get('schema') : null;

		if (!$schema || !$schema->hasTable('krs_users_ip_rules')) {
			return array();
		}

		try {
			$db = $schema->connectionFor('krs_users_ip_rules');

			if (!$db) {
				return null;
			}

			$user_id = (int) $user_id;

			$stmt = $db->prepare("SELECT TYPE, VALUE FROM t:krs_users_ip_rules WHERE USER_ID = :user_id AND ENABLED <> 0");
			$stmt->bindTable("krs_users_ip_rules", "krs_users_ip_rules");
			$stmt->bindParam(":user_id", $user_id, KPDO::TYPE_INTEGER);
			$stmt->execute();

			$rules = $stmt->fetchAll(KPDO::FETCH_ASSOC);

			return is_array($rules) ? $rules : array();
		} catch (KPDOException $e) {
			if ($this->log) {
				$this->log->write('IP access: krs_users_ip_rules can\'t be read (run tools/upgrade.php): ' . $e->getMessage());
			}

			return null;
		}
	}

	public function auth_get_details($user_id) {
		if (isset($user_id)) {
		
			if (($db = UtilityDB::getDBfromTable("krs_users"))) {
					
				$stmt_user = $db->prepare("SELECT * FROM t:krs_users WHERE ID = :id");
				$stmt_user->bindTable("krs_users", "krs_users");
				$stmt_user->bindParam(":id", $user_id, KPDO::TYPE_INTEGER);
				$stmt_user->execute();
		
				$user = $stmt_user->fetch(KPDO::FETCH_ASSOC);

				// deleted user: no details (before, an array with only GROUPS)
				if (!$user) {
					return false;
				}

				$user['GROUPS'] = $this->getGroups($user_id);
				return $user;
			}
		} else {
			return false;
		}
	}
	
	// Access levels of a program for a group (krs_progs_usergroups_map):
	// READ_ENABLED, WRITE_ENABLED and EXECUTION_ENABLED, the last one used as
	// "delete". $mode is a combination of these bits; 0 = any access.
	const PERM_READ = 4;
	const PERM_WRITE = 2;
	const PERM_DELETE = 1;

	// true if one of the user's groups has the program with at least the
	// levels in $mode. It used to require the flags to be exactly those of
	// $mode, so a group with every level failed a "read" check.
	public function auth_check_permission($user, $prog_id, $mode) {
		if (empty($user['GROUPS'])) {
			return false;
		}

		try {
			$db = UtilityDB::getDBfromTable("krs_progs_usergroups_map");

			$query = "SELECT * FROM t:krs_progs_usergroups_map WHERE PROG_ID = :prog_id AND GROUP_ID = :group_id";

			if ($mode & self::PERM_READ) {
				$query .= " AND READ_ENABLED = 1";
			}

			if ($mode & self::PERM_WRITE) {
				$query .= " AND WRITE_ENABLED = 1";
			}

			if ($mode & self::PERM_DELETE) {
				$query .= " AND EXECUTION_ENABLED = 1";
			}

			if (!$mode) {
				$query .= " AND (READ_ENABLED = 1 OR WRITE_ENABLED = 1 OR EXECUTION_ENABLED = 1)";
			}

			$stmt_permission = $db->prepare($query);
			$stmt_permission->bindTable("krs_progs_usergroups_map", "krs_progs_usergroups_map");
			$stmt_permission->bindParam(":prog_id", $prog_id, KPDO::TYPE_INTEGER);

			foreach ($user['GROUPS'] as $group) {
				$stmt_permission->bindParam("group_id", $group['ID'], KPDO::TYPE_INTEGER);
				$stmt_permission->execute();

				if ($stmt_permission->rowCount()) {
					return true;
				}
			}

			return false;
		} catch (KPDOException $e) {
			trigger_error($e);
			return false;
		}
	}
	
	// A user can use a module if at least one of their groups belongs to that
	// module (krs_usergroups_modules_map, the "Module" field of the group).
	// This is how administrators are told apart: the groups of the "admin"
	// module, like the Administrator group created by the installer.
	public function auth_check_module_access($user, $module_name) {
		if (empty($user['GROUPS'])) {
			return false;
		}

		try {
			$db = UtilityDB::getDBfromTable("krs_usergroups_modules_map");

			$stmt_access = $db->prepare("SELECT um.USERGROUP_ID FROM t:krs_usergroups_modules_map as um, t:krs_modules as m WHERE um.MODULE_ID = m.ID AND m.NAME = :module AND um.USERGROUP_ID = :group_id");
			$stmt_access->bindTable("krs_usergroups_modules_map", "krs_usergroups_modules_map");
			$stmt_access->bindTable("krs_modules", "krs_modules");
			$stmt_access->bindParam(":module", $module_name, KPDO::TYPE_VARCHAR);

			foreach ($user['GROUPS'] as $group) {
				$stmt_access->bindParam(":group_id", $group['ID'], KPDO::TYPE_INTEGER);
				$stmt_access->execute();

				if ($stmt_access->fetch(KPDO::FETCH_ASSOC)) {
					return true;
				}
			}

			return false;
		} catch (KPDOException $e) {
			trigger_error($e);
			return false;
		}
	}

	public function auth_check_user_and_timeout() {
		if (empty($this->session->data['user_id'])) {
			return true;
		} else {
			return $this->auth_check_timeout();
		}
	}
	
	private function auth_check_timeout() {
		if (!empty($this->session->data['time_start']) && $this->session->data['time_start'] <= (time() - (ini_get('session.gc_maxlifetime') / 2))) {
			return false;
		} else {
			return true;
		}
	}
	
	private function getGroups($user_id) {
		$groups = array();
		
		if (($db = UtilityDB::getDBfromTable("krs_usergroups"))) {
				
			$stmt_group = $db->prepare("
				SELECT g.* FROM t:krs_users as u, t:krs_usergroups as g, t:krs_user_usergroup_map as m WHERE
				u.ID = :id AND
				m.USER_ID = u.ID AND
				g.ID = m.GROUP_ID");
			$stmt_group->bindTable("krs_users", "krs_users");
			$stmt_group->bindTable("krs_usergroups", "krs_usergroups");
			$stmt_group->bindTable("krs_user_usergroup_map", "krs_user_usergroup_map");
			$stmt_group->bindParam("id", $user_id, KPDO::TYPE_INTEGER);
			$stmt_group->execute();
			
			while(($group = $stmt_group->fetch())) {
				$groups[] = $group;
			}
		}
		
		return $groups;
	}
	
	/* DEPRECATED DON'T USE auth_check_user */
	static function auth_check_user() {
		if (isset($this->session->data['user_id'])) {
			$user_id = $this->session->data['user_id'];
				
			if (($db = UtilityDB::getDBfromTable("krs_users"))) {
					
				$stmt_user = $db->prepare("SELECT * FROM t:krs_users WHERE ID = :id");
				$stmt_user->bindTable("krs_users", "krs_users");
				$stmt_user->bindParam(":id", $user_id, KPDO::TYPE_INTEGER);
				$stmt_user->execute();
	
				$user = $stmt_user->fetch(KPDO::FETCH_ASSOC);
				$user['GROUPS'] = $this->getGroups($user_id);
				return $user;
			}
		} else {
			return false;
		}
	}
	/* DEPRECATED DON'T USE auth_check_user */
}
?>
