<?php

	$text['title-ai_agents']['en-us'] = "AI Agent";
	$text['title-ai_agents']['ar-eg'] = "وكيل الذكاء الاصطناعي";
	$text['description-ai_agents']['en-us'] = "Connect callers to AI agents on ElevenLabs, Vapi, Retell AI or your own Ollama server. Each agent gets an extension number; dial it, or pick it as the destination of an inbound route, IVR option or time condition.";
	$text['title-ai_agent_edit']['en-us'] = "AI Agent";
	$text['description-ai_agent_edit']['en-us'] = "Choose the provider account and the agent that should answer, and the extension number that reaches it.";
	$text['title-ai_agent_providers']['en-us'] = "AI Agent Providers";
	$text['description-ai_agent_providers']['en-us'] = "Provider accounts of this domain: ElevenLabs, Vapi or Retell AI with their API key, or an Ollama server with the speech-to-text and text-to-speech servers it uses.";
	$text['title-ai_agent_provider_edit']['en-us'] = "AI Agent Provider";
	$text['description-ai_agent_provider_edit']['en-us'] = "The API key is stored for this domain only.";

	$text['button-providers']['en-us'] = "Providers";
	$text['button-agents']['en-us'] = "Agents";
	$text['button-test']['en-us'] = "Test Connection";
	$text['button-provision']['en-us'] = "Provision on Provider";

	$text['label-agent_name']['en-us'] = "Name";
	$text['label-agent_extension']['en-us'] = "Extension";
	$text['label-provider']['en-us'] = "Provider";
	$text['label-agent_remote_id']['en-us'] = "Agent";
	$text['label-agent_sip_user']['en-us'] = "SIP User / Number";
	$text['label-agent_sip_uri']['en-us'] = "Custom SIP URI";
	$text['label-agent_fallback']['en-us'] = "Fallback Destination";
	$text['label-agent_record']['en-us'] = "Record";
	$text['label-dials']['en-us'] = "Dials";
	$text['label-provisioned']['en-us'] = "Provider Number";
	$text['label-provider_type']['en-us'] = "Type";
	$text['label-provider_name']['en-us'] = "Name";
	$text['label-provider_api_key']['en-us'] = "API Key";
	$text['label-provider_sip_username']['en-us'] = "SIP Username";
	$text['label-provider_sip_password']['en-us'] = "SIP Password";
	$text['label-agents']['en-us'] = "Agents";
	$text['label-enabled']['en-us'] = "Enabled";
	$text['label-description']['en-us'] = "Description";

	$text['description-agent_name']['en-us'] = "A name for this agent, e.g. Reception AI.";
	$text['description-agent_extension']['en-us'] = "Number that reaches the agent inside this domain, e.g. 7000. Must not be used by an extension or another dialplan.";
	$text['description-provider']['en-us'] = "Provider account that hosts the agent.";
	$text['description-agent_remote_id']['en-us'] = "Agent (ElevenLabs, Retell), assistant (Vapi) or model (Ollama, e.g. llama3.1:8b). Pick from the list or type it.";
	$text['description-agent_sip_user']['en-us'] = "ElevenLabs: the phone number to import as a SIP trunk number, e.g. +20212345678 (any unique number or name works). Vapi: the name in sip:&lt;name&gt;@sip.vapi.ai. Not used by Retell. Press Provision after saving to create it on the provider.";
	$text['description-agent_sip_uri']['en-us'] = "Optional. A full SIP URI that replaces the built one, for numbers you set up on the provider yourself. For Retell, {call_id} in it is replaced by the registered call ID.";
	$text['description-agent_fallback']['en-us'] = "Where the call goes if the provider cannot be reached, and where an Ollama agent transfers callers who ask for a person. Leave empty to hang up.";
	$text['description-agent_record']['en-us'] = "Record calls to this agent (skipped when the inbound route already records).";
	$text['description-provider_type']['en-us'] = "ElevenLabs, Vapi or Retell AI (they answer over SIP), or Ollama (the PBX answers and talks to your model).";
	$text['description-provider_name']['en-us'] = "A name for this account, e.g. ElevenLabs main.";
	$text['description-provider_api_key']['en-us'] = "ElevenLabs: Settings &gt; API Keys (xi-api-key). Vapi: Dashboard &gt; API Keys, the private key. Retell: Dashboard &gt; API Keys. Leave empty to keep the saved key.";
	$text['description-provider_sip_username']['en-us'] = "Optional SIP digest login for calls from the PBX to the provider. Provision sets the same login on the provider (ElevenLabs inbound trunk, Vapi SIP number).";
	$text['description-provider_sip_password']['en-us'] = "Leave empty to keep the saved password. Commas, quotes, braces and spaces are not allowed.";

	$text['label-provider_url']['en-us'] = "Ollama URL";
	$text['description-provider_url']['en-us'] = "Base URL of the Ollama server as the PBX reaches it, e.g. http://192.168.50.20:11434. Ollama must listen on that address (OLLAMA_HOST=0.0.0.0).";
	$text['description-provider_api_key_ollama']['en-us'] = "Optional: a Bearer token, only if a proxy in front of Ollama requires one.";
	$text['label-provider_stt_url']['en-us'] = "Speech-to-Text";
	$text['description-provider_stt_url']['en-us'] = "OpenAI-compatible transcription endpoint and model. Local: Speaches / faster-whisper-server (…/v1/audio/transcriptions, model Systran/faster-whisper-small). Cloud: https://api.openai.com/v1/audio/transcriptions, model whisper-1.";
	$text['label-provider_tts_url']['en-us'] = "Text-to-Speech";
	$text['description-provider_tts_url']['en-us'] = "OpenAI-compatible speech endpoint and model. Local: Speaches, Kokoro-FastAPI or openedai-speech (…/v1/audio/speech). Cloud: https://api.openai.com/v1/audio/speech, model tts-1.";
	$text['label-provider_speech_key']['en-us'] = "Speech API Key";
	$text['description-provider_speech_key']['en-us'] = "Optional Bearer key for the speech servers (required for OpenAI). Leave empty to keep the saved key.";
	$text['label-agent_prompt']['en-us'] = "Instructions";
	$text['description-agent_prompt']['en-us'] = "System prompt for the model: who it is, what it knows, what it should do. Phone rules (short spoken answers, ending and transferring the call) are added automatically.";
	$text['label-agent_greeting']['en-us'] = "Greeting";
	$text['description-agent_greeting']['en-us'] = "Spoken as soon as the call is answered. Leave empty to wait for the caller to speak first.";
	$text['label-agent_voice']['en-us'] = "Voice";
	$text['description-agent_voice']['en-us'] = "Text-to-speech voice, e.g. alloy (OpenAI), af_heart (Kokoro). Empty uses alloy.";
	$text['label-agent_language']['en-us'] = "Language";
	$text['description-agent_language']['en-us'] = "Language code for speech-to-text, e.g. en or ar. Setting it is faster and more accurate; empty detects the language on every turn.";

	$text['message-no_providers']['en-us'] = "No provider account yet. Add an ElevenLabs, Vapi or Retell AI account with its API key under Providers.";
	$text['message-provider_in_use']['en-us'] = "Not deleted, agents still use it:";
	$text['message-save_failed']['en-us'] = "Save failed";

?>
