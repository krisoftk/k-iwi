<?php
/**
 * Who may write SQL by hand. Every statement given to a KPDO connection
 * (prepare(), exec(), query(), and the tables made or dropped with it) is
 * checked against the file that called it:
 *
 * - the framework (krsobjl/, tools/, the entry points, the installer
 *   module): always allowed; the ORM, the schema and the named queries
 *   (Orm::named()) run from there;
 * - a module (krsobjm/<module>/): its policy,
 *     legacy  allowed,
 *     warn    allowed, written to the log once per place and request
 *             (the default),
 *     strict  refused: SqlGuardException.
 *
 * The policies come from config.ini:
 *
 *   sql.policy = "warn"              ; the modules not listed
 *   sql.policy.shop = "strict"       ; one module
 *
 * The modules of the framework (admin, common, standard, error) are strict
 * whatever the configuration says. The guard sees only KPDO: a module
 * opening a connection of its own (mysqli, PDO, odbc_*) is found by
 * tools/check_sql.php.
 */
final class SqlGuard {
	const LEGACY = 'legacy';
	const WARN = 'warn';
	const STRICT = 'strict';

	// the modules of the framework: written for the ORM
	private static $framework = array('admin', 'common', 'standard', 'error');

	// modules that are the framework's own infrastructure: never checked
	private static $exempt = array('install');

	private static $default = self::WARN;
	private static $policies = array();
	private static $logger = null;
	private static $warned = array();
	private static $moduleDir = null;

	/**
	 * $default: policy of the modules not in $modules (module => policy);
	 * $logger: function ($message) for warn.
	 */
	public static function configure($default, array $modules = array(), $logger = null) {
		self::$default = self::policy($default, 'sql.policy');
		self::$policies = array();

		foreach ($modules as $module => $policy) {
			self::$policies[strtolower($module)] = self::policy($policy, "sql.policy.$module");
		}

		self::$logger = is_callable($logger) ? $logger : null;
		self::$warned = array();
	}

	// configure() from the sql.policy keys of a Config
	public static function fromConfig(Config $config, $logger = null) {
		$modules = array();

		foreach ($config->keys('sql.policy.') as $key) {
			$modules[substr($key, strlen('sql.policy.'))] = $config->get($key);
		}

		self::configure($config->get('sql.policy') !== null ? $config->get('sql.policy') : self::WARN, $modules, $logger);
	}

	// the policy of a module: framework modules strict, the installer exempt
	public static function policyOf($module) {
		$module = strtolower((string) $module);

		if (in_array($module, self::$exempt, true)) {
			return self::LEGACY;
		}

		if (in_array($module, self::$framework, true)) {
			return self::STRICT;
		}

		return isset(self::$policies[$module]) ? self::$policies[$module] : self::$default;
	}

	// the module a file belongs to, null for the framework
	public static function moduleOf($file) {
		if (self::$moduleDir === null) {
			self::$moduleDir = defined('DIR_MODULE') ? str_replace('\\', '/', DIR_MODULE) : '';
		}

		$file = str_replace('\\', '/', (string) $file);

		if (self::$moduleDir === '' || strncmp($file, self::$moduleDir, strlen(self::$moduleDir)) !== 0) {
			return null;
		}

		$rest = substr($file, strlen(self::$moduleDir));
		$slash = strpos($rest, '/');

		return $slash === false ? null : substr($rest, 0, $slash);
	}

	/**
	 * Called by KPDO before a statement: $file and $line, where it was
	 * called from. SqlGuardException when the module's policy is strict.
	 */
	public static function check($what, $file, $line) {
		$module = self::moduleOf($file);

		if ($module === null) {
			return;
		}

		$policy = self::policyOf($module);

		if ($policy === self::LEGACY) {
			return;
		}

		$place = self::relative($file) . ':' . $line;

		if ($policy === self::STRICT) {
			throw new SqlGuardException("SQL written by hand ($what) in module $module, $place: the module's SQL policy is strict; use the ORM (\$this->orm) or a named query (\$this->orm->named())");
		}

		if (!isset(self::$warned[$place])) {
			self::$warned[$place] = true;

			if (self::$logger) {
				call_user_func(self::$logger, "SQL policy: SQL written by hand ($what) in module $module, $place");
			}
		}
	}

	private static function policy($policy, $key) {
		$policy = strtolower(trim((string) $policy));

		if (!in_array($policy, array(self::LEGACY, self::WARN, self::STRICT), true)) {
			throw new InvalidArgumentException("$key: legacy, warn or strict, not '$policy'");
		}

		return $policy;
	}

	private static function relative($file) {
		$file = str_replace('\\', '/', $file);

		return defined('DIR_BASE') && strncmp($file, DIR_BASE, strlen(DIR_BASE)) === 0 ? substr($file, strlen(DIR_BASE)) : $file;
	}
}

// SQL refused by the policy of a module (see SqlGuard)
class SqlGuardException extends KPDOException {
}
?>
