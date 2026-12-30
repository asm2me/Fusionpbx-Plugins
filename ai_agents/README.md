# AI Agent for FusionPBX

Connects calls to AI agents on **ElevenLabs** (Agents Platform), **Vapi** and **Retell AI** over SIP, or to a
local **Ollama** model. For Ollama the PBX answers the call itself and does speech-to-text and text-to-speech.
Each domain has its own provider accounts and agents. Applications > AI Agent shows only the current domain's data.

- **Providers**: one row per provider account. Cloud providers have an API key and an optional SIP digest login.
  Ollama has the server URL plus the speech-to-text and text-to-speech endpoints.
- **Agents**: an extension number that sends the call to an agent on a provider account.

Saving an agent writes a dialplan in the domain (`ai_agent.<name>`, order 101). That dialplan runs
`app.lua ai_agents`, which reads the agent from the database and bridges the call to the provider.
Agents also appear in the destination lists of Inbound Routes, IVR Menus, Time Conditions and
Ring Groups, grouped under **AI Agent**.

## How each provider is reached

| Provider   | PBX dials                                        | Set up on the provider                                         |
|------------|--------------------------------------------------|----------------------------------------------------------------|
| ElevenLabs | `sip:<SIP user>@sip.rtc.elevenlabs.io;transport=tcp` | A SIP trunk number equal to *SIP user*, assigned to the agent. **Provision** creates it. |
| Vapi       | `sip:<SIP user>@sip.vapi.ai`                      | A `vapi` SIP-URI phone number, assigned to the assistant. **Provision** creates it. |
| Retell     | `sip:<call_id>@sip.retellai.com;transport=tcp`    | Nothing. Each call is registered through `POST /v2/register-phone-call` when it arrives. |
| Ollama     | nothing: the PBX answers                          | A model pulled on your Ollama server, plus speech servers (below). |

If a provider SIP login is set, it is sent as SIP digest auth. **Provision** sets the same login on
the provider (ElevenLabs `inbound_trunk_config.credentials`, Vapi `authentication`).

*Custom SIP URI* overrides the built URI, for numbers you set up on the provider yourself. For
Retell, `{call_id}` in the custom URI is replaced with the registered call ID.

The agent receives the caller's number:

- ElevenLabs: `X-CALLER-ID` (fills `system__caller_id`), plus `X-Called-Number` and `X-Domain-Name` (`{{sip_called_number}}`, ...).
- Vapi: `X-caller_number`, `X-caller_name`, `X-called_number`, `X-domain_name` (`{{caller_number}}`, ...).
- Retell: `retell_llm_dynamic_variables` `caller_number`, `caller_name`, `called_number`, `domain_name`.

When the provider can't be reached (API error, SIP failure), the call goes to the agent's
**Fallback Destination**. With no fallback set, the call is hung up.

## Ollama agents

The conversation runs in `ollama.lua`, one turn at a time:

1. The PBX answers and speaks the greeting.
2. It records the caller until `ollama_silence_seconds` of silence.
3. It sends the recording to the **speech-to-text** endpoint (`/v1/audio/transcriptions`).
4. It sends the conversation so far to **Ollama** (`/api/chat`).
5. It turns the reply into audio with the **text-to-speech** endpoint (`/v1/audio/speech`) and plays it.
6. It repeats from step 2.

The speech endpoints use OpenAI's audio API. They can be a local server such as
[Speaches](https://speaches.ai) (Whisper and Kokoro/Piper in one container), faster-whisper-server,
Kokoro-FastAPI or openedai-speech. They can also be OpenAI itself, with the Speech API Key set.

The instructions you write are sent as the system prompt, with phone rules appended:

- Keep answers short and spoken.
- Answer in the caller's language.
- End with `[HANGUP]` when the conversation is over.
- End with `[TRANSFER]` to send the caller to the agent's fallback destination. This rule is
  included only when a fallback destination is set.

The model list comes from `/api/tags`. Test Connection on an Ollama provider lists the models, has
the text-to-speech server say a sentence, and sends that audio to speech-to-text. That checks all
three servers.

The conversation is saved on the call record in the variable `ai_agent_transcript`.

Limits:

- Turn-based: the caller can't interrupt while the agent speaks.
- Each turn waits for transcription, the model and synthesis. A GPU on the Ollama and speech
  servers, a small model, and a fixed Language keep that short.
- Ollama must listen on an address the PBX can reach (`OLLAMA_HOST=0.0.0.0:11434`). The same
  applies to the speech server.

## Install

```sh
cp -r ai_agents /var/www/fusionpbx/app/
chown -R www-data:www-data /var/www/fusionpbx/app/ai_agents
cd /var/www/fusionpbx && php core/upgrade/upgrade.php --schema
php core/upgrade/upgrade.php --defaults      # copies index.lua and ollama.lua into <scripts>/app/ai_agents/
php core/upgrade/upgrade.php --permissions
```

Add the menu item under Applications for the superadmin and admin groups, either through
Advanced > Menu Manager or by running `upgrade.php --menu`.

## Settings

These are Default Settings in category `ai_agents`. Each can be overridden per domain in Domain Settings.

| Setting | Default | |
|---|---|---|
| `sip_profile` | `public` | Profile used for the outbound leg. It must have a public IP. |
| `elevenlabs_sip_host` | `sip.rtc.elevenlabs.io;transport=tcp` | ElevenLabs calls UDP experimental, so the default is TCP. |
| `vapi_sip_host` | `sip.vapi.ai` | Use `sip.eu.vapi.ai` for EU accounts. The API then goes to `api.eu.vapi.ai`. |
| `retell_sip_host` | `sip.retellai.com;transport=tcp` | |
| `api_timeout` | `8` | Seconds allowed for Retell's per-call registration. |
| `dialplan_order` | `101` | |
| `ollama_timeout` | `60` | Seconds to wait for each Ollama reply. |
| `ollama_max_turns` | `20` | Most exchanges in one call. |
| `ollama_max_speech` | `30` | Longest caller utterance, in seconds. |
| `ollama_silence_seconds` | `2` | Silence that ends the caller's turn. |
| `ollama_silence_threshold` | `200` | Energy level counted as silence. Raise it on noisy lines. |
| `speech_timeout` | `30` | Seconds to wait for the speech servers. |

## Notes

- **Transfers back to people.** Retell and Vapi transfer with SIP REFER or a new INVITE. ElevenLabs
  uses REFER for its SIP trunk. With REFER, FreeSWITCH transfers the caller to the Refer-To number in
  the domain, so the transfer number must be an extension or a destination of that domain.
- **Inbound only.** Calls placed by the AI agent itself (outbound campaigns) need a trunk from the
  provider to the PBX. That trunk is the provider's outbound/termination config plus an ACL for the
  provider's SIP IPs. This version does not create it.
- **Codecs.** All three providers accept PCMU and PCMA.
