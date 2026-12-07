<?php
/**
 * Collects the headers and the body of the HTTP response and sends them in
 * output(), applying gzip compression when requested and supported by the client.
 */
class Response {
	private $headers = array();
	private $compressionLevel = 0;
	private $output;

	public function addHeader($header) {
		$this->headers[] = $header;
	}

	public function redirect($url) {
		header('Location: ' . $url);
		exit();
	}

	public function setCompression($level) {
		$this->compressionLevel = $level;
	}

	public function setOutput($output) {
		$this->output = $output;
	}

	// The encoding to use from the client's Accept-Encoding, null for none:
	// gzip first (x-gzip is the same thing under the name of old browsers);
	// one refused with q=0 doesn't count.
	private function clientEncoding() {
		$accepted = array();
		$header = isset($_SERVER['HTTP_ACCEPT_ENCODING']) ? (string) $_SERVER['HTTP_ACCEPT_ENCODING'] : '';

		foreach (explode(',', $header) as $item) {
			$parts = explode(';', $item);
			$name = strtolower(trim($parts[0]));
			$quality = 1.0;

			foreach (array_slice($parts, 1) as $param) {
				$param = explode('=', $param, 2);

				if (strtolower(trim($param[0])) === 'q' && isset($param[1])) {
					$quality = (float) trim($param[1]);
				}
			}

			if ($name !== '' && $quality > 0) {
				$accepted[$name] = true;
			}
		}

		foreach (array('gzip', 'x-gzip') as $encoding) {
			if (isset($accepted[$encoding])) {
				return $encoding;
			}
		}

		return null;
	}

	// a Content-Encoding set already (by a controller here, or with header()
	// directly): the body is encoded already, compressing it again would
	// make it unreadable
	private function hasContentEncoding() {
		foreach (array_merge($this->headers, headers_list()) as $header) {
			if (stripos(ltrim($header), 'content-encoding:') === 0) {
				return true;
			}
		}

		return false;
	}

	private function compress($data, $level) {
		$level = min(9, max(1, (int) $level));

		if (!extension_loaded('zlib') || ini_get('zlib.output_compression') || $this->hasContentEncoding()) {
			return $data;
		}

		if (headers_sent() || connection_status() !== CONNECTION_NORMAL) {
			return $data;
		}

		// the body depends on the client's Accept-Encoding: caches and proxies
		// must keep the two versions apart
		$this->addHeader('Vary: Accept-Encoding');

		$encoding = $this->clientEncoding();

		if ($encoding === null) {
			return $data;
		}

		$compressed = gzencode($data, $level);

		if ($compressed === false) {
			return $data;
		}

		$this->addHeader('Content-Encoding: ' . $encoding);

		return $compressed;
	}

	public function output() {
		// a page that is only "0" is output too
		if ($this->output === null || $this->output === '') {
			return;
		}

		$body = ((int) $this->compressionLevel > 0) ? $this->compress((string) $this->output, $this->compressionLevel) : (string) $this->output;

		if (!headers_sent()) {
			foreach ($this->headers as $header) {
				header($header, true);
			}
		}

		echo $body;
	}
}
?>
