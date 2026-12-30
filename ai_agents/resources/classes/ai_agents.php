<?php

/*
	FusionPBX - AI Agent
	Copyright (c) VOIPEGYPT - https://voipegypt.com
	License: MPL 1.1

	Connects PBX calls to AI agents: ElevenLabs, Vapi and Retell AI over SIP,
	or a local Ollama model that the PBX itself talks to (speech-to-text ->
	Ollama -> text-to-speech, one turn at a time, run by the Lua app).

	Data is per domain:
	  v_ai_agent_providers  one row per provider account (API key, optional SIP digest login)
	  v_ai_agents     one row per agent: extension number -> remote agent

	Saving an agent writes a dialplan in the domain's context that matches the
	agent's extension and runs app.lua ai_agents, which looks the agent up
	and bridges the call to the provider (see resources/scripts/app/ai_agents).
*/

class ai_agents {

	const APP_UUID = '2e428156-523a-4e6a-a25f-0cb15bd03272';
	const APP_NAME = 'ai_agents';

	const PROVIDERS = [
		'elevenlabs' => 'ElevenLabs',
		'vapi' => 'Vapi',
		'retell' => 'Retell AI',
		'ollama' => 'Ollama (local)',
	];

	private $database;

	public function __construct() {
		$this->database = new database;
	}

	/**
	 * Default settings for the app, overridden by Domain Settings of the domain.
	 */
	public function settings($domain_uuid) {
		$result = [
			'sip_profile' => 'public',
			'elevenlabs_sip_host' => 'sip.rtc.elevenlabs.io;transport=tcp',
			'vapi_sip_host' => 'sip.vapi.ai',
			'retell_sip_host' => 'sip.retellai.com;transport=tcp',
			'api_timeout' => '8',
			'dialplan_order' => '101',
			'ollama_timeout' => '60',
			'ollama_max_turns' => '20',
			'ollama_max_speech' => '30',
			'ollama_silence_seconds' => '2',
			'ollama_silence_threshold' => '200',
			'speech_timeout' => '30',
		];
		$sql = "select default_setting_subcategory as k, default_setting_value as v from v_default_settings ";
		$sql .= "where default_setting_category = 'ai_agents' and default_setting_enabled = 'true' ";
		foreach ((array)$this->database->select($sql, null, 'all') as $row) {
			if ($row['v'] !== '') $result[$row['k']] = $row['v'];
		}
		if (is_uuid($domain_uuid)) {
			$sql = "select domain_setting_subcategory as k, domain_setting_value as v from v_domain_settings ";
			$sql .= "where domain_uuid = :domain_uuid and domain_setting_category = 'ai_agents' and domain_setting_enabled = 'true' ";
			foreach ((array)$this->database->select($sql, ['domain_uuid' => $domain_uuid], 'all') as $row) {
				if ($row['v'] !== '') $result[$row['k']] = $row['v'];
			}
		}
		return $result;
	}

	// ---------------------------------------------------------------------
	// data access (always scoped to a domain)
	// ---------------------------------------------------------------------

	public function get_providers($domain_uuid, $enabled_only = false) {
		$sql = "select * from v_ai_agent_providers where domain_uuid = :domain_uuid ";
		if ($enabled_only) $sql .= "and provider_enabled = 'true' ";
		$sql .= "order by provider_name asc ";
		return (array)$this->database->select($sql, ['domain_uuid' => $domain_uuid], 'all');
	}

	public function get_provider($domain_uuid, $provider_uuid) {
		if (!is_uuid($domain_uuid) || !is_uuid($provider_uuid)) return null;
		$sql = "select * from v_ai_agent_providers where domain_uuid = :domain_uuid and ai_agent_provider_uuid = :uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $domain_uuid, 'uuid' => $provider_uuid], 'row');
		return is_array($row) ? $row : null;
	}

	public function get_agents($domain_uuid) {
		$sql = "select a.*, p.provider_type, p.provider_name from v_ai_agents a ";
		$sql .= "left join v_ai_agent_providers p on p.ai_agent_provider_uuid = a.ai_agent_provider_uuid ";
		$sql .= "where a.domain_uuid = :domain_uuid order by natural_sort(a.agent_extension) asc ";
		return (array)$this->database->select($sql, ['domain_uuid' => $domain_uuid], 'all');
	}

	public function get_agent($domain_uuid, $agent_uuid) {
		if (!is_uuid($domain_uuid) || !is_uuid($agent_uuid)) return null;
		$sql = "select * from v_ai_agents where domain_uuid = :domain_uuid and ai_agent_uuid = :uuid ";
		$row = $this->database->select($sql, ['domain_uuid' => $domain_uuid, 'uuid' => $agent_uuid], 'row');
		return is_array($row) ? $row : null;
	}

	/**
	 * Returns an error message when the extension number is already used in
	 * the domain (extension, other agent, or another dialplan's number).
	 */
	public function extension_conflict($domain_uuid, $extension, $own_agent_uuid = null, $own_dialplan_uuid = null) {
		$sql = "select count(*) from v_extensions where domain_uuid = :domain_uuid and (extension = :ext or number_alias = :ext) ";
		if ($this->database->select($sql, ['domain_uuid' => $domain_uuid, 'ext' => $extension], 'column') > 0) {
			return "Extension $extension is already a user extension in this domain.";
		}
		$sql = "select count(*) from v_ai_agents where domain_uuid = :domain_uuid and agent_extension = :ext ";
		$parameters = ['domain_uuid' => $domain_uuid, 'ext' => $extension];
		if (is_uuid($own_agent_uuid)) {
			$sql .= "and ai_agent_uuid <> :own ";
			$parameters['own'] = $own_agent_uuid;
		}
		if ($this->database->select($sql, $parameters, 'column') > 0) {
			return "Another AI agent already uses $extension.";
		}
		$sql = "select dialplan_name from v_dialplans where domain_uuid = :domain_uuid and dialplan_number = :ext and dialplan_enabled = 'true' ";
		$parameters = ['domain_uuid' => $domain_uuid, 'ext' => $extension];
		if (is_uuid($own_dialplan_uuid)) {
			$sql .= "and dialplan_uuid <> :own ";
			$parameters['own'] = $own_dialplan_uuid;
		}
		$name = $this->database->select($sql, $parameters, 'column');
		if (!empty($name)) {
			return "$extension is already used by the dialplan \"$name\".";
		}
		return null;
	}

	// ---------------------------------------------------------------------
	// saving / deleting agents and their dialplan
	// ---------------------------------------------------------------------

	/**
	 * Save an agent (insert or update) together with its dialplan.
	 * $agent must contain domain_uuid and the agent fields; ai_agent_uuid
	 * and dialplan_uuid are created when missing.
	 */
	public function save_agent(array $agent, $domain_name) {
		if (!is_uuid($agent['ai_agent_uuid'] ?? null)) $agent['ai_agent_uuid'] = uuid();
		if (!is_uuid($agent['dialplan_uuid'] ?? null)) $agent['dialplan_uuid'] = uuid();
		$agent['agent_context'] = $domain_name;

		$settings = $this->settings($agent['domain_uuid']);

		//dialplan first: the agent row references it
		$array['dialplans'][0]['domain_uuid'] = $agent['domain_uuid'];
		$array['dialplans'][0]['dialplan_uuid'] = $agent['dialplan_uuid'];
		$array['dialplans'][0]['app_uuid'] = self::APP_UUID;
		$array['dialplans'][0]['dialplan_name'] = 'ai_agent.'.$agent['agent_name'];
		$array['dialplans'][0]['dialplan_number'] = $agent['agent_extension'];
		$array['dialplans'][0]['dialplan_context'] = $domain_name;
		$array['dialplans'][0]['dialplan_continue'] = 'false';
		$array['dialplans'][0]['dialplan_xml'] = $this->dialplan_xml($agent);
		$array['dialplans'][0]['dialplan_order'] = (int)$settings['dialplan_order'] ?: 101;
		$array['dialplans'][0]['dialplan_enabled'] = $agent['agent_enabled'] === 'true' ? 'true' : 'false';
		$array['dialplans'][0]['dialplan_description'] = 'AI Agent: '.$agent['agent_name'];

		$array['ai_agents'][0] = $agent;

		$p = new permissions;
		$p->add('dialplan_add', 'temp');
		$p->add('dialplan_edit', 'temp');

		$this->database->app_name = self::APP_NAME;
		$this->database->app_uuid = self::APP_UUID;
		$this->database->save($array);

		$p->delete('dialplan_add', 'temp');
		$p->delete('dialplan_edit', 'temp');

		$this->clear_cache($domain_name);

		//confirm both rows were written (save() reports errors inconsistently)
		$saved = $this->get_agent($agent['domain_uuid'], $agent['ai_agent_uuid']);
		$sql = "select count(*) from v_dialplans where dialplan_uuid = :uuid and domain_uuid = :domain_uuid ";
		$dialplan = $this->database->select($sql, ['uuid' => $agent['dialplan_uuid'], 'domain_uuid' => $agent['domain_uuid']], 'column');
		$ok = $saved && $saved['agent_extension'] === $agent['agent_extension'] && $dialplan > 0;
		return ['ok' => $ok, 'uuid' => $agent['ai_agent_uuid'], 'message' => $ok ? '' : 'The agent or its dialplan was not saved: '.$this->save_error()];
	}

	public function dialplan_xml(array $agent) {
		$extension = preg_quote($agent['agent_extension'], '/');
		$xml = "<extension name=\"".xml::sanitize('ai_agent.'.$agent['agent_name'])."\" continue=\"false\" uuid=\"".xml::sanitize($agent['dialplan_uuid'])."\">\n";
		$xml .= "	<condition field=\"destination_number\" expression=\"^".xml::sanitize($extension)."$\">\n";
		$xml .= "		<action application=\"set\" data=\"ai_agent_uuid=".xml::sanitize($agent['ai_agent_uuid'])."\"/>\n";
		$xml .= "		<action application=\"lua\" data=\"app.lua ai_agents\"/>\n";
		$xml .= "	</condition>\n";
		$xml .= "</extension>\n";
		return $xml;
	}

	/**
	 * Delete agents of a domain with their dialplans. Also removes the phone
	 * number this plugin created on the provider (best effort).
	 */
	public function delete_agents($domain_uuid, $domain_name, array $agent_uuids) {
		$array = [];
		$x = 0;
		foreach ($agent_uuids as $agent_uuid) {
			$agent = $this->get_agent($domain_uuid, $agent_uuid);
			if (!$agent) continue;
			if (!empty($agent['agent_provider_number_id'])) {
				$provider = $this->get_provider($domain_uuid, $agent['ai_agent_provider_uuid']);
				if ($provider) $this->unprovision($provider, $agent['agent_provider_number_id']);
			}
			$array['ai_agents'][$x]['ai_agent_uuid'] = $agent['ai_agent_uuid'];
			$array['ai_agents'][$x]['domain_uuid'] = $domain_uuid;
			if (is_uuid($agent['dialplan_uuid'])) {
				$array['dialplans'][$x]['dialplan_uuid'] = $agent['dialplan_uuid'];
				$array['dialplans'][$x]['domain_uuid'] = $domain_uuid;
				$array['dialplan_details'][$x]['dialplan_uuid'] = $agent['dialplan_uuid'];
				$array['dialplan_details'][$x]['domain_uuid'] = $domain_uuid;
			}
			$x++;
		}
		if (empty($array)) return 0;

		$p = new permissions;
		$p->add('dialplan_delete', 'temp');
		$p->add('dialplan_detail_delete', 'temp');
		$this->database->app_name = self::APP_NAME;
		$this->database->app_uuid = self::APP_UUID;
		$this->database->delete($array);
		$p->delete('dialplan_delete', 'temp');
		$p->delete('dialplan_detail_delete', 'temp');

		$this->clear_cache($domain_name);
		return $x;
	}

	/**
	 * Delete provider accounts of a domain. Agents that use one must be
	 * deleted or moved first, so the caller gets back the names it skipped.
	 */
	public function delete_providers($domain_uuid, array $provider_uuids) {
		$array = [];
		$skipped = [];
		$x = 0;
		foreach ($provider_uuids as $provider_uuid) {
			$provider = $this->get_provider($domain_uuid, $provider_uuid);
			if (!$provider) continue;
			$sql = "select count(*) from v_ai_agents where domain_uuid = :domain_uuid and ai_agent_provider_uuid = :uuid ";
			if ($this->database->select($sql, ['domain_uuid' => $domain_uuid, 'uuid' => $provider_uuid], 'column') > 0) {
				$skipped[] = $provider['provider_name'];
				continue;
			}
			$array['ai_agent_providers'][$x]['ai_agent_provider_uuid'] = $provider_uuid;
			$array['ai_agent_providers'][$x]['domain_uuid'] = $domain_uuid;
			$x++;
		}
		if (!empty($array)) {
			$this->database->app_name = self::APP_NAME;
			$this->database->app_uuid = self::APP_UUID;
			$this->database->delete($array);
		}
		return ['deleted' => $x, 'skipped' => $skipped];
	}

	public function save_provider(array $provider) {
		if (!is_uuid($provider['ai_agent_provider_uuid'] ?? null)) $provider['ai_agent_provider_uuid'] = uuid();
		$array['ai_agent_providers'][0] = $provider;
		$this->database->app_name = self::APP_NAME;
		$this->database->app_uuid = self::APP_UUID;
		$this->database->save($array);
		$saved = $this->get_provider($provider['domain_uuid'], $provider['ai_agent_provider_uuid']);
		$ok = $saved && $saved['provider_name'] === $provider['provider_name'];
		return ['ok' => $ok, 'uuid' => $provider['ai_agent_provider_uuid'], 'message' => $ok ? '' : 'The provider was not saved: '.$this->save_error()];
	}

	//first error text found in database->message (a message or a list of them)
	private function save_error() {
		$messages = $this->database->message;
		if (isset($messages['code'])) $messages = [$messages];
		foreach ((array)$messages as $m) {
			if (is_array($m) && isset($m['code']) && (int)$m['code'] >= 300) {
				return trim(($m['code'] ?? '').' '.($m['message'] ?? '').' '.($m['error']['message'] ?? ''));
			}
		}
		return 'unknown error';
	}

	private function clear_cache($domain_name) {
		$cache = new cache;
		$cache->delete("dialplan:".$domain_name);
	}

	// ---------------------------------------------------------------------
	// SIP target (what the Lua app dials) shown in the UI for reference
	// ---------------------------------------------------------------------

	public function sip_target(array $agent, $provider_type, array $settings) {
		if (!empty($agent['agent_sip_uri'])) return $agent['agent_sip_uri'];
		switch ($provider_type) {
			case 'elevenlabs':
				return 'sip:'.($agent['agent_sip_user'] ?: '<number>').'@'.$settings['elevenlabs_sip_host'];
			case 'vapi':
				return 'sip:'.($agent['agent_sip_user'] ?: '<sip user>').'@'.$settings['vapi_sip_host'];
			case 'retell':
				return 'sip:<call_id per call>@'.$settings['retell_sip_host'];
			case 'ollama':
				return 'answered by the PBX, model '.($agent['agent_remote_id'] ?: '?').' on Ollama';
		}
		return '';
	}

	// ---------------------------------------------------------------------
	// provider REST APIs
	// ---------------------------------------------------------------------

	private function http($method, $url, array $headers, $body = null, $timeout = 10) {
		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
		curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
		if ($body !== null) {
			$headers[] = 'Content-Type: application/json';
			curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES));
		}
		$headers[] = 'Accept: application/json';
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		$raw = curl_exec($ch);
		$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$error = curl_error($ch);
		curl_close($ch);
		$json = is_string($raw) ? json_decode($raw, true) : null;
		return ['code' => $code, 'json' => $json, 'raw' => is_string($raw) ? $raw : '', 'error' => $error];
	}

	private function api(array $provider, $method, $path, $body = null) {
		$key = trim($provider['provider_api_key'] ?? '');
		switch ($provider['provider_type']) {
			case 'elevenlabs':
				return $this->http($method, 'https://api.elevenlabs.io'.$path, ['xi-api-key: '.$key], $body);
			case 'vapi':
				$base = (strpos($this->settings($provider['domain_uuid'])['vapi_sip_host'], '.eu.') !== false) ? 'https://api.eu.vapi.ai' : 'https://api.vapi.ai';
				return $this->http($method, $base.$path, ['Authorization: Bearer '.$key], $body);
			case 'retell':
				return $this->http($method, 'https://api.retellai.com'.$path, ['Authorization: Bearer '.$key], $body);
			case 'ollama':
				$base = rtrim($provider['provider_url'] ?? '', '/');
				return $this->http($method, $base.$path, $key !== '' ? ['Authorization: Bearer '.$key] : [], $body, (int)$this->settings($provider['domain_uuid'])['ollama_timeout']);
		}
		return ['code' => 0, 'json' => null, 'raw' => '', 'error' => 'unknown provider'];
	}

	/**
	 * Short readable reason from a failed API response.
	 */
	private function api_error(array $r) {
		if ($r['error'] !== '') return $r['error'];
		$j = $r['json'];
		if (is_array($j)) {
			foreach (['detail', 'message', 'error_message', 'error'] as $k) {
				if (isset($j[$k])) {
					$v = $j[$k];
					if (is_array($v)) $v = $v['message'] ?? json_encode($v);
					return 'HTTP '.$r['code'].': '.$v;
				}
			}
		}
		return 'HTTP '.$r['code'].($r['raw'] !== '' ? ': '.substr(strip_tags($r['raw']), 0, 200) : '');
	}

	/**
	 * List the agents (assistants) of a provider account.
	 * Returns ['ok' => bool, 'agents' => [[id, name], ...], 'message' => string]
	 */
	public function remote_agents(array $provider) {
		$agents = [];
		switch ($provider['provider_type']) {
			case 'elevenlabs':
				$r = $this->api($provider, 'GET', '/v1/convai/agents?page_size=100');
				if ($r['code'] == 200 && isset($r['json']['agents'])) {
					foreach ($r['json']['agents'] as $a) $agents[$a['agent_id']] = $a['name'] ?? $a['agent_id'];
				}
				break;
			case 'vapi':
				$r = $this->api($provider, 'GET', '/assistant?limit=100');
				if ($r['code'] == 200 && is_array($r['json'])) {
					foreach ($r['json'] as $a) if (isset($a['id'])) $agents[$a['id']] = $a['name'] ?? $a['id'];
				}
				break;
			case 'retell':
				$r = $this->api($provider, 'POST', '/v2/list-agents', ['limit' => 1000]);
				if (in_array($r['code'], [404, 405])) {
					$r = $this->api($provider, 'GET', '/list-agents');
				}
				if ($r['code'] == 200 && is_array($r['json'])) {
					$items = $r['json']['items'] ?? $r['json'];
					foreach ($items as $a) if (isset($a['agent_id'])) $agents[$a['agent_id']] = $a['agent_name'] ?? $a['agent_id'];
				}
				break;
			case 'ollama':
				$r = $this->api($provider, 'GET', '/api/tags');
				if ($r['code'] == 200 && isset($r['json']['models'])) {
					foreach ($r['json']['models'] as $m) {
						$size = isset($m['size']) ? ' ('.round($m['size'] / 1e9, 1).' GB)' : '';
						$agents[$m['name']] = $m['name'].$size;
					}
				}
				break;
			default:
				return ['ok' => false, 'agents' => [], 'message' => 'unknown provider'];
		}
		if ($r['code'] != 200) {
			return ['ok' => false, 'agents' => [], 'message' => $this->api_error($r)];
		}
		asort($agents, SORT_NATURAL | SORT_FLAG_CASE);
		$list = [];
		foreach ($agents as $id => $name) $list[] = [$id, $name];
		return ['ok' => true, 'agents' => $list, 'message' => count($list).($provider['provider_type'] === 'ollama' ? ' model(s)' : ' agent(s)').' found'];
	}

	/**
	 * Ollama accounts: check the speech servers. Speaks a sentence with the
	 * text-to-speech server, then sends that audio to the speech-to-text server.
	 * Returns ['ok' => bool, 'message' => string]
	 */
	public function test_speech(array $provider) {
		$timeout = (int)$this->settings($provider['domain_uuid'])['speech_timeout'] ?: 30;
		$headers = !empty($provider['provider_speech_key']) ? ['Authorization: Bearer '.$provider['provider_speech_key']] : [];
		if (empty($provider['provider_tts_url'])) return ['ok' => false, 'message' => 'no text-to-speech URL'];

		$body = ['model' => $provider['provider_tts_model'] ?: 'tts-1', 'input' => 'Hello, this is a test of the phone system.', 'response_format' => 'wav'];
		//OpenAI requires a voice; most local servers accept its names too
		$voice = $this->first_voice($provider);
		$body['voice'] = $voice !== '' ? $voice : 'alloy';
		$r = $this->http('POST', $provider['provider_tts_url'], $headers, $body, $timeout);
		if ($r['code'] != 200 || strlen($r['raw']) < 1000) {
			return ['ok' => false, 'message' => 'text-to-speech: '.$this->api_error($r)];
		}
		$message = 'text-to-speech OK ('.round(strlen($r['raw']) / 1024).' KB)';
		if (empty($provider['provider_stt_url'])) return ['ok' => false, 'message' => $message.'; no speech-to-text URL'];

		$file = tempnam(sys_get_temp_dir(), 'ai_agent_').'.wav';
		file_put_contents($file, $r['raw']);
		$ch = curl_init($provider['provider_stt_url']);
		curl_setopt_array($ch, [
			CURLOPT_POST => true,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_TIMEOUT => $timeout,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_POSTFIELDS => [
				'file' => new CURLFile($file, 'audio/wav', 'test.wav'),
				'model' => $provider['provider_stt_model'] ?: 'whisper-1',
				'response_format' => 'json',
			],
		]);
		$raw = curl_exec($ch);
		$stt = ['code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE), 'raw' => is_string($raw) ? $raw : '', 'error' => curl_error($ch)];
		curl_close($ch);
		@unlink($file);
		$stt['json'] = json_decode($stt['raw'], true);
		if ($stt['code'] != 200 || !isset($stt['json']['text'])) {
			return ['ok' => false, 'message' => $message.'; speech-to-text: '.$this->api_error($stt)];
		}
		return ['ok' => true, 'message' => $message.'; speech-to-text heard: "'.trim($stt['json']['text']).'"'];
	}

	//voice of the first Ollama agent on this account, for the speech test
	private function first_voice(array $provider) {
		$sql = "select agent_voice from v_ai_agents where ai_agent_provider_uuid = :uuid and agent_voice <> '' limit 1 ";
		return (string)$this->database->select($sql, ['uuid' => $provider['ai_agent_provider_uuid'] ?? ''], 'column');
	}

	/**
	 * Create (or update) the SIP phone number on the provider so calls the PBX
	 * sends reach the agent. ElevenLabs: imports agent_sip_user as a SIP trunk
	 * number assigned to the agent. Vapi: creates sip:<agent_sip_user>@sip.vapi.ai
	 * assigned to the assistant. Retell needs nothing (calls are registered per call).
	 * Returns ['ok' => bool, 'number_id' => string|null, 'message' => string]
	 */
	public function provision(array $provider, array $agent, $domain_name) {
		$label = 'FusionPBX '.$domain_name.' '.$agent['agent_extension'];
		$number_id = $agent['agent_provider_number_id'] ?? '';
		$credentials = null;
		if (!empty($provider['provider_sip_username']) && !empty($provider['provider_sip_password'])) {
			$credentials = ['username' => $provider['provider_sip_username'], 'password' => $provider['provider_sip_password']];
		}

		switch ($provider['provider_type']) {
			case 'elevenlabs':
				if ($number_id !== '') {
					$r = $this->api($provider, 'PATCH', '/v1/convai/phone-numbers/'.rawurlencode($number_id), ['agent_id' => $agent['agent_remote_id']]);
					if ($r['code'] == 200) return ['ok' => true, 'number_id' => $number_id, 'message' => 'Number '.$agent['agent_sip_user'].' now answers with the selected agent.'];
					if ($r['code'] != 404) return ['ok' => false, 'number_id' => $number_id, 'message' => $this->api_error($r)];
				}
				$body = [
					'phone_number' => $agent['agent_sip_user'],
					'label' => $label,
					'provider' => 'sip_trunk',
					'agent_id' => $agent['agent_remote_id'],
				];
				if ($credentials) $body['inbound_trunk_config'] = ['credentials' => $credentials];
				$r = $this->api($provider, 'POST', '/v1/convai/phone-numbers', $body);
				if ($r['code'] == 200 || $r['code'] == 201) {
					$id = $r['json']['phone_number_id'] ?? '';
					return ['ok' => true, 'number_id' => $id, 'message' => 'Imported '.$agent['agent_sip_user'].' as a SIP trunk number on ElevenLabs.'];
				}
				return ['ok' => false, 'number_id' => null, 'message' => $this->api_error($r)];

			case 'vapi':
				$host = explode(';', $this->settings($agent['domain_uuid'])['vapi_sip_host'])[0];
				$sip_uri = 'sip:'.$agent['agent_sip_user'].'@'.$host;
				if ($number_id !== '') {
					$r = $this->api($provider, 'PATCH', '/phone-number/'.rawurlencode($number_id), ['assistantId' => $agent['agent_remote_id']]);
					if ($r['code'] == 200) return ['ok' => true, 'number_id' => $number_id, 'message' => $sip_uri.' now answers with the selected assistant.'];
					if ($r['code'] != 404) return ['ok' => false, 'number_id' => $number_id, 'message' => $this->api_error($r)];
				}
				$body = [
					'provider' => 'vapi',
					'sipUri' => $sip_uri,
					'assistantId' => $agent['agent_remote_id'],
					'name' => substr($label, 0, 40),
				];
				if ($credentials) $body['authentication'] = $credentials;
				$r = $this->api($provider, 'POST', '/phone-number', $body);
				if ($r['code'] == 200 || $r['code'] == 201) {
					return ['ok' => true, 'number_id' => $r['json']['id'] ?? '', 'message' => 'Created '.$sip_uri.' on Vapi.'];
				}
				return ['ok' => false, 'number_id' => null, 'message' => $this->api_error($r)];

			case 'retell':
				return ['ok' => true, 'number_id' => null, 'message' => 'Retell needs no number: each call is registered with the agent when it arrives.'];
			case 'ollama':
				return ['ok' => true, 'number_id' => null, 'message' => 'Ollama agents are answered by the PBX; nothing to provision.'];
		}
		return ['ok' => false, 'number_id' => null, 'message' => 'unknown provider'];
	}

	private function unprovision(array $provider, $number_id) {
		switch ($provider['provider_type']) {
			case 'elevenlabs':
				$this->api($provider, 'DELETE', '/v1/convai/phone-numbers/'.rawurlencode($number_id));
				break;
			case 'vapi':
				$this->api($provider, 'DELETE', '/phone-number/'.rawurlencode($number_id));
				break;
		}
	}

}

?>
