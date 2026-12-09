<?php
class ModelStandardHome extends Model {

	// Self-service password change for the logged-in user. The current
	// password is verified upstream in the controller (auth_check_user_login,
	// same logic as the login); here only the new hash is saved (Auth::hash_password).
	public function changePassword($user_id, $password) {
		$this->orm->query('krs_users')->where('ID', $user_id)->update(array(
			'SALT'     => '',
			'PASSWORD' => Auth::hash_password($password),
		));
	}
}
?>
