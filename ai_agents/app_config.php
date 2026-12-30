<?php

	//application details
		$apps[$x]['name'] = 'AI Agent';
		$apps[$x]['uuid'] = '2e428156-523a-4e6a-a25f-0cb15bd03272';
		$apps[$x]['category'] = 'Switch';
		$apps[$x]['subcategory'] = '';
		$apps[$x]['version'] = '1.0.0';
		$apps[$x]['license'] = 'Mozilla Public License 1.1';
		$apps[$x]['url'] = '';
		$apps[$x]['description']['en-us'] = 'Connect calls to AI agents: ElevenLabs, Vapi and Retell AI over SIP, or a local Ollama model the PBX talks to through speech-to-text and text-to-speech. Each domain keeps its own provider accounts and agents; every agent gets an extension number and can be used as a destination.';

	//destinations: lets inbound routes, IVR menus, time conditions etc. pick an AI agent
		$y = 0;
		$apps[$x]['destinations'][$y]['type'] = "sql";
		$apps[$x]['destinations'][$y]['label'] = "ai_agents";
		$apps[$x]['destinations'][$y]['name'] = "ai_agents";
		$apps[$x]['destinations'][$y]['where'] = "where domain_uuid = '\${domain_uuid}' and agent_enabled = 'true' ";
		$apps[$x]['destinations'][$y]['order_by'] = "natural_sort(agent_extension) asc";
		$apps[$x]['destinations'][$y]['field']['ai_agent_uuid'] = "ai_agent_uuid";
		$apps[$x]['destinations'][$y]['field']['uuid'] = "ai_agent_uuid";
		$apps[$x]['destinations'][$y]['field']['name'] = "agent_name";
		$apps[$x]['destinations'][$y]['field']['destination'] = "agent_extension";
		$apps[$x]['destinations'][$y]['field']['extension'] = "agent_extension";
		$apps[$x]['destinations'][$y]['field']['description'] = "agent_description";
		$apps[$x]['destinations'][$y]['field']['context'] = "agent_context";
		$apps[$x]['destinations'][$y]['select_value']['dialplan'] = "transfer:\${destination} XML \${context}";
		$apps[$x]['destinations'][$y]['select_value']['ivr'] = "menu-exec-app:transfer \${destination} XML \${context}";
		$apps[$x]['destinations'][$y]['select_label'] = "\${destination} \${name} \${description}";

	//cache details
		$apps[$x]['cache']['key'] = "dialplan.\${agent_context}";

	//permission details
		$ai_agent_permissions = [
			'ai_agent_view', 'ai_agent_add', 'ai_agent_edit', 'ai_agent_delete',
			'ai_agent_provider_view', 'ai_agent_provider_add', 'ai_agent_provider_edit', 'ai_agent_provider_delete',
		];
		$y = 0;
		foreach ($ai_agent_permissions as $ai_agent_permission) {
			$apps[$x]['permissions'][$y]['name'] = $ai_agent_permission;
			if ($ai_agent_permission === 'ai_agent_view') {
				$apps[$x]['permissions'][$y]['menu']['uuid'] = '9623db1c-4911-4f46-8d1a-840ecaa0a270';
			}
			$apps[$x]['permissions'][$y]['groups'][] = 'superadmin';
			$apps[$x]['permissions'][$y]['groups'][] = 'admin';
			$y++;
		}
		unset($ai_agent_permissions, $ai_agent_permission);

	//default settings (each can be overridden per domain in Domain Settings, category ai_agents)
		$ai_agent_defaults = [
			['3521f894-9b13-48cf-b8ef-9f304eeaecf3', 'sip_profile', 'text', 'public', 'SIP profile used to send calls to the AI provider. It must have a public IP.'],
			['ee3e0dff-35ff-447c-abc6-61d0df80552f', 'elevenlabs_sip_host', 'text', 'sip.rtc.elevenlabs.io;transport=tcp', 'ElevenLabs SIP host and URI parameters. Calls go to sip:<number>@<this>.'],
			['20d5652a-7301-479b-8c5a-f2dda2a6a850', 'vapi_sip_host', 'text', 'sip.vapi.ai', 'Vapi SIP host (sip.eu.vapi.ai for EU accounts). Calls go to sip:<sip user>@<this>.'],
			['e1afd10f-278a-4acd-87cc-3090b131e8c5', 'retell_sip_host', 'text', 'sip.retellai.com;transport=tcp', 'Retell SIP host and URI parameters. Calls go to sip:<call_id>@<this>.'],
			['1710fa99-a643-491f-bd4b-037a10f26f7e', 'api_timeout', 'numeric', '8', 'Seconds to wait for a provider API (Retell registers every call through its API).'],
			['c6b6cf40-3670-44ef-8758-4e08967e8e95', 'dialplan_order', 'numeric', '101', 'Dialplan order of the extension created for each agent.'],
			['80c48601-d11e-4824-8536-9646702e2da9', 'ollama_timeout', 'numeric', '60', 'Ollama: seconds to wait for each reply from the model.'],
			['7d7f594a-6c9c-41d0-b26f-0900fc8a3261', 'ollama_max_turns', 'numeric', '20', 'Ollama: most caller/agent exchanges in one call before it ends.'],
			['350e4e38-bb6f-4492-850a-d9acd03e8f06', 'ollama_max_speech', 'numeric', '30', 'Ollama: longest caller utterance recorded, in seconds.'],
			['53966c72-8b62-4fc4-9ba3-e6377ea995af', 'ollama_silence_seconds', 'numeric', '2', 'Ollama: seconds of silence that end the caller\'s turn.'],
			['5a738bce-4fa3-431d-a695-91257ec0d006', 'ollama_silence_threshold', 'numeric', '200', 'Ollama: energy level below which audio counts as silence. Raise it on noisy lines.'],
			['470d3081-205b-4319-a568-a663d3832c50', 'speech_timeout', 'numeric', '30', 'Ollama: seconds to wait for the speech-to-text and text-to-speech servers.'],
		];
		$y = 0;
		foreach ($ai_agent_defaults as $ai_agent_default) {
			$apps[$x]['default_settings'][$y]['default_setting_uuid'] = $ai_agent_default[0];
			$apps[$x]['default_settings'][$y]['default_setting_category'] = 'ai_agents';
			$apps[$x]['default_settings'][$y]['default_setting_subcategory'] = $ai_agent_default[1];
			$apps[$x]['default_settings'][$y]['default_setting_name'] = $ai_agent_default[2];
			$apps[$x]['default_settings'][$y]['default_setting_value'] = $ai_agent_default[3];
			$apps[$x]['default_settings'][$y]['default_setting_enabled'] = 'true';
			$apps[$x]['default_settings'][$y]['default_setting_description'] = $ai_agent_default[4];
			$y++;
		}
		unset($ai_agent_defaults, $ai_agent_default);

	//schema: provider accounts (one or more per domain)
		$ai_agent_tables = [
			'v_ai_agent_providers' => [
				['domain_uuid', 'uuid', 'foreign', 'v_domains', 'domain_uuid'],
				['ai_agent_provider_uuid', 'uuid', 'primary'],
				['provider_type', 'text', '', '', '', 'elevenlabs, vapi, retell or ollama.'],
				['provider_name', 'text', '', '', '', 'A name for this account.'],
				['provider_api_key', 'text', '', '', '', 'API key of the provider account.'],
				['provider_sip_username', 'text', '', '', '', 'Optional SIP digest username the provider expects on calls from the PBX.'],
				['provider_sip_password', 'text', '', '', '', 'Optional SIP digest password.'],
				['provider_url', 'text', '', '', '', 'Ollama: base URL of the server, e.g. http://192.168.1.10:11434'],
				['provider_stt_url', 'text', '', '', '', 'Ollama: OpenAI-compatible speech-to-text endpoint (/v1/audio/transcriptions).'],
				['provider_stt_model', 'text', '', '', '', 'Ollama: speech-to-text model, e.g. whisper-1 or Systran/faster-whisper-small.'],
				['provider_tts_url', 'text', '', '', '', 'Ollama: OpenAI-compatible text-to-speech endpoint (/v1/audio/speech).'],
				['provider_tts_model', 'text', '', '', '', 'Ollama: text-to-speech model, e.g. tts-1 or speaches-ai/piper-en_US-amy-medium.'],
				['provider_speech_key', 'text', '', '', '', 'Ollama: optional API key for the speech servers.'],
				['provider_enabled', 'text', '', '', '', 'true or false.'],
				['provider_description', 'text', '', '', '', 'Description.'],
			],
			'v_ai_agents' => [
				['domain_uuid', 'uuid', 'foreign', 'v_domains', 'domain_uuid'],
				['ai_agent_uuid', 'uuid', 'primary'],
				['ai_agent_provider_uuid', 'uuid', 'foreign', 'v_ai_agent_providers', 'ai_agent_provider_uuid'],
				['dialplan_uuid', 'uuid', 'foreign', 'v_dialplans', 'dialplan_uuid'],
				['agent_name', 'text', '', '', '', 'Name of the agent.'],
				['agent_extension', 'text', '', '', '', 'Extension number that reaches the agent.'],
				['agent_context', 'text', '', '', '', 'Dialplan context (the domain name).'],
				['agent_remote_id', 'text', '', '', '', 'Agent or assistant ID on the provider; the model name for Ollama.'],
				['agent_sip_user', 'text', '', '', '', 'SIP user part: the imported number (ElevenLabs) or SIP URI name (Vapi).'],
				['agent_sip_uri', 'text', '', '', '', 'Optional full SIP URI that overrides the built one.'],
				['agent_provider_number_id', 'text', '', '', '', 'ID of the phone number created on the provider by Provision.'],
				['agent_prompt', 'text', '', '', '', 'Ollama: instructions (system prompt) for the model.'],
				['agent_greeting', 'text', '', '', '', 'Ollama: first sentence spoken when the call is answered.'],
				['agent_voice', 'text', '', '', '', 'Ollama: text-to-speech voice.'],
				['agent_language', 'text', '', '', '', 'Ollama: language code for speech-to-text, e.g. en or ar. Empty detects it.'],
				['agent_fallback', 'text', '', '', '', 'Destination used when the AI provider cannot be reached.'],
				['agent_record', 'text', '', '', '', 'Record the call: true or false.'],
				['agent_enabled', 'text', '', '', '', 'true or false.'],
				['agent_description', 'text', '', '', '', 'Description.'],
			],
		];
		$y = 0;
		foreach ($ai_agent_tables as $ai_agent_table => $ai_agent_fields) {
			$apps[$x]['db'][$y]['table']['name'] = $ai_agent_table;
			$apps[$x]['db'][$y]['table']['parent'] = '';
			$z = 0;
			$ai_agent_fields[] = ['insert_date', 'timestamptz'];
			$ai_agent_fields[] = ['insert_user', 'uuid'];
			$ai_agent_fields[] = ['update_date', 'timestamptz'];
			$ai_agent_fields[] = ['update_user', 'uuid'];
			foreach ($ai_agent_fields as $ai_agent_field) {
				$apps[$x]['db'][$y]['fields'][$z]['name'] = $ai_agent_field[0];
				if ($ai_agent_field[1] === 'uuid') {
					$apps[$x]['db'][$y]['fields'][$z]['type']['pgsql'] = 'uuid';
					$apps[$x]['db'][$y]['fields'][$z]['type']['sqlite'] = 'text';
					$apps[$x]['db'][$y]['fields'][$z]['type']['mysql'] = 'char(36)';
				}
				elseif ($ai_agent_field[1] === 'timestamptz') {
					$apps[$x]['db'][$y]['fields'][$z]['type']['pgsql'] = 'timestamptz';
					$apps[$x]['db'][$y]['fields'][$z]['type']['sqlite'] = 'date';
					$apps[$x]['db'][$y]['fields'][$z]['type']['mysql'] = 'date';
				}
				else {
					$apps[$x]['db'][$y]['fields'][$z]['type'] = 'text';
				}
				if (!empty($ai_agent_field[2])) {
					$apps[$x]['db'][$y]['fields'][$z]['key']['type'] = $ai_agent_field[2];
					if ($ai_agent_field[2] === 'foreign') {
						$apps[$x]['db'][$y]['fields'][$z]['key']['reference']['table'] = $ai_agent_field[3];
						$apps[$x]['db'][$y]['fields'][$z]['key']['reference']['field'] = $ai_agent_field[4];
					}
				}
				$apps[$x]['db'][$y]['fields'][$z]['description']['en-us'] = $ai_agent_field[5] ?? '';
				$z++;
			}
			$y++;
		}
		unset($ai_agent_tables, $ai_agent_table, $ai_agent_fields, $ai_agent_field);

?>
