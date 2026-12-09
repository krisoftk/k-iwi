<?php
class ModelCommonLanguage extends Model {

	public function getLanguage($language_id) {
		$result = $this->orm->query('krs_languages')->where('ID', (int) $language_id)->first();

		return $result ? $this->toData($result) : array();
	}

	public function getLanguages($data = array()) {
		$query = $this->orm->query('krs_languages');

		if ($data) {
			$direction = (isset($data['order']) && ($data['order'] == 'DESC')) ? 'DESC' : 'ASC';

			if (isset($data['sort']) && in_array($data['sort'], array('name', 'code', 'sort_order'), true)) {
				$query->orderBy(array(strtoupper($data['sort']) => $direction));
			} else {
				// as before: the direction applies to the last column
				$query->orderBy('SORT_ORDER')->orderBy(array('NAME' => $direction));
			}

			if (isset($data['start']) || isset($data['limit'])) {
				$query->limit((!isset($data['limit']) || $data['limit'] < 1) ? 20 : (int) $data['limit'])
					->offset(isset($data['start']) && $data['start'] > 0 ? (int) $data['start'] : 0);
			}
		} else {
			$query->orderBy('SORT_ORDER, NAME');
		}

		$language_data = array();

		foreach ($query->get() as $result) {
			$language_data[$result['CODE']] = $this->toData($result);
		}

		return $language_data;
	}

	public function getTotalLanguages() {
		return $this->orm->query('krs_languages')->count();
	}

	private function toData(array $result) {
		return array(
			'id'          => $result['ID'],
			'name'        => $result['NAME'],
			'code'        => $result['CODE'],
			'locale'      => $result['LOCALE'],
			'image'       => $result['IMAGE'],
			'directory'   => $result['DIRECTORY'],
			'filename'    => $result['FILENAME'],
			'sort_order'  => $result['SORT_ORDER'],
			'status'      => $result['STATUS']
		);
	}
}