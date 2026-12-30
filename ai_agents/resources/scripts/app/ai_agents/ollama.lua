--[[
	FusionPBX - AI Agent: Ollama conversation
	Copyright (c) VOIPEGYPT - https://voipegypt.com
	License: MPL 1.1

	Loaded by index.lua for agents on an Ollama provider. The PBX answers the
	call and holds a turn-by-turn conversation:

		greeting -> [ record caller until silence -> speech-to-text -> Ollama /api/chat
		             -> text-to-speech -> play reply ] -> ... until hangup

	Speech-to-text and text-to-speech use the OpenAI audio API, which local
	servers (Speaches, faster-whisper-server, Kokoro-FastAPI, openedai-speech)
	and OpenAI itself all speak:
		POST <stt_url>  multipart: file, model, language, response_format=json -> {"text": ...}
		POST <tts_url>  json: model, input, voice, response_format=wav        -> audio

	The model ends a call by putting [HANGUP] in its reply, or hands it to a
	person with [TRANSFER] (the agent's fallback destination).

	HTTP goes through the curl command with a config file (-K): no shell
	quoting of user text, and API keys stay off the process list.
]]

local ctx = ...
local session, agent, settings, json = ctx.session, ctx.agent, ctx.settings, ctx.json
local log, fallback = ctx.log, ctx.fallback

local function field(name)
	local value = agent[name]
	if value == nil then return "" end
	return value
end

local function setting(name, default)
	return tonumber(settings[name]) or default
end

local function trim(s)
	return (tostring(s or ""):gsub("^%s+", ""):gsub("%s+$", ""))
end

-- ---------------------------------------------------------------------------
-- temp files (removed when the call ends)
-- ---------------------------------------------------------------------------
local temp_dir = session:getVariable("temp_dir")
if temp_dir == nil or temp_dir == "" then temp_dir = "/tmp" end
local temp_prefix = temp_dir .. "/ai_agent_" .. ctx.call_uuid:gsub("[^%w%-]", "")
local temp_files = {}
local temp_count = 0

local function temp(extension)
	temp_count = temp_count + 1
	local path = temp_prefix .. "_" .. temp_count .. "." .. extension
	temp_files[#temp_files + 1] = path
	return path
end

local function cleanup()
	for _, path in ipairs(temp_files) do os.remove(path) end
end

local function write_file(path, data)
	local f = io.open(path, "wb")
	if f == nil then return false end
	f:write(data)
	f:close()
	return true
end

local function read_file(path)
	local f = io.open(path, "rb")
	if f == nil then return nil end
	local data = f:read("*a")
	f:close()
	return data
end

local function file_size(path)
	local f = io.open(path, "rb")
	if f == nil then return 0 end
	local size = f:seek("end")
	f:close()
	return size or 0
end

-- ---------------------------------------------------------------------------
-- HTTP via curl -K <config>
-- ---------------------------------------------------------------------------
local function quote(value)
	value = tostring(value):gsub("[\r\n]", " "):gsub("\\", "\\\\"):gsub('"', '\\"')
	return '"' .. value .. '"'
end

-- options: url, headers, data_file (JSON body), form (multipart fields), output, timeout
-- returns the HTTP status (0 when no response) and curl's own output
local function http(options)
	local lines = {
		"url = " .. quote(options.url),
		"silent",
		"show-error",
		"connect-timeout = 5",
		"max-time = " .. math.floor(options.timeout or 30),
		"output = " .. quote(options.output),
		'write-out = "\\n%{http_code}"',
	}
	for _, header in ipairs(options.headers or {}) do
		lines[#lines + 1] = "header = " .. quote(header)
	end
	if options.data_file then
		lines[#lines + 1] = 'header = "Content-Type: application/json"'
		lines[#lines + 1] = "data-binary = " .. quote("@" .. options.data_file)
	end
	for _, item in ipairs(options.form or {}) do
		lines[#lines + 1] = "form = " .. quote(item)
	end
	local config = temp("cfg")
	write_file(config, table.concat(lines, "\n") .. "\n")
	local handle = io.popen("curl -K '" .. config .. "' 2>&1")
	local out = ""
	if handle then
		out = handle:read("*a") or ""
		handle:close()
	end
	os.remove(config)
	return tonumber(out:match("(%d%d%d)%s*$")) or 0, out
end

local function bearer(key)
	if key ~= nil and key ~= "" then return {"Authorization: Bearer " .. key} end
	return {}
end

local function failure(what, code, output_file, curl_out)
	local body = read_file(output_file) or ""
	log("err", what .. " failed: HTTP " .. code .. " " .. trim(body ~= "" and body or curl_out):sub(1, 300))
end

-- ---------------------------------------------------------------------------
-- speech
-- ---------------------------------------------------------------------------
local speech_headers = bearer(field("provider_speech_key"))
local speech_timeout = setting("speech_timeout", 30)

-- text -> speech -> play; false when the server failed
local function speak(text)
	text = trim(text:gsub("%s+", " "))
	if text == "" then return true end
	if not session:ready() then return true end
	local body = temp("json")
	local audio = temp("wav")
	write_file(body, json.encode({
		model = field("provider_tts_model") ~= "" and field("provider_tts_model") or "tts-1",
		voice = field("agent_voice") ~= "" and field("agent_voice") or "alloy",
		input = text,
		response_format = "wav",
	}))
	local code, out = http({url = field("provider_tts_url"), headers = speech_headers, data_file = body, output = audio, timeout = speech_timeout})
	if code ~= 200 or file_size(audio) < 100 then
		failure("text-to-speech", code, audio, out)
		return false
	end
	session:streamFile(audio)
	return true
end

-- record the caller until silence -> text; "" when nothing was said, nil on failure
local function listen()
	local recording = temp("wav")
	session:recordFile(recording,
		setting("ollama_max_speech", 30),
		setting("ollama_silence_threshold", 200),
		setting("ollama_silence_seconds", 2))
	if not session:ready() then return nil end
	-- under ~0.5 s of 8 kHz 16-bit audio: nothing said (and Whisper invents words on silence)
	if file_size(recording) < 8000 then return "" end

	local result = temp("json")
	local form = {
		"file=@" .. recording .. ";type=audio/wav",
		"model=" .. (field("provider_stt_model") ~= "" and field("provider_stt_model") or "whisper-1"),
		"response_format=json",
	}
	if field("agent_language") ~= "" then
		form[#form + 1] = "language=" .. field("agent_language")
	end
	local code, out = http({url = field("provider_stt_url"), headers = speech_headers, form = form, output = result, timeout = speech_timeout})
	if code ~= 200 then
		failure("speech-to-text", code, result, out)
		return nil
	end
	local ok, data = pcall(json.decode, read_file(result) or "")
	if not ok or type(data) ~= "table" or type(data.text) ~= "string" then
		log("err", "speech-to-text: unexpected response " .. (read_file(result) or ""):sub(1, 200))
		return nil
	end
	return trim(data.text)
end

-- ---------------------------------------------------------------------------
-- Ollama
-- ---------------------------------------------------------------------------
local can_transfer = field("agent_fallback"):match("^[%w_%-]+:") ~= nil

local rules = "You are talking with a caller on the phone. Everything you write is turned into speech, "
	.. "so answer in short, natural spoken sentences (one to three), without lists, markdown, emoji or links. "
	.. "Answer in the language the caller speaks. "
	.. "When the conversation is finished, say goodbye and end your reply with [HANGUP]."
if can_transfer then
	rules = rules .. " If the caller asks for a person, or you cannot help, tell them you are transferring them and end your reply with [TRANSFER]."
end
rules = rules .. "\nCaller number: " .. ctx.caller_number .. ". Number dialled: " .. ctx.called_number .. "."

local system_prompt = trim(field("agent_prompt"))
if system_prompt ~= "" then
	system_prompt = system_prompt .. "\n\n" .. rules
else
	system_prompt = rules
end

local messages = {{role = "system", content = system_prompt}}
local chat_url = field("provider_url"):gsub("/+$", "") .. "/api/chat"
local chat_headers = bearer(field("provider_api_key"))

-- returns the model's reply, or nil on failure
local function chat()
	local body = temp("json")
	local result = temp("json")
	write_file(body, json.encode({
		model = field("agent_remote_id"),
		messages = messages,
		stream = false,
		keep_alive = "15m",
	}))
	local code, out = http({url = chat_url, headers = chat_headers, data_file = body, output = result, timeout = setting("ollama_timeout", 60)})
	if code ~= 200 then
		failure("Ollama", code, result, out)
		return nil
	end
	local ok, data = pcall(json.decode, read_file(result) or "")
	if not ok or type(data) ~= "table" or type(data.message) ~= "table" or type(data.message.content) ~= "string" then
		log("err", "Ollama: unexpected response " .. (read_file(result) or ""):sub(1, 200))
		return nil
	end
	-- reasoning models (qwen3, deepseek-r1) put their thinking in <think> tags
	return trim(data.message.content:gsub("<think>.-</think>", ""))
end

-- ---------------------------------------------------------------------------
-- the conversation
-- ---------------------------------------------------------------------------
local transcript = {}
local function note(who, text)
	transcript[#transcript + 1] = who .. ": " .. text
	log("info", field("agent_name") .. " | " .. who .. ": " .. text)
end

session:answer()
session:sleep(500)

local problem = nil   -- set when a server failed
local action = nil    -- "hangup" or "transfer" chosen by the model

local greeting = trim(field("agent_greeting"))
if greeting ~= "" then
	messages[#messages + 1] = {role = "assistant", content = greeting}
	note("agent", greeting)
	if not speak(greeting) then problem = "text-to-speech failed" end
end

local silent_turns = 0
local max_turns = setting("ollama_max_turns", 20)
local turn = 0
while problem == nil and action == nil and turn < max_turns and session:ready() do
	turn = turn + 1

	local heard = listen()
	if heard == nil then
		if session:ready() then problem = "speech-to-text failed" end
		break
	end
	if heard == "" then
		silent_turns = silent_turns + 1
		if silent_turns >= 3 then
			action = "hangup"
			break
		end
		heard = "[the caller said nothing]"
	else
		silent_turns = 0
	end
	note("caller", heard)
	messages[#messages + 1] = {role = "user", content = heard}

	local reply = chat()
	if reply == nil then
		problem = "Ollama did not answer"
		break
	end
	if can_transfer and reply:find("[TRANSFER]", 1, true) then
		action = "transfer"
	elseif reply:find("[HANGUP]", 1, true) then
		action = "hangup"
	end
	messages[#messages + 1] = {role = "assistant", content = reply}
	local spoken = trim(reply:gsub("%[TRANSFER%]", ""):gsub("%[HANGUP%]", ""))
	note("agent", spoken)
	if not speak(spoken) then
		problem = "text-to-speech failed"
	end
end

-- keep the conversation with the call record (Call Detail Records > variables);
-- the channel still exists after the caller hangs up, until this script ends
session:setVariable("ai_agent_transcript", table.concat(transcript, " | "):sub(1, 8000))
cleanup()

if problem ~= nil then
	fallback(problem)
elseif action == "transfer" then
	fallback("the agent transferred the caller")
elseif session:ready() then
	session:hangup("NORMAL_CLEARING")
end
