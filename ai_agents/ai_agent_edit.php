<?php

//includes
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once dirname(__DIR__, 2) . "/resources/check_auth.php";
	require_once __DIR__ . "/resources/classes/ai_agents.php";

//check permissions
	if (!permission_exists('ai_agent_add') && !permission_exists('ai_agent_edit')) {
		echo "access denied";
		exit;
	}

//add multi-lingual support
	$language = new text;
	$text = $language->get();

	$domain_uuid = $_SESSION['domain_uuid'];
	$domain_name = $_SESSION['domain_name'];
	$ai = new ai_agents;

//json: agents of a provider account of this domain (fills the agent pick list)
	if (($_GET['action'] ?? '') === 'remote_agents') {
		header('Content-Type: application/json');
		$provider = $ai->get_provider($domain_uuid, $_GET['provider'] ?? '');
		echo json_encode($provider ? $ai->remote_agents($provider) : ['ok' => false, 'agents' => [], 'message' => 'provider not found']);
		exit;
	}

//load the record (only from this domain)
	$agent = null;
	if (is_uuid($_REQUEST['id'] ?? null)) {
		$agent = $ai->get_agent($domain_uuid, $_REQUEST['id']);
		if (!$agent) {
			message::add($text['message-save_failed'].': not found', 'negative');
			header('Location: ai_agents.php');
			exit;
		}
	}
	$action = $agent ? 'update' : 'add';
	if ($action === 'add' && !permission_exists('ai_agent_add')) { echo "access denied"; exit; }
	if ($action === 'update' && !permission_exists('ai_agent_edit')) { echo "access denied"; exit; }

	$providers = $ai->get_providers($domain_uuid);
	$provider_types = array_column($providers, 'provider_type', 'ai_agent_provider_uuid');
	if (!$providers) {
		message::add($text['message-no_providers'], 'negative', 6000);
		header('Location: ai_agent_providers.php');
		exit;
	}

//provision the SIP number on the provider (ElevenLabs, Vapi)
	if (($_POST['action'] ?? '') === 'provision' && $agent) {
		$token = new token;
		if ($token->validate($_SERVER['PHP_SELF'])) {
			$provider = $ai->get_provider($domain_uuid, $agent['ai_agent_provider_uuid']);
			$result = $provider ? $ai->provision($provider, $agent, $domain_name) : ['ok' => false, 'number_id' => null, 'message' => 'provider not found'];
			if ($result['ok'] && !empty($result['number_id']) && $result['number_id'] !== $agent['agent_provider_number_id']) {
				$database = new database;
				$database->execute("update v_ai_agents set agent_provider_number_id = :id where ai_agent_uuid = :uuid and domain_uuid = :domain_uuid",
					['id' => $result['number_id'], 'uuid' => $agent['ai_agent_uuid'], 'domain_uuid' => $domain_uuid]);
			}
			message::add(($result['ok'] ? '' : 'Provision failed: ').$result['message'], $result['ok'] ? 'positive' : 'negative', 8000);
		}
		header('Location: ai_agent_edit.php?id='.urlencode($agent['ai_agent_uuid']));
		exit;
	}

//save
	$errors = [];
	if (($_POST['action'] ?? '') === 'save') {
		$token = new token;
		if (!$token->validate($_SERVER['PHP_SELF'])) {
			message::add($text['message-invalid_token'] ?? 'Invalid token', 'negative');
			header('Location: ai_agents.php');
			exit;
		}

		$form = [
			'ai_agent_provider_uuid' => $_POST['ai_agent_provider_uuid'] ?? '',
			'agent_name' => trim($_POST['agent_name'] ?? ''),
			'agent_extension' => trim($_POST['agent_extension'] ?? ''),
			'agent_remote_id' => trim($_POST['agent_remote_id'] ?? ''),
			'agent_sip_user' => trim($_POST['agent_sip_user'] ?? ''),
			'agent_sip_uri' => trim($_POST['agent_sip_uri'] ?? ''),
			'agent_fallback' => trim($_POST['agent_fallback'] ?? ''),
			'agent_record' => ($_POST['agent_record'] ?? '') === 'true' ? 'true' : 'false',
			'agent_enabled' => ($_POST['agent_enabled'] ?? '') === 'true' ? 'true' : 'false',
			'agent_description' => trim($_POST['agent_description'] ?? ''),
			'agent_prompt' => trim(str_replace("\r\n", "\n", $_POST['agent_prompt'] ?? '')),
			'agent_greeting' => trim($_POST['agent_greeting'] ?? ''),
			'agent_voice' => trim($_POST['agent_voice'] ?? ''),
			'agent_language' => trim($_POST['agent_language'] ?? ''),
		];
		$type = $provider_types[$form['ai_agent_provider_uuid']] ?? null;
		if ($type === 'ollama') {
			$form['agent_sip_user'] = '';
			$form['agent_sip_uri'] = '';
		}
		else {
			$form['agent_prompt'] = $form['agent_greeting'] = $form['agent_voice'] = $form['agent_language'] = '';
		}

		if ($form['agent_name'] === '' || strlen($form['agent_name']) > 100) $errors[] = $text['label-agent_name'];
		if (!preg_match('/^\*?[0-9]{1,15}$/', $form['agent_extension'])) $errors[] = $text['label-agent_extension'].' (digits only)';
		if ($type === null) $errors[] = $text['label-provider'];
		if (!preg_match('/^[A-Za-z0-9_\-.:\/]{1,200}$/', $form['agent_remote_id'])) $errors[] = $text['label-agent_remote_id'];
		if (strlen($form['agent_prompt']) > 16000) $errors[] = $text['label-agent_prompt'].' (too long)';
		if (strlen($form['agent_greeting']) > 1000) $errors[] = $text['label-agent_greeting'].' (too long)';
		if (!preg_match('/^[A-Za-z0-9_.\-]{0,100}$/', $form['agent_voice'])) $errors[] = $text['label-agent_voice'];
		if (!preg_match('/^([a-z]{2,3}(-[A-Za-z]{2})?)?$/', $form['agent_language'])) $errors[] = $text['label-agent_language'];
		if ($form['agent_sip_user'] !== '' && !preg_match('/^\+?[A-Za-z0-9._\-]{1,64}$/', $form['agent_sip_user'])) $errors[] = $text['label-agent_sip_user'];
		if (in_array($type, ['elevenlabs', 'vapi']) && $form['agent_sip_user'] === '' && $form['agent_sip_uri'] === '') $errors[] = $text['label-agent_sip_user'].' (required for '.ai_agents::PROVIDERS[$type].')';
		if ($form['agent_sip_uri'] !== '' && !preg_match("/^sips?:[^\s,'{}\[\]]+$/", str_replace('{call_id}', 'x', $form['agent_sip_uri']))) $errors[] = $text['label-agent_sip_uri'];
		if ($form['agent_fallback'] !== '' && !preg_match('/^[a-z_\-]+:\S/', $form['agent_fallback'])) $errors[] = $text['label-agent_fallback'];

		if (!$errors) {
			$conflict = $ai->extension_conflict($domain_uuid, $form['agent_extension'], $agent['ai_agent_uuid'] ?? null, $agent['dialplan_uuid'] ?? null);
			if ($conflict) $errors[] = $conflict;
		}

		if (!$errors) {
			$form['domain_uuid'] = $domain_uuid;
			if ($agent) {
				$form['ai_agent_uuid'] = $agent['ai_agent_uuid'];
				$form['dialplan_uuid'] = $agent['dialplan_uuid'];
				//a number provisioned for another provider account no longer applies
				$form['agent_provider_number_id'] = ($agent['ai_agent_provider_uuid'] === $form['ai_agent_provider_uuid']) ? $agent['agent_provider_number_id'] : '';
			}
			$result = $ai->save_agent($form, $domain_name);
			if ($result['ok']) {
				message::add($text[$action === 'add' ? 'message-add' : 'message-update'] ?? 'Saved');
				//keep a provisioned number pointing at the chosen agent
				if ($agent && !empty($form['agent_provider_number_id']) && $agent['agent_remote_id'] !== $form['agent_remote_id']) {
					$provider = $ai->get_provider($domain_uuid, $form['ai_agent_provider_uuid']);
					$p = $ai->provision($provider, $ai->get_agent($domain_uuid, $result['uuid']), $domain_name);
					message::add(($p['ok'] ? '' : 'Provider not updated: ').$p['message'], $p['ok'] ? 'positive' : 'negative', 8000);
				}
				header('Location: ai_agent_edit.php?id='.urlencode($result['uuid']));
				exit;
			}
			message::add($text['message-save_failed'].': '.$result['message'], 'negative', 8000);
		}
		else {
			message::add('Check: '.implode('; ', $errors), 'negative', 8000);
		}
		$values = $form;
	}
	else {
		$values = $agent ?: [
			'ai_agent_provider_uuid' => $providers[0]['ai_agent_provider_uuid'],
			'agent_name' => '',
			'agent_extension' => '',
			'agent_remote_id' => '',
			'agent_sip_user' => '',
			'agent_sip_uri' => '',
			'agent_fallback' => '',
			'agent_record' => 'false',
			'agent_enabled' => 'true',
			'agent_description' => '',
			'agent_prompt' => '',
			'agent_greeting' => '',
			'agent_voice' => '',
			'agent_language' => '',
		];
	}

	$ai_settings = $ai->settings($domain_uuid);
	$current_type = $provider_types[$values['ai_agent_provider_uuid']] ?? '';
	$vapi_suggestion = preg_replace('/[^a-z0-9\-]/', '', strtolower(explode('.', $domain_name)[0])).'-'.($values['agent_extension'] ?: 'ext');

//create token
	$object = new token;
	$token = $object->create($_SERVER['PHP_SELF']);

//include the header
	$document['title'] = $text['title-ai_agent_edit'];
	require_once "resources/header.php";

//show the content
	echo "<form id='frm_edit' method='post'>\n";
	echo "<input type='hidden' name='".$token['name']."' value='".$token['hash']."'>\n";
	echo "<input type='hidden' name='action' id='frm_action' value='save'>\n";
	if ($agent) {
		echo "<input type='hidden' name='id' value='".escape($agent['ai_agent_uuid'])."'>\n";
	}

	echo "<div class='action_bar' id='action_bar'>\n";
	echo "	<div class='heading'><b>".$text['title-ai_agent_edit']."</b></div>\n";
	echo "	<div class='actions'>\n";
	echo button::create(['type'=>'button','label'=>$text['button-back'],'icon'=>'arrow-left','link'=>'ai_agents.php']);
	if ($agent && in_array($provider_types[$agent['ai_agent_provider_uuid']] ?? '', ['elevenlabs', 'vapi'])) {
		echo button::create(['type'=>'button','label'=>$text['button-provision'],'icon'=>'cloud-upload-alt','style'=>'margin-left: 15px;','onclick'=>"document.getElementById('frm_action').value='provision'; document.getElementById('frm_edit').submit();"]);
	}
	echo button::create(['type'=>'submit','label'=>$text['button-save'],'icon'=>'check','id'=>'btn_save','style'=>'margin-left: 15px;']);
	echo "	</div>\n";
	echo "	<div style='clear: both;'></div>\n";
	echo "</div>\n";

	echo $text['description-ai_agent_edit']."\n";
	echo "<br /><br />\n";

	echo "<div class='card'>\n";
	echo "<table width='100%' border='0' cellpadding='0' cellspacing='0'>\n";

	echo "<tr><td width='30%' class='vncellreq' valign='top'>".$text['label-agent_name']."</td><td width='70%' class='vtable'>\n";
	echo "	<input class='formfld' type='text' name='agent_name' maxlength='100' value='".escape($values['agent_name'])."' required='required'><br />".$text['description-agent_name']."\n";
	echo "</td></tr>\n";

	echo "<tr><td class='vncellreq' valign='top'>".$text['label-agent_extension']."</td><td class='vtable'>\n";
	echo "	<input class='formfld' type='text' name='agent_extension' maxlength='16' value='".escape($values['agent_extension'])."' required='required' pattern='\\*?[0-9]{1,15}'><br />".$text['description-agent_extension']."\n";
	echo "</td></tr>\n";

	echo "<tr><td class='vncellreq' valign='top'>".$text['label-provider']."</td><td class='vtable'>\n";
	echo "	<select class='formfld' name='ai_agent_provider_uuid' id='ai_agent_provider_uuid' onchange='ai_provider_changed();'>\n";
	foreach ($providers as $p) {
		$label = $p['provider_name'].' ('.(ai_agents::PROVIDERS[$p['provider_type']] ?? $p['provider_type']).')'.($p['provider_enabled'] === 'true' ? '' : ' - disabled');
		echo "		<option value='".escape($p['ai_agent_provider_uuid'])."' ".($values['ai_agent_provider_uuid'] === $p['ai_agent_provider_uuid'] ? "selected='selected'" : "").">".escape($label)."</option>\n";
	}
	echo "	</select><br />".$text['description-provider']."\n";
	echo "</td></tr>\n";

	echo "<tr><td class='vncellreq' valign='top'>".$text['label-agent_remote_id']."</td><td class='vtable'>\n";
	echo "	<input class='formfld' type='text' name='agent_remote_id' id='agent_remote_id' list='remote_agents' style='min-width: 320px;' maxlength='100' value='".escape($values['agent_remote_id'])."' required='required' autocomplete='off'>\n";
	echo "	<datalist id='remote_agents'></datalist>\n";
	echo "	<span id='remote_agents_status' style='margin-left: 8px; opacity: 0.7;'></span><br />".$text['description-agent_remote_id']."\n";
	echo "</td></tr>\n";

	echo "<tr class='row_ollama'><td class='vncell' valign='top'>".$text['label-agent_prompt']."</td><td class='vtable'>\n";
	echo "	<textarea class='formfld' name='agent_prompt' rows='8' style='width: 100%; max-width: 700px;' placeholder='You are the receptionist of Example Co. Answer questions about opening hours (Sun-Thu 9-5) and take messages.'>".escape($values['agent_prompt'])."</textarea><br />".$text['description-agent_prompt']."\n";
	echo "</td></tr>\n";

	echo "<tr class='row_ollama'><td class='vncell' valign='top'>".$text['label-agent_greeting']."</td><td class='vtable'>\n";
	echo "	<input class='formfld' type='text' name='agent_greeting' style='width: 100%; max-width: 700px;' maxlength='1000' placeholder='Hello, thank you for calling. How can I help you?' value='".escape($values['agent_greeting'])."'><br />".$text['description-agent_greeting']."\n";
	echo "</td></tr>\n";

	echo "<tr class='row_ollama'><td class='vncell' valign='top'>".$text['label-agent_voice']."</td><td class='vtable'>\n";
	echo "	<input class='formfld' type='text' name='agent_voice' maxlength='100' placeholder='alloy' value='".escape($values['agent_voice'])."'><br />".$text['description-agent_voice']."\n";
	echo "</td></tr>\n";

	echo "<tr class='row_ollama'><td class='vncell' valign='top'>".$text['label-agent_language']."</td><td class='vtable'>\n";
	echo "	<input class='formfld' type='text' name='agent_language' maxlength='6' placeholder='en' value='".escape($values['agent_language'])."'><br />".$text['description-agent_language']."\n";
	echo "</td></tr>\n";

	echo "<tr class='row_sip'><td class='vncell' valign='top'>".$text['label-agent_sip_user']."</td><td class='vtable'>\n";
	echo "	<input class='formfld' type='text' name='agent_sip_user' id='agent_sip_user' maxlength='64' value='".escape($values['agent_sip_user'])."'><br />".$text['description-agent_sip_user']."\n";
	echo "</td></tr>\n";

	echo "<tr class='row_sip'><td class='vncell' valign='top'>".$text['label-agent_sip_uri']."</td><td class='vtable'>\n";
	echo "	<input class='formfld' type='text' name='agent_sip_uri' style='min-width: 320px;' maxlength='255' value='".escape($values['agent_sip_uri'])."'><br />".$text['description-agent_sip_uri']."\n";
	echo "</td></tr>\n";

	echo "<tr><td class='vncell' valign='top'>".$text['label-agent_fallback']."</td><td class='vtable'>\n";
	$destination = new destinations;
	echo $destination->select('dialplan', 'agent_fallback', $values['agent_fallback']);
	echo "<br />".$text['description-agent_fallback']."\n";
	echo "</td></tr>\n";

	echo "<tr><td class='vncell' valign='top'>".$text['label-agent_record']."</td><td class='vtable'>\n";
	echo "	<select class='formfld' name='agent_record'>\n";
	echo "		<option value='false' ".($values['agent_record'] !== 'true' ? "selected='selected'" : "").">".$text['label-false']."</option>\n";
	echo "		<option value='true' ".($values['agent_record'] === 'true' ? "selected='selected'" : "").">".$text['label-true']."</option>\n";
	echo "	</select><br />".$text['description-agent_record']."\n";
	echo "</td></tr>\n";

	echo "<tr><td class='vncellreq' valign='top'>".$text['label-enabled']."</td><td class='vtable'>\n";
	echo "	<select class='formfld' name='agent_enabled'>\n";
	echo "		<option value='true' ".($values['agent_enabled'] === 'true' ? "selected='selected'" : "").">".$text['label-true']."</option>\n";
	echo "		<option value='false' ".($values['agent_enabled'] !== 'true' ? "selected='selected'" : "").">".$text['label-false']."</option>\n";
	echo "	</select>\n";
	echo "</td></tr>\n";

	echo "<tr><td class='vncell' valign='top'>".$text['label-description']."</td><td class='vtable'>\n";
	echo "	<input class='formfld' type='text' name='agent_description' maxlength='255' value='".escape($values['agent_description'])."'>\n";
	echo "</td></tr>\n";

	if ($agent) {
		echo "<tr><td class='vncell' valign='top'>".$text['label-dials']."</td><td class='vtable'>\n";
		echo "	<code>".escape($ai->sip_target($agent, $current_type, $ai_settings))."</code> via SIP profile <code>".escape($ai_settings['sip_profile'])."</code>\n";
		echo "</td></tr>\n";
		if (in_array($current_type, ['elevenlabs', 'vapi'])) {
			echo "<tr><td class='vncell' valign='top'>".$text['label-provisioned']."</td><td class='vtable'>\n";
			echo "	".($agent['agent_provider_number_id'] ? "<code>".escape($agent['agent_provider_number_id'])."</code>" : "Not provisioned yet. Press <b>".$text['button-provision']."</b> to create the SIP number on the provider, or set it up there yourself.")."\n";
			echo "</td></tr>\n";
		}
	}

	echo "</table>\n";
	echo "</div>\n";
	echo "</form>\n";

//pick list of the provider's agents, SIP user row per provider type
	echo "<script>\n";
	echo "var ai_provider_types = ".json_encode($provider_types).";\n";
	echo "var ai_vapi_suggestion = ".json_encode($vapi_suggestion).";\n";
	echo <<<'JS'
var ai_agents = [];
function ai_show_agent_name() {
	var current = document.getElementById('agent_remote_id').value;
	var match = ai_agents.filter(function (a) { return a[0] === current; })[0];
	if (match) document.getElementById('remote_agents_status').textContent = match[1];
}
function ai_provider_changed() {
	var uuid = document.getElementById('ai_agent_provider_uuid').value;
	var type = ai_provider_types[uuid] || '';
	var sip_user = document.getElementById('agent_sip_user');
	document.querySelectorAll('.row_sip').forEach(function (e) { e.style.display = (type === 'ollama') ? 'none' : ''; });
	document.querySelectorAll('.row_ollama').forEach(function (e) { e.style.display = (type === 'ollama') ? '' : 'none'; });
	if (type === 'retell') document.querySelector('.row_sip').style.display = 'none';
	sip_user.placeholder = (type === 'vapi') ? ai_vapi_suggestion : (type === 'elevenlabs' ? '+20212345678' : '');
	var list = document.getElementById('remote_agents');
	var status = document.getElementById('remote_agents_status');
	list.innerHTML = '';
	status.textContent = (type === 'ollama') ? 'loading models…' : 'loading agents…';
	fetch('ai_agent_edit.php?action=remote_agents&provider=' + encodeURIComponent(uuid), {credentials: 'same-origin'})
		.then(function (r) { return r.json(); })
		.then(function (data) {
			ai_agents = data.agents || [];
			ai_agents.forEach(function (a) {
				var o = document.createElement('option');
				o.value = a[0];
				o.label = a[1];
				o.textContent = a[1];
				list.appendChild(o);
			});
			status.textContent = data.ok ? data.message : ('could not list agents: ' + data.message);
			ai_show_agent_name();
		})
		.catch(function () { status.textContent = 'could not list agents'; });
}
document.getElementById('agent_remote_id').addEventListener('input', ai_show_agent_name);
ai_provider_changed();
JS;
	echo "\n</script>\n";

//include the footer
	require_once "resources/footer.php";

?>
