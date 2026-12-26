<?php
// Talks to the Aegis inter server the way Gravity's Server Manager does: the state of the zones, a message to
// everyone, the server rates, reloading a guild and shutting all zones down. Used by server_manager.php.
// Every packet starts with its number (2 bytes); all numbers are little-endian.

define('INTER_ENTER', 0x2af8);
define('INTER_STATE', 0x2af9);
define('INTER_MESSAGE', 0x2afa);
define('INTER_KILL_ALL', 0x2afb);
define('INTER_REFUSED', 0x2afc);
define('INTER_ZONES', 0x2afd);
define('INTER_ZONE_STATE', 0x2afe);
define('INTER_RELOAD_GUILD', 0x2b03);
define('INTER_GUILD_RELOADED', 0x2b04);
define('INTER_RELOAD_ALLIANCES', 0x2b05);
define('INTER_ALLIANCES_RELOADED', 0x2b06);
define('INTER_SET_RATES', 0x2b09);
define('INTER_RATES', 0x2b0a);
define('INTER_DISCONNECT', 0x2911);

// The inter server keeps 511 bytes of a message
define('INTER_MESSAGE_MAX', 511);

class InterManager {
	var $socket = false;
	var $error = "";
	// The rates as the inter server gave them last: array('exp', 'death', 'drop'), or null when it did not
	var $rates = null;

	function connect($host, $port, $timeout = 3) {
		$errno = 0;
		$errstr = "";
		$this->socket = @fsockopen($host, (int)$port, $errno, $errstr, $timeout);
		if (!$this->socket) {
			$this->error = "No answer from the inter server at $host:" . (int)$port . ".";
			return false;
		}
		return true;
	}

	function close() {
		if ($this->socket) {
			@fwrite($this->socket, pack('v', INTER_DISCONNECT));
			fclose($this->socket);
			$this->socket = false;
		}
	}

	function send($packet) {
		$sent = 0;
		while ($sent < strlen($packet)) {
			$written = @fwrite($this->socket, substr($packet, $sent));
			if (!$written) {
				$this->error = "The inter server closed the connection.";
				return false;
			}
			$sent += $written;
		}
		return true;
	}

	// Exactly $length bytes, or false when they have not all come by $deadline
	function read_bytes($length, $deadline) {
		$data = "";
		while (strlen($data) < $length) {
			$left = $deadline - microtime(true);
			if ($left <= 0) {
				$this->error = "The inter server did not answer in time.";
				return false;
			}
			stream_set_timeout($this->socket, (int)$left, (int)(($left - (int)$left) * 1000000) + 1);
			$part = fread($this->socket, $length - strlen($data));
			if ($part === false || $part === "") {
				$info = stream_get_meta_data($this->socket);
				if (!$info['timed_out']) {
					$this->error = "The inter server closed the connection.";
					return false;
				}
				continue;
			}
			$data .= $part;
		}
		return $data;
	}

	// Signed 32-bit numbers
	function read_ints($data) {
		$numbers = array();
		foreach (unpack('V*', $data) as $number) {
			$numbers[] = $number > 0x7fffffff ? $number - 4294967296 : $number;
		}
		return $numbers;
	}

	// The next packet as array(number, values), or false
	function read_packet($deadline) {
		$sizes = array(INTER_REFUSED => 4, INTER_ZONE_STATE => 16, INTER_RATES => 16,
			INTER_GUILD_RELOADED => 1, INTER_ALLIANCES_RELOADED => 1);
		$data = $this->read_bytes(2, $deadline);
		if ($data === false) {
			return false;
		}
		$head = unpack('vtype', $data);
		$type = $head['type'];
		if ($type == INTER_ZONES) {
			$data = $this->read_bytes(2, $deadline);
			if ($data === false) {
				return false;
			}
			$head = unpack('vlength', $data);
			if ($head['length'] < 4 || $head['length'] % 4 != 0) {
				$this->error = "The answer is not that of an inter server.";
				return false;
			}
			$size = $head['length'] - 4;
		}
		elseif (isset($sizes[$type])) {
			$size = $sizes[$type];
		}
		else {
			$this->error = "The answer is not that of an inter server.";
			return false;
		}
		$data = $size > 0 ? $this->read_bytes($size, $deadline) : "";
		if ($data === false) {
			return false;
		}
		if ($size == 1) {
			$values = array(ord($data));
		}
		else {
			$values = $size > 0 ? $this->read_ints($data) : array();
		}
		if ($type == INTER_RATES) {
			$this->rates = array('exp' => $values[1], 'death' => $values[2], 'drop' => $values[3]);
		}
		return array($type, $values);
	}

	// Reads until packet $type has come, over the others; its values, or false
	function wait_for($type, $timeout) {
		$deadline = microtime(true) + $timeout;
		while (($packet = $this->read_packet($deadline)) !== false) {
			if ($packet[0] == $type) {
				return $packet[1];
			}
		}
		return false;
	}

	// Logs in; the server numbers of the zones, or false
	function enter($login, $password) {
		if (!$this->send(pack('va24a24', INTER_ENTER, $login, $password))) {
			return false;
		}
		$deadline = microtime(true) + 3;
		while (($packet = $this->read_packet($deadline)) !== false) {
			if ($packet[0] == INTER_ZONES) {
				return $packet[1];
			}
			if ($packet[0] == INTER_REFUSED) {
				$this->error = "The inter server refused the manager login (inter_login and inter_pass in Edit Config, passwd.txt of the inter server).";
				return false;
			}
		}
		return false;
	}

	// The state of each zone: array(server number => array('state', 'players', 'loops', 'ping')).
	// All zones are asked at once, so zones that hang cost one wait together
	function zone_states($zones, $timeout = 2) {
		$states = array();
		$asked = array();
		foreach ($zones as $number => $zone) {
			$states[$zone] = array('state' => 'silent', 'players' => 0, 'loops' => 0, 'ping' => 0);
			$asked[$number] = microtime(true);
			if (!$this->send(pack('vVV', INTER_STATE, $zone, $number))) {
				return $states;
			}
		}
		$deadline = microtime(true) + $timeout;
		while (count($asked) > 0 && ($packet = $this->read_packet($deadline)) !== false) {
			if ($packet[0] != INTER_ZONE_STATE) {
				continue;
			}
			list($zone, $number, $players, $loops) = $packet[1];
			if (!isset($asked[$number]) || !isset($states[$zone])) {
				continue;
			}
			$states[$zone] = array('state' => $loops < 0 ? 'offline' : 'online', 'players' => $players, 'loops' => $loops,
				'ping' => (int)round((microtime(true) - $asked[$number]) * 1000));
			unset($asked[$number]);
		}
		return $states;
	}

	// A message to every player on every zone. $text is in the character set of the game client
	function message($text) {
		$text = substr($text, 0, INTER_MESSAGE_MAX) . "\0";
		return $this->send(pack('vvV', INTER_MESSAGE, strlen($text) + 8, 0) . $text);
	}

	// Saves the guilds, and every zone disconnects its players and accepts nobody any more (its program keeps running).
	// The inter server does this for all zones whichever number it gets
	function shut_down_zones($zone, $password) {
		return $this->send(pack('vVa24', INTER_KILL_ALL, $zone, $password));
	}

	// Changes the rates, in extra percent (the inter server itself makes them the thousandths newer zones count in, and
	// goes by limits of its own, not by the ones in its ServerExpInfoMgr.lua); true, or false with the reason in $error. Only on a connection without enter(): the login is
	// answered with the same packet, and older inter servers leave that one out
	function set_rates($login, $password, $exp, $death, $drop) {
		if (!$this->send(pack('va24a24VVV', INTER_SET_RATES, $login, $password, $exp, $death, $drop))) {
			return false;
		}
		$answer = $this->wait_for(INTER_RATES, 3);
		if ($answer === false) {
			return false;
		}
		if ($answer[0] == 0) {
			return true;
		}
		if ($answer[0] == 2) {
			$this->error = "The inter server refused the rates login (rates_login and rates_pass in Edit Config, ServerExpInfoMgr.lua of the inter server).";
		}
		elseif ($answer[0] == 3) {
			$this->error = "The inter server does not allow these rates. Its limits are built in: up to ASB 6 experience 0 to 300, lost at death -100 to 0, drops 0 to 200; on ASB 7 experience and drops 0 to 10000.";
		}
		else {
			$this->error = "The inter server did not change the rates (code $answer[0]).";
		}
		return false;
	}

	// Reloads one guild, or its alliances, from the database; true when the inter server did it, false when it did
	// not have the guild in memory, null without an answer
	function reload_guild($guild, $alliances) {
		if (!$this->send(pack('vV', $alliances ? INTER_RELOAD_ALLIANCES : INTER_RELOAD_GUILD, $guild))) {
			return null;
		}
		$answer = $this->wait_for($alliances ? INTER_ALLIANCES_RELOADED : INTER_GUILD_RELOADED, 5);
		return $answer === false ? null : $answer[0] != 0;
	}
}
?>
