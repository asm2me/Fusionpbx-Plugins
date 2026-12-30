--[[
	FusionPBX - AI Agent
	Copyright (c) VOIPEGYPT - https://voipegypt.com
	License: MPL 1.1

	Sends the current call to an AI agent: bridges it over SIP to ElevenLabs,
	Vapi or Retell AI, or answers it here and talks to a local Ollama model
	(ollama.lua in this directory).
	The agent's dialplan (written by the web app) sets ai_agent_uuid and runs:
		<action application="lua" data="app.lua ai_agents"/>

	Everything else (provider, keys, SIP user, fallback) is read from the database
	here at call time, so editing an agent in the web app takes effect on the next call.

	  ElevenLabs  sip:<agent_sip_user>@<elevenlabs_sip_host>   (number imported as a SIP trunk number)
	  Vapi        sip:<agent_sip_user>@<vapi_sip_host>         (SIP URI phone number)
	  Retell      POST /v2/register-phone-call -> call_id, then sip:<call_id>@<retell_sip_host>
	  Custom URI  agent_sip_uri is used as is; for Retell "{call_id}" in it is replaced.
	  Ollama      answered by the PBX: speech-to-text -> Ollama /api/chat -> text-to-speech

	If the provider cannot be reached the call goes to the agent's fallback
	destination (e.g. "transfer:101 XML example.com"), otherwise it is hung up.
]]

local function log(level, message)
	freeswitch.consoleLog(level, "[ai_agents] " .. message .. "\n")
end

if session == nil or not session:ready() then
	return
end

require "resources.functions.config"
local Database = require "resources.functions.database"
local json = require "resources.functions.lunajson"

local function var(name)
	local value = session:getVariable(name)
	if value == nil then return "" end
	return value
end

local uuid_pattern = "^%x%x%x%x%x%x%x%x%-%x%x%x%x%-%x%x%x%x%-%x%x%x%x%-%x%x%x%x%x%x%x%x%x%x%x%x$"

local agent_uuid    = var("ai_agent_uuid")
local domain_uuid   = var("domain_uuid")
local domain_name   = var("domain_name")
local call_uuid     = var("uuid")
local caller_number = var("caller_id_number")
local caller_name   = var("caller_id_name")
-- the number the caller dialled: the DID for inbound routes, else the agent extension
local called_number = var("caller_destination")
if called_number == "" then called_number = var("destination_number") end

if not agent_uuid:match(uuid_pattern) or not domain_uuid:match(uuid_pattern) then
	log("err", "ai_agent_uuid or domain_uuid missing; hanging up")
	session:hangup("UNALLOCATED_NUMBER")
	return
end

-- ---------------------------------------------------------------------------
-- load the agent and the settings
-- ---------------------------------------------------------------------------
local dbh = Database.new('system')

local agent = dbh:first_row([[
	select a.agent_name, a.agent_extension, a.agent_remote_id, a.agent_sip_user, a.agent_sip_uri,
		a.agent_fallback, a.agent_record, a.agent_enabled,
		a.agent_prompt, a.agent_greeting, a.agent_voice, a.agent_language,
		p.provider_type, p.provider_api_key, p.provider_sip_username, p.provider_sip_password, p.provider_enabled,
		p.provider_url, p.provider_stt_url, p.provider_stt_model, p.provider_tts_url, p.provider_tts_model, p.provider_speech_key
	from v_ai_agents a
	join v_ai_agent_providers p on p.ai_agent_provider_uuid = a.ai_agent_provider_uuid and p.domain_uuid = a.domain_uuid
	where a.ai_agent_uuid = :agent_uuid and a.domain_uuid = :domain_uuid
]], {agent_uuid = agent_uuid, domain_uuid = domain_uuid})

local settings = {
	sip_profile = "public",
	elevenlabs_sip_host = "sip.rtc.elevenlabs.io;transport=tcp",
	vapi_sip_host = "sip.vapi.ai",
	retell_sip_host = "sip.retellai.com;transport=tcp",
	api_timeout = "8",
	ollama_timeout = "60",
	ollama_max_turns = "20",
	ollama_max_speech = "30",
	ollama_silence_seconds = "2",
	ollama_silence_threshold = "200",
	speech_timeout = "30",
}
dbh:query([[
	select default_setting_subcategory as k, default_setting_value as v from v_default_settings
	where default_setting_category = 'ai_agents' and default_setting_enabled = 'true'
]], function(row) if row.v ~= nil and row.v ~= "" then settings[row.k] = row.v end end)
dbh:query([[
	select domain_setting_subcategory as k, domain_setting_value as v from v_domain_settings
	where domain_uuid = :domain_uuid and domain_setting_category = 'ai_agents' and domain_setting_enabled = 'true'
]], {domain_uuid = domain_uuid}, function(row) if row.v ~= nil and row.v ~= "" then settings[row.k] = row.v end end)

dbh:release()

local function field(name)
	if agent == nil or agent[name] == nil then return "" end
	return agent[name]
end

-- go to the fallback destination, or hang up
local function fallback(reason)
	log("warning", "agent " .. field("agent_name") .. " (" .. agent_uuid .. "): " .. reason)
	if not session:ready() then return end
	local app, data = field("agent_fallback"):match("^([%w_%-]+):(.*)$")
	if app ~= nil then
		log("notice", "fallback: " .. app .. " " .. data)
		session:execute(app, data)
	else
		session:hangup("NORMAL_TEMPORARY_FAILURE")
	end
end

if agent == nil then
	log("err", "agent " .. agent_uuid .. " not found in domain " .. domain_name)
	session:hangup("UNALLOCATED_NUMBER")
	return
end
if field("agent_enabled") ~= "true" then
	fallback("agent is disabled")
	return
end
if field("provider_enabled") ~= "true" then
	fallback("provider account is disabled")
	return
end

-- values that go into a dial string or a quoted curl argument must not break it
local function clean(value)
	return (tostring(value or ""):gsub("[,'{}%[%]%s]", ""))
end

local provider = field("provider_type")
local sip_user = clean(field("agent_sip_user"))
local custom_uri = field("agent_sip_uri"):gsub("%s", "")

-- ---------------------------------------------------------------------------
-- recording (skipped when the inbound route already records)
-- ---------------------------------------------------------------------------
if field("agent_record") == "true" and var("record_in_progress") ~= "true" then
	local recordings_dir = var("recordings_dir")
	if recordings_dir ~= "" then
		local record_path = recordings_dir .. "/" .. domain_name .. "/archive/" .. os.date("%Y/%b/%d")
		local record_name = call_uuid .. ".wav"
		session:setVariable("record_path", record_path)
		session:setVariable("record_name", record_name)
		session:setVariable("record_in_progress", "true")
		session:execute("record_session", record_path .. "/" .. record_name)
	end
end

-- ---------------------------------------------------------------------------
-- Ollama: the PBX answers and runs the conversation itself
-- ---------------------------------------------------------------------------
if provider == "ollama" then
	local conversation, err = loadfile(scripts_dir .. "/app/ai_agents/ollama.lua")
	if conversation == nil then
		fallback("cannot load ollama.lua: " .. tostring(err))
		return
	end
	conversation({
		session = session, agent = agent, settings = settings, json = json,
		log = log, fallback = fallback,
		call_uuid = call_uuid, caller_number = caller_number, caller_name = caller_name,
		called_number = called_number, domain_name = domain_name,
	})
	return
end

-- ---------------------------------------------------------------------------
-- Retell: register the call to get a call_id
-- ---------------------------------------------------------------------------
local function retell_register()
	local body = {
		agent_id = field("agent_remote_id"),
		direction = "inbound",
		metadata = {
			fusionpbx_call_uuid = call_uuid,
			domain_name = domain_name,
			extension = field("agent_extension"),
		},
		retell_llm_dynamic_variables = {
			caller_number = caller_number,
			caller_name = caller_name,
			called_number = called_number,
			domain_name = domain_name,
		},
	}
	-- Retell expects E.164 here; other formats go only in the dynamic variables
	if caller_number:match("^%+%d+$") then body.from_number = caller_number end
	if called_number:match("^%+%d+$") then body.to_number = called_number end

	-- mod_curl splits its arguments on spaces outside single quotes, so drop single quotes
	local payload = json.encode(body):gsub("'", "")
	local timeout = tonumber(settings.api_timeout) or 8
	local args = "https://api.retellai.com/v2/register-phone-call"
		.. " append_headers 'Authorization: Bearer " .. clean(field("provider_api_key")) .. "'"
		.. " content-type application/json connect-timeout 3 timeout " .. timeout
		.. " post '" .. payload .. "'"
	local response = freeswitch.API():execute("curl", args) or ""
	local ok, data = pcall(json.decode, response)
	if ok and type(data) == "table" and type(data.call_id) == "string" and data.call_id ~= "" then
		return clean(data.call_id)
	end
	log("err", "Retell register-phone-call failed: " .. response:sub(1, 300))
	return nil
end

-- ---------------------------------------------------------------------------
-- build the SIP target
-- ---------------------------------------------------------------------------
local target
if provider == "retell" then
	if custom_uri ~= "" and not custom_uri:find("{call_id}", 1, true) then
		target = custom_uri
	else
		local call_id = retell_register()
		if call_id == nil then
			fallback("could not register the call with Retell")
			return
		end
		if custom_uri ~= "" then
			target = custom_uri:gsub("{call_id}", call_id)
		else
			target = "sip:" .. call_id .. "@" .. settings.retell_sip_host
		end
	end
elseif custom_uri ~= "" then
	target = custom_uri
elseif provider == "elevenlabs" or provider == "vapi" then
	if sip_user == "" then
		fallback("no SIP user / number is set on the agent")
		return
	end
	target = "sip:" .. sip_user .. "@" .. settings[provider .. "_sip_host"]
else
	fallback("unknown provider '" .. provider .. "'")
	return
end
if not target:match("^sips?:") then target = "sip:" .. target end

-- ---------------------------------------------------------------------------
-- headers the agent can read as variables
-- ---------------------------------------------------------------------------
if provider == "elevenlabs" then
	-- X-CALLER-ID / X-CALL-ID fill system__caller_id / system__call_sid;
	-- other X- headers become {{sip_<name>}} variables
	session:setVariable("sip_h_X-CALLER-ID", caller_number)
	session:setVariable("sip_h_X-CALL-ID", call_uuid)
	session:setVariable("sip_h_X-Called-Number", called_number)
	session:setVariable("sip_h_X-Domain-Name", domain_name)
elseif provider == "vapi" then
	-- X-<name> headers become {{<name>}} variables
	session:setVariable("sip_h_X-caller_number", caller_number)
	session:setVariable("sip_h_X-caller_name", caller_name)
	session:setVariable("sip_h_X-called_number", called_number)
	session:setVariable("sip_h_X-domain_name", domain_name)
	session:setVariable("sip_h_X-call_uuid", call_uuid)
end

-- ---------------------------------------------------------------------------
-- bridge
-- ---------------------------------------------------------------------------
local dial_vars = {"ai_agent_uuid=" .. agent_uuid}
local sip_username = clean(field("provider_sip_username"))
local sip_password = clean(field("provider_sip_password"))
if sip_username ~= "" and sip_password ~= "" then
	dial_vars[#dial_vars + 1] = "sip_auth_username=" .. sip_username
	dial_vars[#dial_vars + 1] = "sip_auth_password=" .. sip_password
end

session:setVariable("hangup_after_bridge", "true")
session:setVariable("continue_on_fail", "true")

local dial_string = "{" .. table.concat(dial_vars, ",") .. "}sofia/" .. clean(settings.sip_profile) .. "/" .. target
log("notice", "agent " .. field("agent_name") .. " [" .. provider .. "] caller " .. caller_number .. " -> " .. target)
session:execute("bridge", dial_string)

-- bridge returned with the caller still up: the provider did not take the call
if session:ready() then
	local cause = var("originate_disposition")
	if cause == "" then cause = var("last_bridge_hangup_cause") end
	fallback("bridge failed: " .. cause)
end
