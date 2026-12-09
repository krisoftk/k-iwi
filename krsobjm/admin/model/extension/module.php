<?php
class ModelAdminExtensionModule extends Model {
	public function getModules() {
		return $this->orm->query('krs_modules')->orderBy('ID')->get();
	}
}
?>
