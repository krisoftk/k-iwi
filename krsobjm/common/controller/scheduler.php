<?php 
class ControllerCommonScheduler extends Controller { 
	private $error = array();
	
	// Called by cron, in one of two ways:
	//
	// - command line (recommended), as a system user:
	//     php tools/cli.php common/scheduler --user=<username>
	//   each job starts as a separate command line run, as the same user: no
	//   web server, no HTTP, no certificate;
	// - HTTP, with the API key of a system user in the header:
	//     curl -s -H "X-API-KEY: <key>" "https://host/index.php?route=common/scheduler"
	//   each job starts with a request to this installation, with the same key.
	//
	// Either way the jobs are normal routes and go through the same access
	// checks as any other request.
	public function index() {
		if (!$this->user->isApiAuthenticated() && !$this->user->isCliAuthenticated()) {
			http_response_code(401);
			$this->response->setOutput('The scheduler must be called from the command line (tools/cli.php) or with a valid API key (X-API-KEY header).');
			return;
		}

		// A run still going (a slow job start, a cron every minute) and the
		// next one would start the same jobs twice: only one at a time.
		$lock = $this->acquireLock();

		if (!$lock) {
			return;
		}

		$this->load->model('common/scheduler');
		$this->check_scheduler();

		flock($lock, LOCK_UN);
		fclose($lock);
	}

	// Exclusive, non-blocking lock on logs/scheduler.lock, released by PHP
	// even if the run dies. false if another run holds it (nothing to do) or
	// the file can't be opened (written in the error log).
	private function acquireLock() {
		$file = DIR_LOGS . 'scheduler.lock';
		$lock = @fopen($file, 'c');

		if (!$lock) {
			$this->log->write('Scheduler: cannot open ' . $file . ', no job started');

			return false;
		}

		if (!flock($lock, LOCK_EX | LOCK_NB)) {
			fclose($lock);

			return false;
		}

		return $lock;
	}

	// Starts the job as a separate command line run (tools/cli.php), as the
	// same user, and doesn't wait for it. The route comes from krs_scheduler
	// and the arguments are escaped: they can't add commands.
	private function execCliInBackground($route) {
		$command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(KIWI_CLI) . ' ' . escapeshellarg($route) . ' ' . escapeshellarg('--user=' . $this->user->getUsername());

		if (stripos(PHP_OS, 'WIN') === 0) {
			$process = function_exists('popen') ? @popen('start "" /B ' . $command . ' > NUL 2>&1', 'r') : false;

			if ($process) {
				pclose($process);

				return true;
			}
		} elseif (function_exists('exec')) {
			$result = null;

			if (@exec($command . ' > /dev/null 2>&1 &', $output, $result) !== false && $result === 0) {
				return true;
			}
		}

		$this->log->write('Scheduler: cannot start the job ' . $route . ' from the command line (exec/popen disabled or failed)');

		return false;
	}
	
	// Sends the request to the job and doesn't wait for the response
	// (fire-and-forget), so the scheduler moves straight to the next job. It
	// uses a plain PHP socket instead of an external binary (curl/wget) to
	// work the same way on Windows and Linux without system dependencies.
	// The key travels in the X-API-KEY header, not in the URL, so it doesn't
	// end up in the web server's access logs; with setting.use_ssl on, the
	// call is over https and the certificate is verified, unless
	// setting.scheduler_ssl_verify = "0" (self-signed certificates).
	private function execInBackground($route) {
		$base = $this->config->get('setting.use_ssl') ? HTTPS_PUBLIC : HTTP_PUBLIC;
		$parts = parse_url($base . 'index.php?route=' . $route);

		if (!isset($parts['host'])) {
			return false;
		}

		$scheme = isset($parts['scheme']) ? $parts['scheme'] : 'http';
		$port = isset($parts['port']) ? $parts['port'] : (($scheme === 'https') ? 443 : 80);
		$path = (isset($parts['path']) ? $parts['path'] : '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
		$remote = (($scheme === 'https') ? 'ssl://' : 'tcp://') . $parts['host'] . ':' . $port;

		$verify = !$this->config->has('setting.scheduler_ssl_verify') || $this->config->get('setting.scheduler_ssl_verify') != '0';
		$context = stream_context_create(array('ssl' => array('verify_peer' => $verify, 'verify_peer_name' => $verify, 'peer_name' => $parts['host'])));

		// with ssl:// the reason of a failure (e.g. a rejected certificate)
		// arrives as a warning and not in $errstr: it's caught here
		$reason = '';

		set_error_handler(function ($errno, $message) use (&$reason) {
			$reason .= ($reason ? ' | ' : '') . str_replace(array("\r", "\n"), ' ', $message);

			return true;
		});

		$socket = stream_socket_client($remote, $errno, $errstr, 2, STREAM_CLIENT_CONNECT, $context);

		restore_error_handler();

		if (!$socket) {
			$this->log->write('Scheduler: impossibile avviare il job ' . $route . ' su ' . $remote . ' (' . ($errstr ? $errstr : $reason) . ')');

			return false;
		}

		fwrite($socket, "GET {$path} HTTP/1.1\r\nHost: {$parts['host']}\r\nX-API-KEY: " . $this->user->getApiKey() . "\r\nConnection: Close\r\n\r\n");

		// Before closing, wait for the first byte of the response (one second
		// at most): with TLS, closing right away with server data not yet
		// read resets the connection and the web server drops the request
		// before running it. A job that takes longer carries on after the
		// close anyway.
		stream_set_timeout($socket, 1);
		fread($socket, 1);
		fclose($socket);

		return true;
	}

	private function startJob($route) {
		return $this->user->isCliAuthenticated() ? $this->execCliInBackground($route) : $this->execInBackground($route);
	}

	private function check_scheduler() {
		$jobs=$this->model_common_scheduler->get_jobs();
		foreach ($jobs as $job) {		
			// LAST_RUN only if the job really started: otherwise a job that
			// didn't start (server unreachable, certificate rejected) would be
			// marked as run and would skip the whole day
			if ($this->model_common_scheduler->check_job($job) && $this->startJob($job["CONTROLLER"])) {
				$this->model_common_scheduler->set_job_last_run_date($job["ID"]);
			}
		}
	}
}
?>
