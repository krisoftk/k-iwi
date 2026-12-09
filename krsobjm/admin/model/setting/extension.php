<?php
class ModelAdminSettingExtension extends Model {
	public function getInstalled() {
		return $this->orm->query('krs_modules')->orderBy('ID')->pluck('NAME');
	}
}
?>
