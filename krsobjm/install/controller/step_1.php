<?php
class ControllerInstallStep1 extends Controller {
	// cookie holding the form's token (double submit: a page of another site
	// can't read it, so it can't post the form for whoever has it open)
	const TOKEN_COOKIE = 'kiwi_install';

	private $error = array();

	public function index() {
		// Second lock after the one of krsobjp/install/index.php: this
		// controller must never run on an installation (it would insert the
		// base data again), whatever the way it is reached. Same criterion:
		// the installation has an address.
		if (kiwi_installation_urls() !== null) {
			http_response_code(403);

			$this->response->setOutput('K-iwi is already installed.');

			return;
		}

		// The address of the installation is written once, from this request
		// (the Host header): it must be a plain host name, or config/installed.ini
		// would hold whatever the request sent.
		if (!is_host_name((string) parse_url(HTTP_SERVER, PHP_URL_HOST) . (parse_url(HTTP_SERVER, PHP_URL_PORT) ? ':' . parse_url(HTTP_SERVER, PHP_URL_PORT) : '')) || !kiwi_valid_base_url(HTTP_SERVER)) {
			http_response_code(400);

			$this->response->setOutput('Open the installer with the host name of the installation (e.g. http://www.example.com/install/index.php).');

			return;
		}

		$blocked = false;
		$this->data['requirements'] = $this->requirements($blocked);
		$this->data['blocked'] = $blocked;

		$form = $this->form();

		if ($this->request->server['REQUEST_METHOD'] === 'POST' && !$blocked) {
			if (!$this->validToken()) {
				$this->error['warning'] = 'The form has expired: send it again.';
			} elseif ($this->validate($form)) {
				$error = $this->run($form);

				if ($error === '') {
					$this->done($form);

					return;
				}

				$this->error['warning'] = $error;
			} else {
				$this->error['warning'] = 'Please check the highlighted fields.';
			}
		}

		$this->data['form'] = array();

		foreach ($form as $key => $value) {
			// the passwords are never sent back to the page
			$this->data['form'][$key] = in_array($key, array('db_password', 'admin_password', 'admin_confirm')) ? '' : htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
		}

		$this->data['error'] = $this->error;
		$this->data['token'] = $this->token();
		$this->data['address'] = htmlspecialchars(HTTP_SERVER, ENT_QUOTES, 'UTF-8');
		$this->data['action'] = htmlspecialchars(PUBLIC_PATH . 'install/index.php', ENT_QUOTES, 'UTF-8');
		$this->data['done'] = false;

		$this->template = 'install/view/themes/default/step_1.tpl';

		$this->response->setOutput($this->render());
	}

	// What the server must offer; $blocked: something that stops the installation
	private function requirements(&$blocked) {
		$list = array();

		$add = function ($text, $ok, $blocking) use (&$list, &$blocked) {
			$list[] = array('text' => $text, 'ok' => $ok, 'blocking' => $blocking);

			if (!$ok && $blocking) {
				$blocked = true;
			}
		};

		$add('PHP 8.0 or later (this server: ' . PHP_VERSION . ')', version_compare(PHP_VERSION, '8.0.0', '>='), true);
		// one of the two is needed: without pdo_odbc, mysqli is required
		$add('PHP extension mysqli, for MySQL / MariaDB', extension_loaded('mysqli'), !extension_loaded('pdo_odbc'));
		$add('PHP extension pdo_odbc, only for a database reached through ODBC', extension_loaded('pdo_odbc'), false);
		$add('PHP extensions zlib and iconv (ZIP, spreadsheets, PDF)', extension_loaded('zlib') && extension_loaded('iconv'), false);

		// config/ receives local.ini and installed.ini, logs/ the error log
		foreach (array('config' => true, 'logs' => true, 'sessions' => false, 'backup' => false) as $dir => $blocking) {
			$add('Folder ' . $dir . '/ writable by the web server', is_dir(DIR_BASE . $dir) && is_writable(DIR_BASE . $dir), $blocking);
		}

		if (is_file(DIR_CONFIG . 'local.ini')) {
			$add('config/local.ini writable by the web server', is_writable(DIR_CONFIG . 'local.ini'), true);
		}

		return $list;
	}

	// The values of the form: those posted, or the starting ones
	private function form() {
		$https = (!empty($this->request->server['HTTPS']) && $this->request->server['HTTPS'] !== 'off');

		$form = array(
			'db_driver'         => $this->config->get('database.driver') ?: 'mysql',
			'db_host'           => $this->config->get('database.host') ?: 'localhost',
			'db_port'           => (string) $this->config->get('database.port'),
			'db_user'           => '',
			'db_password'       => '',
			'db_name'           => $this->config->get('database.name') ?: 'kiwi',
			'db_create'         => '0',
			'title_application' => $this->config->get('framework.title_application') ?: 'K-iwi',
			'language'          => $this->config->get('setting.language') === 'it_IT' ? 'it_IT' : 'en_GB',
			'use_ssl'           => $https ? '1' : '0',
			'admin_username'    => 'admin',
			'admin_firstname'   => '',
			'admin_lastname'    => '',
			'admin_email'       => '',
			'admin_password'    => '',
			'admin_confirm'     => '',
		);

		if ($this->request->server['REQUEST_METHOD'] === 'POST') {
			foreach ($form as $key => $value) {
				$posted = isset($this->request->post[$key]) && is_string($this->request->post[$key])
					// Request passes everything through htmlspecialchars
					? html_entity_decode($this->request->post[$key], ENT_QUOTES, 'UTF-8')
					: '';

				// checkboxes: missing = not ticked
				$form[$key] = in_array($key, array('db_create', 'use_ssl')) ? ($posted === '1' ? '1' : '0') : (in_array($key, array('db_password', 'admin_password', 'admin_confirm')) ? $posted : trim($posted));
			}
		}

		return $form;
	}

	private function token() {
		$token = $this->cookieToken();

		if ($token === '') {
			$token = bin2hex(random_bytes(16));
		}

		setcookie(self::TOKEN_COOKIE, $token, array(
			'path'     => PUBLIC_PATH . 'install/',
			'httponly' => true,
			'samesite' => 'Strict',
			'secure'   => (!empty($this->request->server['HTTPS']) && $this->request->server['HTTPS'] !== 'off'),
		));

		return $token;
	}

	private function cookieToken() {
		return (isset($_COOKIE[self::TOKEN_COOKIE]) && is_string($_COOKIE[self::TOKEN_COOKIE]) && preg_match('/^[0-9a-f]{32}$/', $_COOKIE[self::TOKEN_COOKIE])) ? $_COOKIE[self::TOKEN_COOKIE] : '';
	}

	private function validToken() {
		$posted = isset($this->request->post['token']) && is_string($this->request->post['token']) ? $this->request->post['token'] : '';

		return $this->cookieToken() !== '' && hash_equals($this->cookieToken(), $posted);
	}

	private function validate($form) {
		$length = function ($value) {
			return utf8_strlen($value);
		};

		if (!in_array($form['db_driver'], array('mysql', 'odbc'), true)) {
			$this->error['db_driver'] = 'Choose MySQL / MariaDB or ODBC.';
		} elseif ($form['db_driver'] === 'mysql' && !extension_loaded('mysqli')) {
			$this->error['db_driver'] = 'The PHP extension mysqli is missing on this server.';
		} elseif ($form['db_driver'] === 'odbc' && !extension_loaded('pdo_odbc')) {
			$this->error['db_driver'] = 'The PHP extension pdo_odbc is missing on this server.';
		}

		foreach (array('db_host' => 'the server', 'db_user' => 'the user', 'db_name' => 'the database') as $key => $what) {
			if ($form[$key] === '') {
				$this->error[$key] = 'Enter ' . $what . '.';
			}
		}

		if ($form['db_port'] !== '' && (!ctype_digit($form['db_port']) || (int) $form['db_port'] < 1 || (int) $form['db_port'] > 65535)) {
			$this->error['db_port'] = 'A number from 1 to 65535, or empty for the default port.';
		}

		if ($form['db_create'] === '1' && !preg_match('/^[A-Za-z0-9_]{1,64}$/', $form['db_name'])) {
			$this->error['db_name'] = 'To create it, the name can have only letters, digits and _ (at most 64).';
		}

		if ($form['title_application'] === '' || $length($form['title_application']) > 100) {
			$this->error['title_application'] = 'Enter a name, at most 100 characters.';
		}

		if (!in_array($form['language'], array('en_GB', 'it_IT'), true)) {
			$this->error['language'] = 'Choose a language.';
		}

		if ($length($form['admin_username']) < 3 || $length($form['admin_username']) > 20) {
			$this->error['admin_username'] = 'From 3 to 20 characters.';
		}

		foreach (array('admin_firstname' => 'first name', 'admin_lastname' => 'last name') as $key => $what) {
			if ($length($form[$key]) < 1 || $length($form[$key]) > 32) {
				$this->error[$key] = 'Enter the ' . $what . ', at most 32 characters.';
			}
		}

		if (!filter_var($form['admin_email'], FILTER_VALIDATE_EMAIL) || strlen($form['admin_email']) > 96) {
			$this->error['admin_email'] = 'Enter a valid email address.';
		}

		// same rule as Admin > Users; 72 bytes: beyond that bcrypt ignores the rest
		if ($length($form['admin_password']) < 8 || strlen($form['admin_password']) > 72) {
			$this->error['admin_password'] = 'From 8 to 72 characters.';
		} elseif (strtolower($form['admin_password']) === 'admin' || $form['admin_password'] === $form['admin_username']) {
			$this->error['admin_password'] = 'Choose a password that is not the user name.';
		}

		if ($form['admin_password'] !== $form['admin_confirm']) {
			$this->error['admin_confirm'] = 'The two passwords are different.';
		}

		// what goes in config/local.ini must read back the same
		foreach ($this->localValues($form) as $key => $value) {
			if (preg_match('/["\x00-\x1f\x7f]/', $value) || strpos($value, '${') !== false || substr($value, -1) === '\\') {
				$field = array_search($key, $this->localKeys());
				$this->error[$field] = 'Double quotes, ${ and a final \\ can\'t be saved in config/local.ini.';
			}
		}

		return !$this->error;
	}

	// form field => key of config/local.ini
	private function localKeys() {
		return array(
			'db_driver'         => 'database.driver',
			'db_host'           => 'database.host',
			'db_port'           => 'database.port',
			'db_user'           => 'database.user',
			'db_password'       => 'database.password',
			'db_name'           => 'database.name',
			'title_application' => 'framework.title_application',
			'language'          => 'setting.language',
			'use_ssl'           => 'setting.use_ssl',
		);
	}

	private function localValues($form) {
		$values = array();

		foreach ($this->localKeys() as $field => $key) {
			$values[$key] = (string) $form[$field];
		}

		return $values;
	}

	// The installation: '' if it went well, otherwise the reason (nothing
	// is left behind: no tables, no files)
	private function run($form) {
		$driver = $form['db_driver'];
		$error = KPDO::testConnection($driver, $form['db_host'], $form['db_port'], $form['db_user'], $form['db_password'], $form['db_name']);

		// the database doesn't exist (or can't be opened): created if asked
		if ($error !== '' && $form['db_create'] === '1' && $driver === 'mysql' && KPDO::testConnection($driver, $form['db_host'], $form['db_port'], $form['db_user'], $form['db_password']) === '') {
			try {
				$server = new KPDO($driver, $form['db_host'], $form['db_port'], $form['db_user'], $form['db_password']);
				$server->exec('CREATE DATABASE IF NOT EXISTS `' . $form['db_name'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
				$server->disconnect();
			} catch (Throwable $e) {
				return 'The database ' . htmlspecialchars($form['db_name'], ENT_QUOTES, 'UTF-8') . ' could not be created: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '. Create it yourself, or with a user allowed to create databases.';
			}

			$error = KPDO::testConnection($driver, $form['db_host'], $form['db_port'], $form['db_user'], $form['db_password'], $form['db_name']);
		}

		if ($error !== '') {
			return 'The connection to the database failed: ' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8');
		}

		$db = new KPDO($driver, $form['db_host'], $form['db_port'], $form['db_user'], $form['db_password'], $form['db_name']);

		// an existing installation is never overwritten (its installed.ini
		// could have been lost)
		if ($this->kiwiTables($db, $driver)) {
			return 'The database ' . htmlspecialchars($form['db_name'], ENT_QUOTES, 'UTF-8') . ' already holds K-iwi tables (krs_...). Choose an empty database; to update an existing installation use tools/upgrade.php.';
		}

		$this->db = $db;

		foreach ($this->localValues($form) as $key => $value) {
			$this->config->set($key, $value);
		}

		try {
			$this->install($form);

			if (!$this->writeLocal($form)) {
				throw new RuntimeException('config/local.ini could not be written');
			}

			if (!$this->writeInstalled()) {
				@unlink(DIR_CONFIG . 'local.ini');

				throw new RuntimeException('config/installed.ini could not be written');
			}
		} catch (Throwable $e) {
			$this->dropTables($db, $driver);

			return 'The installation failed and was undone: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
		}

		return '';
	}

	// the krs_ tables in the database (MySQL: listed; ODBC: krs_users tried)
	private function kiwiTables($db, $driver) {
		if ($driver === 'mysql') {
			return (bool) $this->mysqlKiwiTables($db);
		}

		try {
			$db->query('SELECT COUNT(*) FROM krs_users');

			return true;
		} catch (Throwable $e) {
			return false;
		}
	}

	private function mysqlKiwiTables($db) {
		$stmt = $db->prepare("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'krs\\_%'");
		$stmt->execute();

		$tables = array();

		while (($row = $stmt->fetch(KPDO::FETCH_NUM))) {
			$tables[] = $row[0];
		}

		return $tables;
	}

	// After a failure: the database had no krs_ table before (checked by
	// run()), so all of them were made by this attempt
	private function dropTables($db, $driver) {
		if ($driver !== 'mysql') {
			return;
		}

		try {
			$db->exec('SET FOREIGN_KEY_CHECKS = 0');

			foreach ($this->mysqlKiwiTables($db) as $table) {
				$db->exec('DROP TABLE `' . str_replace('`', '``', $table) . '`');
			}

			$db->exec('SET FOREIGN_KEY_CHECKS = 1');
		} catch (Throwable $e) {
			// the message of run() already says the installation failed
		}
	}

	// config/local.ini: the settings of this installation over config.ini
	private function writeLocal($form) {
		$sections = array();

		foreach ($this->localValues($form) as $key => $value) {
			$sections[strstr($key, '.', true)][] = $key . ' = "' . $value . '"';
		}

		$output  = "; Written by the installer: the settings of this installation. They apply\n";
		$output .= "; over config/config.ini (same keys); Admin > Settings writes here too.\n";
		$output .= "; Not versioned: it holds the password of the database.\n";

		foreach ($sections as $section => $lines) {
			$output .= "\n[" . $section . "]\n" . implode("\n", $lines) . "\n";
		}

		// read back, the values must be the same
		$parsed = @parse_ini_string($output, false);

		foreach ($this->localValues($form) as $key => $value) {
			if (!is_array($parsed) || !isset($parsed[$key]) || (string) $parsed[$key] !== $value) {
				return false;
			}
		}

		if (file_put_contents(DIR_CONFIG . 'local.ini', $output, LOCK_EX) !== strlen($output)) {
			return false;
		}

		// it holds the password of the database: no access for the other
		// users of the server (owner, group and ACL stay as they are)
		@chmod(DIR_CONFIG . 'local.ini', fileperms(DIR_CONFIG . 'local.ini') & 0770);

		return true;
	}

	// config/installed.ini (not versioned): the URLs of the public folder,
	// read by krsobjl/system/globals.php. Its presence also marks the
	// installation as done, so it's written last. Paths aren't written
	// anywhere: they come from where the files are.
	private function writeInstalled() {
		$output  = "; Written by the installer: the address of this installation (the public\n";
		$output .= "; folder krsobjp/). Change it here if the site moves to another address.\n";
		$output .= "[installation]\n";
		$output .= 'installation.url_http = "' . HTTP_SERVER . '"' . "\n";
		$output .= 'installation.url_https = "' . HTTPS_SERVER . '"' . "\n";
		$output .= 'installation.date = "' . date('Y-m-d') . '"' . "\n";

		return file_put_contents(DIR_CONFIG . 'installed.ini', $output, LOCK_EX) === strlen($output);
	}

	private function done($form) {
		// the form's token is no longer needed
		setcookie(self::TOKEN_COOKIE, '', array('expires' => 1, 'path' => PUBLIC_PATH . 'install/'));

		$home = ($form['use_ssl'] === '1' ? HTTPS_SERVER : HTTP_SERVER);

		$this->data['done'] = true;
		$this->data['home'] = htmlspecialchars($home, ENT_QUOTES, 'UTF-8');
		$this->data['admin'] = htmlspecialchars($home . 'admin.php', ENT_QUOTES, 'UTF-8');
		$this->data['username'] = htmlspecialchars($form['admin_username'], ENT_QUOTES, 'UTF-8');

		$this->template = 'install/view/themes/default/step_1.tpl';

		$this->response->setOutput($this->render());
	}

	private function install($form) {
		$tables = array();
		$tables['krs_databases'] = array(
		array("ID", array(KPDO::TYPE_INTEGER), KPDO::NOT_NULL|KPDO::AUTO_INCREMENT|KPDO::PRIMARY_KEY),
		array("TYPE", array(KPDO::TYPE_VARCHAR, 45), KPDO::NOT_NULL),
		array("NAME", array(KPDO::TYPE_VARCHAR, 45), KPDO::NOT_NULL|KPDO::UNIQUE),
		array("IP", array(KPDO::TYPE_VARCHAR, 45), KPDO::NOT_NULL|KPDO::UNIQUE),
		array("PORT", array(KPDO::TYPE_VARCHAR, 5), KPDO::NOT_NULL|KPDO::UNIQUE),
		array("USERNAME", array(KPDO::TYPE_VARCHAR, 45), KPDO::NOT_NULL),
		// the password or where to find it: env:NAME, file:/path (see
		// UtilityDB::connectionPassword())
		array("PASSWORD", array(KPDO::TYPE_VARCHAR, 255), KPDO::NOT_NULL),
		array("MODULE_ID", array(KPDO::TYPE_INTEGER), KPDO::NOT_NULL|KPDO::UNIQUE),
		// 1: the framework's data layer doesn't write to this connection
		array("IS_READ_ONLY", array(KPDO::TYPE_SMALLINT)),
		// another name to find the connection by (SchemaRepository::databaseId())
		array("ALIAS", array(KPDO::TYPE_VARCHAR, 45)),
		// 0: turned off, nothing is opened to it (not the framework's own)
		array("IS_ACTIVE", array(KPDO::TYPE_SMALLINT), KPDO::NOT_NULL, 1),
		// the SQL the ORM writes for it: mysql, db2i (OrmDialect); empty =
		// the driver's
		array("DIALECT", array(KPDO::TYPE_VARCHAR, 20))
		);
		
		$tables['krs_tables'] = array(
		array("ID", array(KPDO::TYPE_INTEGER), KPDO::NOT_NULL|KPDO::AUTO_INCREMENT|KPDO::PRIMARY_KEY),
		array("NAME", array(KPDO::TYPE_VARCHAR, 45), KPDO::NOT_NULL|KPDO::UNIQUE),
		array("DATABASE_ID", array(KPDO::TYPE_INTEGER), KPDO::NOT_NULL),
		array("MODULE_ID", array(KPDO::TYPE_INTEGER), KPDO::NOT_NULL|KPDO::UNIQUE),
		// 1: the framework's data layer doesn't write to this table
		array("IS_READ_ONLY", array(KPDO::TYPE_SMALLINT)),
		// another name SchemaRepository::table() finds the table by
		array("ALIAS", array(KPDO::TYPE_VARCHAR, 45)),
		// 0: turned off, the ORM refuses it (not the krs_ tables)
		array("IS_ACTIVE", array(KPDO::TYPE_SMALLINT), KPDO::NOT_NULL, 1)
		);
		
		$tables['krs_types'] = array(
		array("ID", array(KPDO::TYPE_INTEGER), KPDO::NOT_NULL|KPDO::AUTO_INCREMENT|KPDO::PRIMARY_KEY),
		array("NAME", array(KPDO::TYPE_VARCHAR, 45), KPDO::NOT_NULL),
		array("PARAM", array(KPDO::TYPE_VARCHAR, 255)),
		// validation rules of every column of this type (see FieldSchema)
		array("BASE_VALIDATION", array(KPDO::TYPE_VARCHAR, 2048))
		);
		
		$tables['krs_fields'] = array(
		array("ID", array(KPDO::TYPE_INTEGER), KPDO::NOT_NULL|KPDO::AUTO_INCREMENT|KPDO::PRIMARY_KEY),
		array("NAME", array(KPDO::TYPE_VARCHAR, 45), KPDO::NOT_NULL|KPDO::UNIQUE),
		array("ATTRIBUTE", array(KPDO::TYPE_VARCHAR, 255)),
		array("TYPE_ID", array(KPDO::TYPE_INTEGER), KPDO::NOT_NULL),
		array("TABLE_ID", array(KPDO::TYPE_INTEGER), KPDO::NOT_NULL|KPDO::UNIQUE),
		// metadata the database doesn't know (see SchemaRepository): the table
		// and column this one refers to, validation rules
		array("REF_TABLE", array(KPDO::TYPE_VARCHAR, 45)),
		array("REF_FIELD", array(KPDO::TYPE_VARCHAR, 45)),
		array("VALIDATION", array(KPDO::TYPE_VARCHAR, 2048))
		);
		
		$tables['krs_modules'] = array(
		array("ID", array(KPDO::TYPE_INTEGER), KPDO::NOT_NULL|KPDO::AUTO_INCREMENT|KPDO::PRIMARY_KEY),
		array("PARENT_ID", array(KPDO::TYPE_INTEGER), KPDO::NOT_NULL),
		array("NAME", array(KPDO::TYPE_VARCHAR, 100), KPDO::NOT_NULL|KPDO::UNIQUE)
		);
		
		foreach ($tables as $table_name => $instructions) {
			if (isset($instructions)) {
				$this->db->createTable($table_name,  $instructions);
			}
		}
		
		// the connection of the framework itself (row 1), with the values of the
		// form: bound, the password can hold any character
		$driver = (string) $this->config->get('database.driver');
		$host = (string) $this->config->get('database.host');
		$port = (string) $this->config->get('database.port');
		$username = (string) $this->config->get('database.user');
		$password = (string) $this->config->get('database.password');
		$database = (string) $this->config->get('database.name');
		$modulo_id = 1;

		$stmt = $this->db->prepare("INSERT INTO t:krs_databases (TYPE, NAME, IP, PORT, USERNAME, PASSWORD, MODULE_ID) VALUES (:driver, :name, :host, :port, :username, :password, :module_id)");
		$stmt->bindTable("krs_databases", "krs_databases");
		$stmt->bindParam("driver", $driver, KPDO::TYPE_VARCHAR);
		$stmt->bindParam("name", $database, KPDO::TYPE_VARCHAR);
		$stmt->bindParam("host", $host, KPDO::TYPE_VARCHAR);
		$stmt->bindParam("port", $port, KPDO::TYPE_VARCHAR);
		$stmt->bindParam("username", $username, KPDO::TYPE_VARCHAR);
		$stmt->bindParam("password", $password, KPDO::TYPE_VARCHAR);
		$stmt->bindParam("module_id", $modulo_id, KPDO::TYPE_INTEGER);
		$stmt->execute();
		
		//echo "Start of krs_tables table data<br>";
		$stmt = $this->db->prepare("INSERT INTO t:krs_tables (NAME, DATABASE_ID, MODULE_ID) VALUES
			('krs_users_modules_map', 1, 1),
			('krs_usergroups_modules_map', 1, 1),
			('krs_progs_modules_map', 1, 1),
			('krs_menutype_modules_map', 1, 1),
			('krs_progs_usergroups_map', 1, 1),
			('krs_users', 1, 1),
			('krs_session', 1, 1),
			('krs_user_usergroup_map', 1, 1),
			('krs_usergroups', 1, 1),
			('krs_menu_type', 1, 1),
			('krs_menuitems', 1, 1),
			('krs_progs_menuitems_map', 1, 1),
			('krs_progs', 1, 1),
			('krs_languages', 1, 1),
			('krs_scheduler', 1, 1),
			('krs_users_auth', 1, 1),
			('krs_api_keys', 1, 1),
			('krs_login_attempts', 1, 1)
		");
		$stmt->bindTable("krs_tables", "krs_tables");
		$stmt->execute();
		//echo "End of krs_tables table data<br>";
		
		//echo "Start of krs_types table data<br>";
		$stmt = $this->db->prepare("INSERT INTO t:krs_types (NAME, PARAM) VALUES
			('" . KPDO::TYPE_INTEGER . "', null),
			('" . KPDO::TYPE_VARCHAR . "', '255'),
			('" . KPDO::TYPE_SMALLINT . "', null),
			('" . KPDO::TYPE_VARCHAR . "', '2048'),
			('" . KPDO::TYPE_CLOB . "', 'null'),
			('" . KPDO::TYPE_TIMESTAMP . "', null)
		");
		$stmt->bindTable("krs_types", "krs_types");
		$stmt->execute();
		//echo "End of krs_types table data<br>";
		
		//echo "Start of krs_fields table data<br>";
		$stmt = $this->db->prepare("INSERT INTO t:krs_fields (NAME, ATTRIBUTE, TYPE_ID, TABLE_ID) VALUES
			('MODULE_ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL) . "', 1, 1),
			('USER_ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL) . "', 1, 1),
			('MODULE_ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL) . "', 1, 2),
			('USERGROUP_ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL) . "', 1, 2),
			('MODULE_ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL) . "', 1, 3),
			('PROG_ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL) . "', 1, 3),
			('MODULE_ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL) . "', 1, 4),
			('MENUTYPE_ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL) . "', 1, 4),
			('PROG_ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL) . "', 1, 5),
			('GROUP_ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL) . "', 1, 5),
			('READ_ENABLED', '" . (KPDO::NOT_NULL) . "', 2, 5),	
			('WRITE_ENABLED', '" . (KPDO::NOT_NULL) . "', 2, 5),
			('EXECUTION_ENABLED', '" . (KPDO::NOT_NULL) . "', 2, 5),
			('ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL|KPDO::AUTO_INCREMENT) . "', 1, 6),
			('FIRSTNAME', '" . (KPDO::NOT_NULL) . "', 2, 6),
			('LASTNAME', '" . (KPDO::NOT_NULL) . "', 2, 6),
			('USERNAME', '" . (KPDO::NOT_NULL) . "', 2, 6),
			('EMAIL', '" . (KPDO::NOT_NULL) . "', 2, 6),
			('SALT', '" . (KPDO::NOT_NULL) . "', 2, 6),
			('PASSWORD', '" . (KPDO::NOT_NULL) . "', 2, 6),
			('REGISTER_DATA', '" . (KPDO::NOT_NULL) . "', 2, 6),
			('LAST_VISIT_DATA', '" . (KPDO::NOT_NULL) . "', 2, 6),
			('ACTIVATION', '" . (KPDO::NOT_NULL) . "', 2, 6),
			('LANGUAGE', null, 2, 6),
			('SESSION_ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL) . "', 2, 7),
			('USER_ID', null, 1,7),
			('CLIENT_ID', null, 3, 7),
			('GUEST', null, 3,7),
			('TIME', null, 2,7),
			('DATA', null, 5,7),
			('USERNAME', null, 2,7),
			('USERTYPE', null, 2,7),
			('USER_ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL) . "', 1, 8),
			('GROUP_ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL) . "', 1, 8),
			('ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL|KPDO::AUTO_INCREMENT) . "', 1, 9),
			('PARENT_ID', '" . (KPDO::NOT_NULL) . "', 1, 9),
			('NAME', '" . (KPDO::NOT_NULL) . "', 2, 9),
			('ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL|KPDO::AUTO_INCREMENT) . "', 1, 10),
			('MENUTYPE', '" . (KPDO::NOT_NULL) . "', 2, 10),
			('TITLE', '" . (KPDO::NOT_NULL) . "', 2, 10), 
			('DESCRIPTION', '" . (KPDO::NOT_NULL) . "', 2, 10),
			('ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL|KPDO::AUTO_INCREMENT) . "', 1, 11),
			('MENUTYPE_ID', '" . (KPDO::NOT_NULL) . "', 1, 11),
			('PARENT_ID', '" . (KPDO::NOT_NULL) . "', 1, 11),
			('TITLE', '" . (KPDO::NOT_NULL) . "', 2, 11),
			('NOTE', null, 2, 11),
			('PUBLISHED', '" . (KPDO::NOT_NULL) . "', 3, 11),
			('ORDERING', '" . (KPDO::NOT_NULL) . "', 1, 11),
			('PROG_ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL) . "', 1, 12),
			('MENUITEMS_ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL) . "', 1, 12),
			('ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL|KPDO::AUTO_INCREMENT) . "', 1, 13), 
			('TITLE', '" . (KPDO::NOT_NULL) . "', 2, 13),
			('PROG', '" . (KPDO::NOT_NULL) . "', 2, 13),
			('NOTE', null, 2, 13), 
			('ORDERING', '" . (KPDO::NOT_NULL) . "', 1, 13),
			('PUBLISHED', '" . (KPDO::NOT_NULL) . "', 3, 13),
			('PATTERN', '" . (KPDO::NOT_NULL) . "', 2, 13),
			('ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL|KPDO::AUTO_INCREMENT) . "', 1, 14), 
			('NAME', '" . (KPDO::NOT_NULL) . "', 2, 14),
			('CODE', '" . (KPDO::NOT_NULL) . "', 2, 14),
			('LOCALE', '" . (KPDO::NOT_NULL) . "', 2, 14),
			('IMAGE', null, 2, 14),	
			('DIRECTORY', '" . (KPDO::NOT_NULL) . "', 2, 14),
			('FILENAME', '" . (KPDO::NOT_NULL) . "', 2, 14),
			('SORT_ORDER', null, 1, 14),
			('STATUS', '" . (KPDO::NOT_NULL) . "', 2, 14),
			('ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL|KPDO::AUTO_INCREMENT) . "', 1, 15),
			('CONTROLLER', '" . (KPDO::NOT_NULL) . "', 2, 15),
			('DATE_RUN', '" . (KPDO::NOT_NULL) . "', 1, 15),
			('DAY_OF_WEEK_RUN', '" . (KPDO::NOT_NULL) . "', 2, 15),
			('TIME_RUN', '" . (KPDO::NOT_NULL) . "', 2, 15),
			('LAST_RUN', '" . (KPDO::NOT_NULL) . "', 1, 15),
			('ATTIVO', '" . (KPDO::NOT_NULL) . "', 3, 15),
			('USER_ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL) . "', 1, 16),
			('PIN', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL) . "', 2, 16),
			('TAG', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL) . "', 2, 16),
			('ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL|KPDO::AUTO_INCREMENT) . "', 1, 17),
			('USER_ID', '" . (KPDO::NOT_NULL) . "', 1, 17),
			('KEY_HASH', '" . (KPDO::NOT_NULL|KPDO::UNIQUE) . "', 2, 17),
			('KEY_PREFIX', '" . (KPDO::NOT_NULL) . "', 2, 17),
			('DESCRIPTION', null, 2, 17),
			('ACTIVE', '" . (KPDO::NOT_NULL) . "', 3, 17),
			('CREATED', '" . (KPDO::NOT_NULL) . "', 2, 17),
			('LAST_USED', null, 2, 17),
			('ID', '" . (KPDO::PRIMARY_KEY|KPDO::NOT_NULL|KPDO::AUTO_INCREMENT) . "', 1, 18),
			('USERNAME', '" . (KPDO::NOT_NULL) . "', 2, 18),
			('IP', '" . (KPDO::NOT_NULL) . "', 2, 18),
			('TIME', '" . (KPDO::NOT_NULL) . "', 1, 18)
		");
		$stmt->bindTable("krs_fields", "krs_fields");
		$stmt->execute();
		//echo "End of krs_fields table data<br>";

		// per-user IP access rules: registered here (same definition as
		// tools/upgrade.php), created with the other tables below
		UtilityDB::registerTable($this->db, 'krs_users_ip_rules', UtilityDB::ipRulesTable());

		// which columns of the framework's tables refer to which table
		UtilityDB::applyFrameworkReferences($this->db);
		
		$stmt_tables = $this->db->prepare('SELECT t.ID AS "TABLE_ID", t.NAME AS "TABLE", db.TYPE AS "DRIVER", db.NAME AS "DB", db.IP, db.PORT, db.USERNAME, db.PASSWORD FROM t:krs_tables as t, t:krs_databases as db WHERE t.DATABASE_ID = db.id');
		$stmt_tables->bindTable("krs_tables", "krs_tables");
		$stmt_tables->bindTable("krs_databases", "krs_databases");
		$stmt_tables->execute();
		
		$stmt_fields = $this->db->prepare('SELECT f.NAME AS "FIELD", f.ATTRIBUTE, t.NAME AS "TYPE", t.PARAM  AS "PARAM" FROM t:krs_fields as f, t:krs_types as t WHERE f.type_id = t.id AND f.TABLE_ID = :table');
		$stmt_fields->bindTable("krs_fields", "krs_fields");
		$stmt_fields->bindTable("krs_types", "krs_types");
		while(($table = $stmt_tables->fetch(KPDO::FETCH_ASSOC))) {
			$stmt_fields->bindParam(":table", $table['TABLE_ID'], KPDO::TYPE_INTEGER);
		
			$stmt_fields->execute();
			$fields_of_table = array();
			while ($field = $stmt_fields->fetch(KPDO::FETCH_ASSOC)) {
				$fields_of_table[] = array($field['FIELD'], array($field['TYPE'], $field['PARAM']), $field['ATTRIBUTE']);
			}
			$this->db->createTable($table['TABLE'], $fields_of_table);
			//echo "Table " . $table['TABLE'] . " created<br>";
		}
		
		// start create user admin: the administrator chosen in the form. The
		// login (and Admin > Users) hash the password as Request gives it,
		// through htmlspecialchars: the same here, or a password with quotes,
		// < > or & would never match.
		$password = Auth::hash_password(htmlspecialchars($form['admin_password'], ENT_QUOTES));
		$firstname = $form['admin_firstname'];
		$lastname = $form['admin_lastname'];
		$username = $form['admin_username'];
		$email = $form['admin_email'];
		$registered = date('Y-m-d');
		$visited = $registered;
		$stmt = $this->db->prepare("INSERT INTO t:krs_users (FIRSTNAME, LASTNAME, USERNAME, EMAIL, SALT, PASSWORD, REGISTER_DATA, LAST_VISIT_DATA, ACTIVATION) VALUES (:firstname, :lastname, :username, :email, '', :password, :registered, :visited, 1)");
		$stmt->bindTable("krs_users", "krs_users");
		$stmt->bindParam("firstname", $firstname, KPDO::TYPE_VARCHAR);
		$stmt->bindParam("lastname", $lastname, KPDO::TYPE_VARCHAR);
		$stmt->bindParam("username", $username, KPDO::TYPE_VARCHAR);
		$stmt->bindParam("email", $email, KPDO::TYPE_VARCHAR);
		$stmt->bindParam("password", $password, KPDO::TYPE_VARCHAR);
		$stmt->bindParam("registered", $registered, KPDO::TYPE_VARCHAR);
		$stmt->bindParam("visited", $visited, KPDO::TYPE_VARCHAR);
		$stmt->execute();
		
		$user_id = $this->db->lastInsertId();
		// end create user admin
		
		// start create group administrator
		$stmt = $this->db->prepare("INSERT INTO t:krs_usergroups (PARENT_ID, NAME) VALUES (0, 'Administrator')");
		$stmt->bindTable("krs_usergroups", "krs_usergroups");
		$stmt->execute();
		
		$group_id = $this->db->lastInsertId();
		// end create group administrator
		
		// start relationship user -> usergroup
		$stmt = $this->db->prepare("INSERT INTO t:krs_user_usergroup_map (USER_ID, GROUP_ID) VALUES (:user_id, :group_id)");
		$stmt->bindTable("krs_user_usergroup_map", "krs_user_usergroup_map");
		$stmt->bindParam("user_id", $user_id, KPDO::TYPE_INTEGER);
		$stmt->bindParam("group_id", $group_id, KPDO::TYPE_INTEGER);
		$stmt->execute();
		// end relationship user -> usergroup
		
		// start create module admin
		$stmt = $this->db->prepare("INSERT INTO t:krs_modules (PARENT_ID, NAME) VALUES (0, 'admin')");
		$stmt->bindTable("krs_modules", "krs_modules");
		$stmt->execute();
		
		$module_id = $this->db->lastInsertId();
		// end create module admin
		
		// start relationship user -> module
		$stmt = $this->db->prepare("INSERT INTO t:krs_users_modules_map (MODULE_ID, USER_ID) VALUES (:module_id, :user_id)");
		$stmt->bindTable("krs_users_modules_map", "krs_users_modules_map");
		$stmt->bindParam("module_id", $module_id, KPDO::TYPE_INTEGER);
		$stmt->bindParam("user_id", $user_id, KPDO::TYPE_INTEGER);
		$stmt->execute();
		// end relationship user -> module
		
		// start relationship group -> module
		$stmt = $this->db->prepare("INSERT INTO t:krs_usergroups_modules_map (MODULE_ID, USERGROUP_ID) VALUES (:module_id, :group_id)");
		$stmt->bindTable("krs_usergroups_modules_map", "krs_usergroups_modules_map");
		$stmt->bindParam("module_id", $module_id, KPDO::TYPE_INTEGER);
		$stmt->bindParam("group_id", $group_id, KPDO::TYPE_INTEGER);
		$stmt->execute();
		// end relationship group -> module
		
		// start create menu standard
		$stmt = $this->db->prepare("INSERT INTO t:krs_menu_type (MENUTYPE, TITLE, DESCRIPTION) VALUES ('standard', 'Principale', 'Menu standard')");
		$stmt->bindTable("krs_menu_type", "krs_menu_type");
		$stmt->execute();
		// end create menu standard
		
		// start insert languages: the two shipped with K-iwi; English is the
		// default of config/config.ini (setting.language = "en_GB")
		$stmt = $this->db->prepare("INSERT INTO t:krs_languages (NAME, CODE, LOCALE, IMAGE, DIRECTORY, FILENAME, SORT_ORDER, STATUS) VALUES
			('English', 'en_GB', 'en_GB.UTF-8,en_GB,english', '', 'english', 'english', '0', '1'),
			('Italiano', 'it_IT', 'it_IT.UTF-8,it_IT,italian', 'ita.png', 'italian', 'italian', '1', '1')");
		$stmt->bindTable("krs_languages", "krs_languages");
		$stmt->execute();
		// end insert language default
		
		$stmt = $this->db->prepare("INSERT INTO t:krs_tables (NAME, DATABASE_ID, MODULE_ID) VALUES
			('krs_databases', 1, 0),
			('krs_tables', 1, 0),
			('krs_types', 1, 0),
			('krs_fields', 1, 0),
			('krs_modules', 1, 0)
		");
		$stmt->bindTable("krs_tables", "krs_tables");
		$stmt->execute();
	}
}
?>