<?php   
class ControllerErrorNotFound extends Controller {
	public function index() {		
		$this->language->load('error/not_found');

		$this->data['text_error'] = $this->language->get('text_error');
		$this->data['button_continue'] = $this->language->get('button_continue');
		
		// 404, as forbidden() does with 403: KAJAX calls ignore responses with
		// an error code without showing anything, so for them it stays 200. The
		// command line (tools/cli.php) turns it into exit code 1.
		if (empty($this->request->server['HTTP_X_REQUESTED_WITH'])) {
			http_response_code(404);
		}
		
		$this->data['continue'] = $this->url->link();

		$this->template = 'error/view/not_found.tpl';
		
		$this->response->setOutput($this->render());
  	}
}
?>