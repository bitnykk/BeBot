<?php
/*
* AorCoverage.php - for AOR dynamic pooling context :
* joins & leaves org/raid channels assigned by ChatbotControl.
*
* BeBot - An Anarchy Online & Age of Conan Chat Automaton
* Copyright (C) 2004 Jonas Jax
* Copyright (C) 2005-2020 J-Soft and the BeBot development team.
*
* Developed by:
* - Alreadythere (RK2)
* - Blondengy (RK1)
* - Blueeagl3 (RK1)
* - Glarawyn (RK1)
* - Khalem (RK1)
* - Naturalistic (RK1)
* - Temar (RK1)
* - Bitnykk (RK5) + Bmscopel (AOR) contribution
*
* See Credits file for all acknowledgements.
*
*  This program is free software; you can redistribute it and/or modify
*  it under the terms of the GNU General Public License as published by
*  the Free Software Foundation; version 2 of the License only.
*
*  This program is distributed in the hope that it will be useful,
*  but WITHOUT ANY WARRANTY; without even the implied warranty of
*  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
*  GNU General Public License for more details.
*
*  You should have received a copy of the GNU General Public License
*  along with this program; if not, write to the Free Software
*  Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA  02111-1307
*  USA
*/
$aorcoverage = new AorCoverage($bot);
/*
The Class itself...
*/
class AorCoverage extends BaseActiveModule
{
	private const MUTE = 0x01010000;
	private const FAILSAFE_SECONDS = 15;

	private string $url;
	private string $token;
	private string $pool;
	private int $max;
	private int $capacity;
	private int $lastSync = 0;
	private bool $failed = false;

	function __construct(&$bot)
	{
		parent::__construct($bot, get_class($this));
		$this->bot->core("settings")->create("Aor", "CoverageURL", "", "URL:port for the ChatBotControl service access.");
		$this->url = $this->bot->core("settings")->get("Aor", "CoverageURL");
		$this->bot->core("settings")->create("Aor", "CoverageToken", "", "Secured token expected by the ChatBotControl service.");
		$this->token = $this->bot->core("settings")->get("Aor", "CoverageToken");
		$this->pool = $bot->guildbot ? 'org' : 'raid';
		$this->bot->core("settings")->create("Aor", "CoverageMax", 50, "Maximal number of ressources/players to cover per unit.");
		$this->max = $this->bot->core("settings")->get("Aor", "CoverageMax");
		$this->capacity = max(1, $this->max);
		if ($bot->checkaor && $this->url !== '' && $this->token !== '') {
			// A shared bot belongs to no single org or raid, whatever its config says.
			$bot->coverage_enabled = true;
			$bot->guildid = -1;
			$bot->raidid = -1;
			$this->register_event("cron", "5sec");
		}
	}

	function command_handler($name, $msg, $origin)
	{
		// no command to support
	}

	function cron()
	{
		$joined = array();
		foreach ($this->bot->coverage_gids as $gid => $id) {
			if ($this->bot->aoc->group_status($gid) !== false) {
				$joined[] = $id;
			}
		}

		$channels = $this->sync($joined);
		if ($channels === null) {
			// The controller reassigns after 20s of silence, so leave before that.
			if (!empty($this->bot->coverage_gids) && time() - $this->lastSync >= self::FAILSAFE_SECONDS) {
				foreach ($this->bot->coverage_gids as $gid => $id) {
					$this->leave($gid, $id);
				}
			}
			return;
		}
		$this->lastSync = time();
		$leaders = $channels['leaders'];

		$this->bot->coverage_leaders = array();
		$desired = array();
		foreach ($channels['channels'] as $id) {
			$id = (int)$id;
			if ($id > 0) {
				$desired[$this->incomingGid($id)] = $id;
				if (isset($leaders[$id])) {
					$this->bot->coverage_leaders[$this->incomingGid($id)] = (int)$leaders[$id];
				}
			}
		}
		foreach ($this->bot->coverage_gids as $gid => $id) {
			if (!isset($desired[$gid])) {
				$this->leave($gid, $id);
			}
		}
		foreach ($desired as $gid => $id) {
			$this->bot->coverage_gids[$gid] = $id;
			// Repeated joins are ignored by the server and recover a recreated channel.
			$this->setChannel($id, 0);
		}
	}

	private function sync(array $joined): ?array
	{
		$curl = curl_init(rtrim($this->url, '/') . '/sync');
		curl_setopt_array($curl, array(
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => json_encode(array(
				'bot' => $this->bot->botname,
				'pool' => $this->pool,
				'capacity' => $this->capacity,
				'joined' => $joined
			)),
			CURLOPT_HTTPHEADER => array('Content-Type: application/json', 'Authorization: Bearer ' . $this->token),
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 1,
			CURLOPT_TIMEOUT => 2
		));
		$body = curl_exec($curl);
		$status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
		$data = ($body !== false && $status === 200) ? json_decode($body, true) : null;
		if (!isset($data['channels']) || !is_array($data['channels'])) {
			if (!$this->failed) {
				$this->bot->log("AORCOVER", "ERROR", "Controller sync failed (HTTP " . $status . ")");
				$this->failed = true;
			}
			return null;
		}
		if ($this->failed) {
			$this->bot->log("AORCOVER", "STATUS", "Controller sync restored");
			$this->failed = false;
		}
		return $data + array('leaders' => array());
	}

	private function incomingGid(int $id): string
	{
		return pack("C", $this->pool === 'org' ? 0x03 : 0x8F) . pack("N", $id);
	}

	// ChatEngine reads raid ids little-endian on join/leave, org ids either way.
	private function setChannel(int $id, int $status): bool
	{
		$gid = $this->pool === 'org'
			? pack("C", 0x03) . pack("N", $id)
			: pack("C", 0x8F) . pack("V", $id);
		return (bool)$this->bot->aoc->send_packet(
			new AOChatPacket("out", AOCP_GROUP_DATA_SET, array($gid, $status, "\0"))
		);
	}

	private function leave(string $gid, int $id): void
	{
		if ($this->setChannel($id, self::MUTE)) {
			$this->bot->aoc->group_forget($gid);
			unset($this->bot->coverage_gids[$gid]);
			$this->bot->log("AORCOVER", "STATUS", "Left " . $this->pool . " channel " . $id);
		}
	}
}
?>
