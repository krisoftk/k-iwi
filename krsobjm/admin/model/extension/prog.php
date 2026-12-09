<?php
class ModelAdminExtensionProg extends Model {
	/**
	 * The programs by title, each with MENU_TITLE: the texts of the menu
	 * items through which it is actually reachable (krs_menuitems), in
	 * alphabetical order and separated by ", "; NULL for a program without
	 * a menu item of its own (e.g. the ".../insert" actions, reachable only
	 * from a button inside another screen).
	 */
	public function getProgs($data = array()) {
		$query = $this->orm->query('krs_progs p')
			->orderBy(array('p.TITLE' => (isset($data['order']) && $data['order'] === 'DESC') ? 'DESC' : 'ASC'), 'p.ID');

		if (isset($data['start']) || isset($data['limit'])) {
			$query->limit((!isset($data['limit']) || $data['limit'] < 1) ? 20 : (int) $data['limit'])
				->offset(max(0, isset($data['start']) ? (int) $data['start'] : 0));
		}

		$progs = $query->get();

		if (!$progs) {
			return array();
		}

		$titles = array();

		$items = $this->orm->query('krs_progs_menuitems_map pm')
			->join('krs_menuitems mi', 'mi.ID', 'pm.MENUITEMS_ID')
			->where('pm.PROG_ID', array_column($progs, 'ID'))
			->select('pm.PROG_ID', 'mi.TITLE')
			->orderBy('mi.TITLE')
			->get();

		foreach ($items as $item) {
			if ($item['TITLE'] !== null && !in_array($item['TITLE'], isset($titles[$item['PROG_ID']]) ? $titles[$item['PROG_ID']] : array(), true)) {
				$titles[$item['PROG_ID']][] = $item['TITLE'];
			}
		}

		foreach ($progs as $i => $prog) {
			$progs[$i]['MENU_TITLE'] = isset($titles[$prog['ID']]) ? implode(', ', $titles[$prog['ID']]) : null;
		}

		return $progs;
	}

	public function getTotalProgs() {
		return $this->orm->query('krs_progs')->count();
	}
}
?>
