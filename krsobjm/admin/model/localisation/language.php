<?php
class ModelAdminLocalisationLanguage extends Model {
	public function getLanguages() {
		return $this->orm->query('krs_languages')->orderBy('SORT_ORDER, NAME')->get();
	}

	public function getLanguage($languageId) {
		return $this->orm->query('krs_languages')->where('ID', $languageId)->first();
	}

	public function getLanguageBy($column, $value) {
		if (!in_array($column, array('CODE', 'DIRECTORY'), true)) {
			return false;
		}

		return $this->orm->query('krs_languages')->where($column, (string) $value)->first();
	}

	// FILENAME (name of each module's main file, e.g. admin/english.php)
	// always equals the folder: no need to ask for it
	public function addLanguage($data) {
		return $this->orm->table('krs_languages')->insert(array(
			'NAME'       => $data['name'],
			'CODE'       => $data['code'],
			'LOCALE'     => $data['locale'],
			'IMAGE'      => '',
			'DIRECTORY'  => $data['directory'],
			'FILENAME'   => $data['directory'],
			'SORT_ORDER' => $data['sort_order'],
			'STATUS'     => $data['status'],
		));
	}

	// The folder doesn't change after creation (the files would stay in the
	// old one); the code does, and the users who had chosen it follow it.
	public function editLanguage($languageId, $data) {
		$old = $this->getLanguage($languageId);

		$this->orm->transaction('krs_languages', function ($orm) use ($languageId, $data, $old) {
			$orm->query('krs_languages')->where('ID', $languageId)->update(array(
				'NAME'       => $data['name'],
				'CODE'       => $data['code'],
				'LOCALE'     => $data['locale'],
				'SORT_ORDER' => $data['sort_order'],
				'STATUS'     => $data['status'],
			));

			if ($old && $old['CODE'] !== $data['code']) {
				$this->setUsersLanguage($old['CODE'], $data['code']);
			}
		});
	}

	// The files on disk stay: they can be downloaded first or removed by hand.
	// The users who had chosen this language go back to the default one.
	public function deleteLanguage($languageId) {
		$language = $this->getLanguage($languageId);

		if (!$language) {
			return;
		}

		$this->orm->transaction('krs_languages', function ($orm) use ($languageId, $language) {
			$orm->query('krs_languages')->where('ID', $languageId)->delete();

			$this->setUsersLanguage($language['CODE'], null);
		});
	}

	private function setUsersLanguage($oldCode, $newCode) {
		$this->orm->query('krs_users')->where('LANGUAGE', $oldCode)->update(array('LANGUAGE' => $newCode));
	}
}
?>
