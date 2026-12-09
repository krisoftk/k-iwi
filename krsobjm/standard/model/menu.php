<?php  
class ModelStandardMenu extends Model {
	public function create_menu($user, $type, $parent_id = 0) {
		try {
			$array_menu = null;

			$menutype = $this->orm->query('krs_menu_type')->where('MENUTYPE', (string) $type)->first();

			if (!$menutype) {
				return null;
			}

			$menuitems = $this->orm->query('krs_menuitems')
				->where('MENUTYPE_ID', $menutype['ID'])
				->where('PARENT_ID', $parent_id)
				->orderBy('ORDERING, ID')
				->get();

			foreach ($menuitems as $menuitem) {
				// the first program of the item (-1: a heading, opening nothing)
				$prog_menuitem = $this->orm->query('krs_progs_menuitems_map')->where('MENUITEMS_ID', $menuitem['ID'])->orderBy('PROG_ID')->first();

				if (!$prog_menuitem) {
					continue;
				}

				if ($array_menu == null) {
					$array_menu = array();
				}

				$link = '';
				$title = '';
				$children = null;
				if ($prog_menuitem['PROG_ID'] != -1) {
					$prog = $this->orm->query('krs_progs')->where('ID', $prog_menuitem['PROG_ID'])->first();

					// a program that no longer exists opens nothing
					if (!$prog) {
						continue;
					}

					$args = '';
					if ($prog['PATTERN'] == '' || $prog['PATTERN'] == 'direct') {
						$args = 'pattern=direct';
					}

					// the item shows up only if the user can run what it opens,
					// with the access level that route needs (e.g. "New" =
					// write), the same check as krsobjp/index.php
					$path = $this->generete_path_prog($prog);
					if ($path === '' || ($args ? !$user->hasPermission($prog['ID']) : !$this->can_run($user, $path))) { continue; }
					$link = 'javascript:actionKAJAX(\'' . $this->url->link($path, $args, 'SSL') . '\', null, \'\', \'get\')';
					$title = $menuitem['TITLE'];

				} else {
					$link = null;
					$title = $menuitem['TITLE'];
				}

				$children = $this->create_menu($user, $type, $menuitem['ID']);

				$array_menu[] = array(
					'title' => $title,
					'link' => $link,
					'children' => $children
				);
			}

			return $array_menu;

		} catch (KPDOException $e) {
			trigger_error((string) $e, E_USER_WARNING);
		}
	}

	// "Direct" program (empty PATTERN or 'direct') matching a route requested
	// with pattern=direct: the path of every direct program is rebuilt exactly
	// as the menu does and compared, on real files, with the requested one.
	// krsobjp/index.php uses it to check the permission on the program before
	// including it.
	public function find_direct_prog($route) {
		$target = realpath(DIR_MODULE . $route);

		if (!$target) {
			return false;
		}

		foreach ($this->orm->query('krs_progs')->where('PATTERN', array('', 'direct'))->orderBy('ID')->get() as $prog) {
			$path = $this->generete_path_prog($prog);

			if ($path && realpath(DIR_MODULE . $path) === $target) {
				return $prog;
			}
		}

		return false;
	}

	// Access check of a route for a user, used by the pre-action of
	// krsobjp/index.php and by the menu.
	//
	// Permissions belong to the controller: every program registered on the
	// same controller (its list, its "New" item...) counts, and the method
	// decides the level it needs (required_mode). A route of a module that
	// matches no program is refused, unless its controller declares the
	// method open to any logged-in user (ACCESS = 'login'). The framework's
	// own areas, which do their own checks, only need the login.
	public function can_run($user, $route) {
		if (!$this->is_route_module_available($route)) {
			return false;
		}

		$action = new Action($route);

		// a missing controller: the dispatcher answers "not found"
		if (!is_file($action->getFile())) {
			return true;
		}

		$mode = $this->required_mode($action);
		$progs = $this->controller_progs($action);

		if (!$progs) {
			return $mode === null || in_array(PathResolver::area($route), array('standard', 'common', 'error'), true);
		}

		if ($mode === null) {
			return true;
		}

		foreach ($progs as $prog) {
			if ($user->hasPermission($prog['ID'], $mode)) {
				return true;
			}
		}

		return false;
	}

	// Route a program opens (module path + PROG), as the menu builds it; ''
	// if it can't be built. Used by Admin > User Groups too. A PROG can carry
	// parameters ("tabellone&tabella=VAT"): they belong to the link, not to
	// the route, so they are left out.
	public function prog_route($prog) {
		return $this->route_only($this->generete_path_prog($prog));
	}

	private function route_only($path) {
		return (string) preg_replace('/[&?].*$/s', '', (string) $path);
	}

	// Level a method needs (Auth::PERM_*), or null if any logged-in user can
	// run it. The controller can declare it:
	//   const ACCESS = array('index' => 'read', 'export' => 'read', 'ping' => 'login');
	// otherwise index and the methods starting with autocomplete, get,
	// search, list or view need read, those starting with delete need
	// delete, every other one write (the safer guess).
	public function required_mode($action) {
		$levels = array('read' => Auth::PERM_READ, 'write' => Auth::PERM_WRITE, 'delete' => Auth::PERM_DELETE, 'login' => null);
		$method = strtolower($action->getMethod());

		require_once($action->getFile());

		$class = $action->getClass();

		if (class_exists($class, false) && defined($class . '::ACCESS')) {
			$access = array_change_key_case((array) constant($class . '::ACCESS'), CASE_LOWER);

			if (isset($access[$method]) && array_key_exists($access[$method], $levels)) {
				return $levels[$access[$method]];
			}
		}

		if ($method === 'index' || preg_match('/^(autocomplete|get|search|list|view)/', $method)) {
			return Auth::PERM_READ;
		}

		if (strpos($method, 'delete') === 0) {
			return Auth::PERM_DELETE;
		}

		return Auth::PERM_WRITE;
	}

	// The programs registered on the controller a route resolves to (any of
	// its methods), comparing real files, so variants like
	// "customers//customers" don't slip through.
	private function controller_progs($action) {
		$requestedFile = realpath($action->getFile());
		$progs = array();

		foreach ($this->orm->query('krs_progs')->where('PATTERN NOT IN', array('', 'direct'))->orderBy('ID')->get() as $prog) {
			$path = $this->route_only($this->generete_path_prog($prog));

			if ($path && realpath((new Action($path))->getFile()) === $requestedFile) {
				$progs[] = $prog;
			}
		}

		return $progs;
	}

	// A module with an installer (installation/install.php) is reachable only
	// if it's installed: uninstalling it removes programs and permissions but
	// leaves the files, which would otherwise stay open to every logged-in user.
	// The framework areas (standard, common, error, ...) have no installer.
	public function is_route_module_available($route) {
		$segments = array_values(array_filter(explode('/', str_replace('..', '', (string) $route)), function ($segment) {
			return $segment !== '' && $segment !== '.';
		}));

		if (!$segments || !is_file(DIR_MODULE . $segments[0] . '/installation/install.php')) {
			return true;
		}

		return $this->orm->query('krs_modules')->where('NAME', $segments[0])->exists();
	}

	private function generete_path_prog($prog) {
		// the module of the program (the first, if more)
		$map = $this->orm->query('krs_progs_modules_map')->where('PROG_ID', $prog['ID'])->orderBy('MODULE_ID')->first();

		// a program of no module (e.g. one used only as a permission
		// flag) opens no route
		if (!$map) {
			return '';
		}

		$suffix = '';
		if ($prog['PATTERN'] == '') {
			$suffix = '.php';
		}
		$module = $this->generete_path_module($map['MODULE_ID']);

		return $module === '' ? '' : $module . "/" . $prog['PROG'] . $suffix;
	}

	private function generete_path_module($module_id) {
		$module = $this->orm->query('krs_modules')->where('ID', $module_id)->first();

		// a module that no longer exists ('' all the way up)
		if (!$module) {
			return '';
		}

		if ($module['PARENT_ID'] != 0) {
			$parent = $this->generete_path_module($module['PARENT_ID']);

			return $parent === '' ? '' : $parent . "/" . $module['NAME'];
		} else {
			return $module['NAME'];
		}
	}

	public function create_menu_label() {
		foreach ($this->orm->query('krs_modules')->orderBy('ID')->pluck('NAME') as $name) {
			$this->language->load($name . '/menu');
		}
	}
}
?>