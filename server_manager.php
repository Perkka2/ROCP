<?php
// Server Manager: what Gravity's tool of that name does, over the inter server's manager port (inter_manager.inc):
// the state of the zones, a message to everyone, the server rates, reloading a guild and shutting all zones down.
require 'memory.php';
require 'header.inc';
check_auth($_SERVER['PHP_SELF']); // checks for required access
require_once 'inter_manager.inc';

$slow_ping = 1000; // ms; a zone that answers later than this is shown as slow

function manager_post($name) {
	return isset($_POST[$name]) && is_string($_POST[$name]) ? trim(str_replace("\r\n", "\n", $_POST[$name])) : "";
}

// Rates are extra percent: 0 is normal, 50 is half as much again
function rate_text($percent) {
	return ($percent > 0 ? "+" : "") . $percent;
}

// The message in the character set of the game client; false when it has letters that set does not have
function game_text($text) {
	global $CONFIG_inter_charset;
	if (!preg_match('/[^\x20-\x7e]/', $text)) {
		return $text;
	}
	if ($CONFIG_inter_charset == "" || !function_exists('iconv')) {
		return false;
	}
	return @iconv('UTF-8', $CONFIG_inter_charset, $text);
}

$is_set_up = $CONFIG_inter_ip != "" && (int)$CONFIG_inter_port > 0;
$action = manager_post('action');
$errors = array();
$message = "";
$new_rates = array();
$guild_search = isset($GET_guild) && is_string($GET_guild) ? trim($GET_guild) : "";

$manager = new InterManager();
$zones = false;
$states = array();
if ($is_set_up && $manager->connect($CONFIG_inter_ip, $CONFIG_inter_port)) {
	$zones = $manager->enter($CONFIG_inter_login, $CONFIG_inter_pass);
}

if ($action != "" && $zones === false) {
	$errors[] = "Nothing was sent: " . ($is_set_up ? $manager->error : "the inter server is not set up.");
	$message = manager_post('message');
}
elseif ($action == "Send Message") {
	// The game shows one line
	$message = trim(preg_replace('/\s+/', ' ', manager_post('message')));
	$text = game_text($message);
	if ($message == "") {
		$errors[] = "Write a message first.";
	}
	elseif ($text === false) {
		$errors[] = $CONFIG_inter_charset == "" ? "The message has letters outside A-Z. Set the character set of the game client (inter_charset in Edit Config) to send them."
			: "The message has letters the game client's character set ($CONFIG_inter_charset) does not have.";
	}
	elseif (strlen($text) > INTER_MESSAGE_MAX) {
		$errors[] = "The message is " . strlen($text) . " bytes long, the inter server takes " . INTER_MESSAGE_MAX . ".";
	}
	// Orders without an answer: logging in again shows that the inter server has read them
	elseif (!$manager->message($text) || $manager->enter($CONFIG_inter_login, $CONFIG_inter_pass) === false) {
		$errors[] = "The message may not have been sent. " . $manager->error;
	}
	else {
		$manager->close();
		add_admin_entry("Server manager: message to everyone: $message");
		redir("server_manager.php", "The message was sent to every zone.");
	}
}
elseif ($action == "Change Rates") {
	$names = array('exp' => "Experience", 'death' => "Experience lost at death", 'drop' => "Item drops");
	$values = array();
	foreach ($names as $rate => $name) {
		$new_rates[$rate] = manager_post($rate);
		if (!preg_match('/^[+-]?\d{1,6}$/', $new_rates[$rate])) {
			$errors[] = "$name: give a whole percentage, 0 for normal.";
			continue;
		}
		$values[$rate] = (int)$new_rates[$rate];
	}
	if (count($errors) == 0) {
		$rates_manager = new InterManager();
		$changed = $rates_manager->connect($CONFIG_inter_ip, $CONFIG_inter_port) && $rates_manager->set_rates($CONFIG_rates_login, $CONFIG_rates_pass, $values['exp'], $values['death'], $values['drop']);
		$rates_manager->close();
		if ($changed) {
			$manager->close();
			$text = "experience " . rate_text($values['exp']) . " %, lost at death " . rate_text($values['death']) . " %, drops " . rate_text($values['drop']) . " %";
			add_admin_entry("Server manager: rates: $text");
			redir("server_manager.php", "The rates were changed: $text.");
		}
		$errors[] = "The rates were not changed. " . $rates_manager->error;
	}
}
elseif ($action == "Reload Guild" || $action == "Reload Alliances") {
	$guild = (int)manager_post('guild_id');
	$result = execute_query(query_format(GUILD_SHOW_EDIT, $guild), "server_manager.php");
	if ($result->RowCount() == 0) {
		$errors[] = "There is no guild with that number.";
	}
	else {
		$name = $result->fields[1];
		$guild_search = $name;
		$alliances = $action == "Reload Alliances";
		$what = $alliances ? "alliances of the guild" : "guild";
		$done = $manager->reload_guild($guild, $alliances);
		if ($done === null) {
			$errors[] = "The $what $name may not have been reloaded. " . $manager->error;
		}
		elseif (!$done) {
			$errors[] = "The inter server did not reload the $what $name. It has the guild not in use, and then reads it from the database when a member logs in, or it could not read the database.";
		}
		else {
			$manager->close();
			add_admin_entry("Server manager: reloaded the $what $name ($guild)");
			redir("server_manager.php?guild=" . urlencode($name), "The $what " . html_escape($name) . " was reloaded.");
		}
	}
}
elseif ($action == "Shut Down All Zones") {
	if (manager_post('confirm') != "SHUT DOWN") {
		$errors[] = "The zones were not shut down: type SHUT DOWN in capitals to confirm.";
	}
	elseif (!$manager->shut_down_zones(count($zones) > 0 ? $zones[0] : 0, $CONFIG_inter_pass)
		|| $manager->enter($CONFIG_inter_login, $CONFIG_inter_pass) === false) {
		$errors[] = "The order may not have arrived. " . $manager->error;
	}
	else {
		$manager->close();
		add_admin_entry("Server manager: shut down all zones");
		redir("server_manager.php", "The order to shut down was sent to every zone. Restart the zone programs on the server to let players in again.");
	}
}

if ($zones !== false) {
	$states = $manager->zone_states($zones);
}
$manager->close();

$players = 0;
$online = 0;
foreach ($states as $state) {
	if ($state['state'] == 'online') {
		$players += $state['players'];
		$online++;
	}
}
$rates = $manager->rates;
$known = $zones !== false;

echo "<div class=\"homePage\">";
foreach ($errors as $error_text) {
	echo "<div class=\"noticeBox\">" . html_escape($error_text) . "</div>";
}
if (!$is_set_up) {
	echo "<div class=\"noticeBox\">The inter server is not set up. Fill in inter_ip, inter_port, inter_login and inter_pass in
		<a href=\"edit_config.php\">Edit Config</a>. The port is the one in the inter server's settings, the login is the line in its passwd.txt.</div>";
}
elseif (!$known && $action == "") {
	echo "<div class=\"noticeBox\">" . html_escape($manager->error) . " <a href=\"server_manager.php\">Try again</a></div>";
}

echo "<div class=\"homeSection\"><div class=\"mytitle homeTitle\">Server Manager</div>
	<div class=\"infoTiles\">
		<div class=\"infoTile\"><div class=\"infoNumber\">" . ($known ? number_format($players) : "-") . "</div><div class=\"infoLabel\">Players online</div></div>
		<div class=\"infoTile\"><div class=\"infoNumber\">" . ($known ? "$online / " . count($states) : "-") . "</div><div class=\"infoLabel\">Zones online</div></div>
		<div class=\"infoTile\"><div class=\"infoNumber\">" . ($rates ? rate_text($rates['exp']) . " / " . rate_text($rates['death']) . " / " . rate_text($rates['drop']) : "-") . "</div>
			<div class=\"infoLabel\">Exp / Death / Drops, extra %</div></div>
	</div>";
if ($known) {
	echo "<table class=\"contentTable\">
		<tr class=\"myheader\"><td>Zone</td><td>Status</td><td>Players</td><td>Ping</td><td>Loops per second</td></tr>";
	foreach ($states as $zone => $state) {
		$answered = $state['state'] == 'online';
		if ($answered) {
			$status = $state['ping'] > $slow_ping ? array('slow', "Slow") : array('online', "Online");
		}
		else {
			$status = $state['state'] == 'offline' ? array('offline', "Offline") : array('slow', "No answer");
		}
		echo "<tr class=\"mycell\"><td>Zone " . (int)$zone . "</td>
			<td><span class=\"statusDot $status[0]\"></span>$status[1]</td>
			<td>" . ($answered ? number_format($state['players']) : "-") . "</td>
			<td>" . ($answered ? $state['ping'] . " ms" : "-") . "</td>
			<td>" . ($answered ? number_format($state['loops']) : "-") . "</td></tr>";
	}
	echo "</table>";
}
echo "<div class=\"newsInfo accountNote\">Checked " . date("H:i:s") . ". <a href=\"server_manager.php\">Refresh</a></div>
	</div>";

$disabled = $known ? "" : " disabled";
echo "<div class=\"orderPair\">
	<div class=\"homeSection\"><div class=\"mytitle homeTitle\">Message to Everyone</div>
		<form action=\"server_manager.php\" method=\"POST\" class=\"accountForm\">
			<label>Message <textarea name=\"message\" class=\"myctl\" rows=\"3\" maxlength=\"" . INTER_MESSAGE_MAX . "\">" . html_escape($message) . "</textarea></label>
			<div class=\"newsInfo\">Every player on every zone sees it at once. Up to " . INTER_MESSAGE_MAX . " bytes, on one line.</div>
			<input type=\"submit\" name=\"action\" class=\"myctl\" value=\"Send Message\"$disabled>
		</form>
	</div>";

$fields = array('exp' => "Experience, extra %", 'death' => "Experience lost at death, extra %", 'drop' => "Item drops, extra %");
echo "<div class=\"homeSection\"><div class=\"mytitle homeTitle\">Rates</div>
		<form action=\"server_manager.php\" method=\"POST\" class=\"accountForm\">";
foreach ($fields as $rate => $label) {
	$value = isset($new_rates[$rate]) ? $new_rates[$rate] : ($rates ? $rates[$rate] : "");
	echo "<label>$label <input type=\"text\" name=\"$rate\" class=\"myctl\" maxlength=\"7\" value=\"" . html_escape($value) . "\"></label>";
}
echo "<div class=\"newsInfo\">On top of the normal rates: 0 is normal, 50 is half as much again, -100 at death means nothing is lost.
				Takes effect at once on all zones and stays after a restart.</div>
			<input type=\"submit\" name=\"action\" class=\"myctl\" value=\"Change Rates\"$disabled>
		</form>
	</div>";

echo "<div class=\"homeSection\"><div class=\"mytitle homeTitle\">Guild Data</div>
		<form action=\"server_manager.php\" method=\"GET\" class=\"accountForm\">
			<label>Guild name or number <input type=\"text\" name=\"guild\" class=\"myctl\" maxlength=\"24\" value=\"" . html_escape($guild_search) . "\"></label>
			<input type=\"submit\" class=\"myctl\" value=\"Look Up\">
		</form>";
if ($guild_search != "") {
	$result = execute_query(query_format(GUILDNAME_TO_GUILDID, $guild_search), "server_manager.php");
	$guild = $result->RowCount() > 0 ? (int)$result->fields[0] : (ctype_digit($guild_search) ? (int)$guild_search : 0);
	$result = execute_query(query_format(GUILD_SHOW_EDIT, $guild), "server_manager.php");
	if ($result->RowCount() == 0) {
		echo "<div class=\"newsItem\">There is no guild " . html_escape($guild_search) . ".</div>";
	}
	else {
		$relations = array(0 => array(), 1 => array());
		$allies = execute_query(query_format(SHOW_GUILD_ALLIANCE, $guild), "server_manager.php");
		while ($line = $allies->FetchRow()) {
			$relations[$line[0] == 0 ? 0 : 1][] = html_escape($line[1]);
		}
		echo "<div class=\"newsItem\"><div class=\"newsMessage\">" . html_escape($result->fields[1]) . "</div>
			<div class=\"newsInfo\">Number $guild, master " . html_escape($result->fields[2]) . ", level " . (int)$result->fields[3] . ", " . number_format($result->fields[4]) . " experience<br>
				Allies: " . ($relations[0] ? implode(", ", $relations[0]) : "none") . "<br>
				Enemies: " . ($relations[1] ? implode(", ", $relations[1]) : "none") . "</div></div>
		<form action=\"server_manager.php\" method=\"POST\" class=\"accountForm\">
			<input type=\"hidden\" name=\"guild_id\" value=\"$guild\">
			<input type=\"submit\" name=\"action\" class=\"myctl\" value=\"Reload Guild\"$disabled>
			<input type=\"submit\" name=\"action\" class=\"myctl\" value=\"Reload Alliances\"$disabled>
		</form>";
	}
}
echo "<div class=\"newsInfo accountNote\">For a guild that was changed in the database while its members play. Reload Guild takes over
			a level or experience that is higher than the server's own, never a lower one. Reload Alliances takes over the whole list.</div>
	</div>";

echo "<div class=\"homeSection\"><div class=\"mytitle homeTitle\">Shut Down</div>
		<form action=\"server_manager.php\" method=\"POST\" class=\"accountForm\">
			<div class=\"newsInfo\">Saves the guilds, disconnects every player and lets nobody in again, on <b>every</b> zone; the inter server cannot do it for
				a single one. The zone programs keep running: close and start them on the server itself.</div>
			<label>Type SHUT DOWN to confirm <input type=\"text\" name=\"confirm\" class=\"myctl\" maxlength=\"9\" autocomplete=\"off\"></label>
			<input type=\"submit\" name=\"action\" class=\"myctl dangerButton\" value=\"Shut Down All Zones\"$disabled>
		</form>
	</div>
</div>";

$result = execute_query(MANAGER_LOG, "server_manager.php");
echo "<div class=\"homeSection orderLog\"><div class=\"mytitle homeTitle\">Recent Orders</div>";
if ($result->RowCount() == 0) {
	echo "<div class=\"newsItem\">No orders given here yet.</div>";
}
while ($line = $result->FetchRow()) {
	echo "<div class=\"newsItem\"><div class=\"newsMessage\">" . html_escape(ucfirst(substr($line[2], strlen("Server manager: ")))) . "</div>"
		. "<div class=\"newsInfo\">" . html_escape($line[1]) . ", " . html_escape(date("M j, Y H:i", strtotime($line[0]))) . "</div></div>";
}
echo "<div class=\"newsInfo accountNote\">From the admin log.</div></div>
</div>
";

require 'footer.inc';
?>
