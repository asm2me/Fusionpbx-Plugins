<?php

//includes
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once dirname(__DIR__, 2) . "/resources/check_auth.php";
	require_once __DIR__ . "/resources/classes/ai_agents.php";

//check permissions
	if (!permission_exists('ai_agent_provider_add') && !permission_exists('ai_agent_provider_edit')) {
		echo "access denied";
		exit;
	}

//add multi-lingual support
	$language = new text;
	$text = $language->get();

	$domain_uuid = $_SESSION['domain_uuid'];
	$ai = new ai_agents;

//load the record (only from this domain)
	$provider = null;
	if (is_uuid($_REQUEST['id'] ?? null)) {
		$provider = $ai->get_provider($domain_uuid, $_REQUEST['id']);
		if (!$provider) {
			message::add($text['message-save_failed'].': not found', 'negative');
			header('Location: ai_agent_providers.php');
			exit;
		}
	}
	$action = $provider ? 'update' : 'add';
	if ($action === 'add' && !permission_exists('ai_agent_provider_add')) { echo "access denied"; exit; }
	if ($action === 'update' && !permission_exists('ai_agent_provider_edit')) { echo "access denied"; exit; }

//test the connection (lists the agents of the account)
	if (($_POST['action'] ?? '') === 'test' && $provider) {
		$token = new token;
		if ($token->validate($_SERVER['PHP_SELF'])) {
			$result = $ai->remote_agents($provider);
			if ($result['ok']) {
				$names = array_slice(array_column($result['agents'], 1), 0, 10);
				message::add($result['message'].($names ? ': '.implode(', ', $names) : ''), 'positive', 10000);
			}
			else {
				message::add('Connection failed: '.$result['message'], 'negative', 10000);
			}
			//Ollama: also check the speech servers
			if ($provider['provider_type'] === 'ollama') {
				$speech = $ai->test_speech($provider);
				message::add('Speech: '.$speech['message'], $speech['ok'] ? 'positive' : 'negative', 10000);
			}
		}
		header('Location: ai_agent_provider_edit.php?id='.urlencode($provider['ai_agent_provider_uuid']));
		exit;
	}

//save
	$errors = [];
	if (($_POST['action'] ?? '') === 'save') {
		$token = new token;
		if (!$token->validate($_SERVER['PHP_SELF'])) {
			message::add($text['message-invalid_token'] ?? 'Invalid token', 'negative');
			header('Location: ai_agent_providers.php');
			exit;
		}

		$form = [
			'provider_type' => $_POST['provider_type'] ?? '',
			'provider_name' => trim($_POST['provider_name'] ?? ''),
			'provider_api_key' => trim($_POST['provider_api_key'] ?? ''),
			'provider_sip_username' => trim($_POST['provider_sip_username'] ?? ''),
			'provider_sip_password' => trim($_POST['provider_sip_password'] ?? ''),
			'provider_url' => rtrim(trim($_POST['provider_url'] ?? ''), '/'),
			'provider_stt_url' => trim($_POST['provider_stt_url'] ?? ''),
			'provider_stt_model' => trim($_POST['provider_stt_model'] ?? ''),
			'provider_tts_url' => trim($_POST['provider_tts_url'] ?? ''),
			'provider_tts_model' => trim($_POST['provider_tts_model'] ?? ''),
			'provider_speech_key' => trim($_POST['provider_speech_key'] ?? ''),
			'provider_enabled' => ($_POST['provider_enabled'] ?? '') === 'true' ? 'true' : 'false',
			'provider_description' => trim($_POST['provider_description'] ?? ''),
		];
		$is_ollama = $form['provider_type'] === 'ollama';
		//empty secret fields keep what is saved (tick "clear" to remove an optional one)
		if ($provider) {
			if ($form['provider_api_key'] === '' && empty($_POST['clear_api_key'])) $form['provider_api_key'] = $provider['provider_api_key'];
			if ($form['provider_speech_key'] === '' && empty($_POST['clear_speech_key'])) $form['provider_speech_key'] = $provider['provider_speech_key'];
			if ($form['provider_sip_password'] === '' && $form['provider_sip_username'] !== '') $form['provider_sip_password'] = $provider['provider_sip_password'];
		}
		if ($form['provider_sip_username'] === '' || $is_ollama) {
			$form['provider_sip_username'] = '';
			$form['provider_sip_password'] = '';
		}
		if (!$is_ollama) {
			foreach (['provider_url', 'provider_stt_url', 'provider_stt_model', 'provider_tts_url', 'provider_tts_model', 'provider_speech_key'] as $f) $form[$f] = '';
		}

		$url_pattern = "/^https?:\/\/[^\s\"'<>]+$/";
		if (!isset(ai_agents::PROVIDERS[$form['provider_type']])) $errors[] = $text['label-provider_type'];
		if ($form['provider_name'] === '') $errors[] = $text['label-provider_name'];
		if ((!$is_ollama && $form['provider_api_key'] === '') || preg_match("/[\s'\"]/", $form['provider_api_key'].$form['provider_speech_key'])) $errors[] = $text['label-provider_api_key'];
		if ($is_ollama) {
			if (!preg_match($url_pattern, $form['provider_url'])) $errors[] = $text['label-provider_url'];
			if (!preg_match($url_pattern, $form['provider_stt_url'])) $errors[] = $text['label-provider_stt_url'];
			if (!preg_match($url_pattern, $form['provider_tts_url'])) $errors[] = $text['label-provider_tts_url'];
		}
		if (preg_match("/[,'{}\[\]\s]/", $form['provider_sip_username'].$form['provider_sip_password'])) $errors[] = $text['label-provider_sip_username'].' / '.$text['label-provider_sip_password'];
		if ($form['provider_sip_username'] !== '' && $form['provider_sip_password'] === '') $errors[] = $text['label-provider_sip_password'];

		if (!$errors) {
			$form['domain_uuid'] = $domain_uuid;
			if ($provider) $form['ai_agent_provider_uuid'] = $provider['ai_agent_provider_uuid'];
			$result = $ai->save_provider($form);
			if ($result['ok']) {
				message::add($text[$action === 'add' ? 'message-add' : 'message-update'] ?? 'Saved');
				header('Location: ai_agent_provider_edit.php?id='.urlencode($result['uuid']));
				exit;
			}
			message::add($text['message-save_failed'].': '.$result['message'], 'negative', 8000);
		}
		else {
			message::add('Check: '.implode(', ', $errors), 'negative', 6000);
		}
		$values = $form;
	}
	else {
		$values = $provider ?: [
			'provider_type' => 'elevenlabs',
			'provider_name' => '',
			'provider_api_key' => '',
			'provider_sip_username' => '',
			'provider_sip_password' => '',
			'provider_url' => '',
			'provider_stt_url' => '',
			'provider_stt_model' => '',
			'provider_tts_url' => '',
			'provider_tts_model' => '',
			'provider_speech_key' => '',
			'provider_enabled' => 'true',
			'provider_description' => '',
		];
	}
	$has_key = $provider && $provider['provider_api_key'] !== '';
	$has_password = $provider && $provider['provider_sip_password'] !== '';
	$has_speech_key = $provider && $provider['provider_speech_key'] !== '';
	$mask = function ($secret) { return str_repeat('•', 6).substr($secret, -4); };

//create token
	$object = new token;
	$token = $object->create($_SERVER['PHP_SELF']);

//include the header
	$document['title'] = $text['title-ai_agent_provider_edit'];
	require_once "resources/header.php";

//show the content
	echo "<form id='frm_edit' method='post'>\n";
	echo "<input type='hidden' name='".$token['name']."' value='".$token['hash']."'>\n";
	echo "<input type='hidden' name='action' id='frm_action' value='save'>\n";
	if ($provider) {
		echo "<input type='hidden' name='id' value='".escape($provider['ai_agent_provider_uuid'])."'>\n";
	}

	echo "<div class='action_bar' id='action_bar'>\n";
	echo "	<div class='heading'><b>".$text['title-ai_agent_provider_edit']."</b></div>\n";
	echo "	<div class='actions'>\n";
	echo button::create(['type'=>'button','label'=>$text['button-back'],'icon'=>'arrow-left','link'=>'ai_agent_providers.php']);
	if ($provider) {
		echo button::create(['type'=>'button','label'=>$text['button-test'],'icon'=>'plug','style'=>'margin-left: 15px;','onclick'=>"document.getElementById('frm_action').value='test'; document.getElementById('frm_edit').submit();"]);
	}
	echo button::create(['type'=>'submit','label'=>$text['button-save'],'icon'=>'check','id'=>'btn_save','style'=>'margin-left: 15px;']);
	echo "	</div>\n";
	echo "	<div style='clear: both;'></div>\n";
	echo "</div>\n";

	echo $text['description-ai_agent_provider_edit']."\n";
	echo "<br /><br />\n";

	echo "<div class='card'>\n";
	echo "<table width='100%' border='0' cellpadding='0' cellspacing='0'>\n";

	echo "<tr><td width='30%' class='vncellreq' valign='top'>".$text['label-provider_type']."</td><td width='70%' class='vtable'>\n";
	echo "	<select class='formfld' name='provider_type' id='provider_type' onchange='ai_type_changed();'>\n";
	foreach (ai_agents::PROVIDERS as $type => $label) {
		echo "		<option value='".$type."' ".($values['provider_type'] === $type ? "selected='selected'" : "").">".escape($label)."</option>\n";
	}
	echo "	</select><br />".$text['description-provider_type']."\n";
	echo "</td></tr>\n";

	echo "<tr><td class='vncellreq' valign='top'>".$text['label-provider_name']."</td><td class='vtable'>\n";
	echo "	<input class='formfld' type='text' name='provider_name' maxlength='255' value='".escape($values['provider_name'])."' required='required'><br />".$text['description-provider_name']."\n";
	echo "</td></tr>\n";

	//Ollama server
	echo "<tr class='row_ollama'><td class='vncellreq' valign='top'>".$text['label-provider_url']."</td><td class='vtable'>\n";
	echo "	<input class='formfld' type='text' name='provider_url' style='min-width: 320px;' maxlength='255' placeholder='http://192.168.1.10:11434' value='".escape($values['provider_url'])."'><br />".$text['description-provider_url']."\n";
	echo "</td></tr>\n";

	echo "<tr id='row_api_key'><td class='vncell' valign='top' id='label_api_key'>".$text['label-provider_api_key']."</td><td class='vtable'>\n";
	echo "	<input class='formfld' type='password' name='provider_api_key' autocomplete='new-password' value='' placeholder='".($has_key ? escape($mask($provider['provider_api_key'])) : '')."'>\n";
	if ($has_key) echo "	<label class='row_ollama' style='margin-left: 10px;'><input type='checkbox' name='clear_api_key' value='1'> clear</label>\n";
	echo "	<br /><span class='row_cloud'>".$text['description-provider_api_key']."</span><span class='row_ollama'>".$text['description-provider_api_key_ollama']."</span>\n";
	echo "</td></tr>\n";

	//speech servers (Ollama)
	echo "<tr class='row_ollama'><td class='vncellreq' valign='top'>".$text['label-provider_stt_url']."</td><td class='vtable'>\n";
	echo "	<input class='formfld' type='text' name='provider_stt_url' style='min-width: 320px;' maxlength='255' placeholder='http://192.168.1.10:8000/v1/audio/transcriptions' value='".escape($values['provider_stt_url'])."'>\n";
	echo "	<input class='formfld' type='text' name='provider_stt_model' style='min-width: 220px;' maxlength='255' placeholder='Systran/faster-whisper-small' value='".escape($values['provider_stt_model'])."'><br />".$text['description-provider_stt_url']."\n";
	echo "</td></tr>\n";

	echo "<tr class='row_ollama'><td class='vncellreq' valign='top'>".$text['label-provider_tts_url']."</td><td class='vtable'>\n";
	echo "	<input class='formfld' type='text' name='provider_tts_url' style='min-width: 320px;' maxlength='255' placeholder='http://192.168.1.10:8000/v1/audio/speech' value='".escape($values['provider_tts_url'])."'>\n";
	echo "	<input class='formfld' type='text' name='provider_tts_model' style='min-width: 220px;' maxlength='255' placeholder='speaches-ai/Kokoro-82M-v1.0-ONNX' value='".escape($values['provider_tts_model'])."'><br />".$text['description-provider_tts_url']."\n";
	echo "</td></tr>\n";

	echo "<tr class='row_ollama'><td class='vncell' valign='top'>".$text['label-provider_speech_key']."</td><td class='vtable'>\n";
	echo "	<input class='formfld' type='password' name='provider_speech_key' autocomplete='new-password' value='' placeholder='".($has_speech_key ? escape($mask($provider['provider_speech_key'])) : '')."'>\n";
	if ($has_speech_key) echo "	<label style='margin-left: 10px;'><input type='checkbox' name='clear_speech_key' value='1'> clear</label>\n";
	echo "	<br />".$text['description-provider_speech_key']."\n";
	echo "</td></tr>\n";

	//SIP login (cloud providers)
	echo "<tr class='row_cloud'><td class='vncell' valign='top'>".$text['label-provider_sip_username']."</td><td class='vtable'>\n";
	echo "	<input class='formfld' type='text' name='provider_sip_username' maxlength='64' autocomplete='off' value='".escape($values['provider_sip_username'])."'><br />".$text['description-provider_sip_username']."\n";
	echo "</td></tr>\n";

	echo "<tr class='row_cloud'><td class='vncell' valign='top'>".$text['label-provider_sip_password']."</td><td class='vtable'>\n";
	echo "	<input class='formfld' type='password' name='provider_sip_password' maxlength='64' autocomplete='new-password' value='' placeholder='".($has_password ? '••••••' : '')."'><br />".$text['description-provider_sip_password']."\n";
	echo "</td></tr>\n";

	echo "<tr><td class='vncellreq' valign='top'>".$text['label-enabled']."</td><td class='vtable'>\n";
	echo "	<select class='formfld' name='provider_enabled'>\n";
	echo "		<option value='true' ".($values['provider_enabled'] === 'true' ? "selected='selected'" : "").">".$text['label-true']."</option>\n";
	echo "		<option value='false' ".($values['provider_enabled'] !== 'true' ? "selected='selected'" : "").">".$text['label-false']."</option>\n";
	echo "	</select>\n";
	echo "</td></tr>\n";

	echo "<tr><td class='vncell' valign='top'>".$text['label-description']."</td><td class='vtable'>\n";
	echo "	<input class='formfld' type='text' name='provider_description' maxlength='255' value='".escape($values['provider_description'])."'>\n";
	echo "</td></tr>\n";

	echo "</table>\n";
	echo "</div>\n";
	echo "</form>\n";

//show the fields of the chosen provider type
	echo "<script>\n";
	echo "var ai_has_key = ".($has_key ? 'true' : 'false').";\n";
	echo <<<'JS'
function ai_type_changed() {
	var ollama = document.getElementById('provider_type').value === 'ollama';
	document.querySelectorAll('.row_ollama').forEach(function (e) { e.style.display = ollama ? '' : 'none'; });
	document.querySelectorAll('.row_cloud').forEach(function (e) { e.style.display = ollama ? 'none' : ''; });
	document.getElementById('label_api_key').className = (ollama || ai_has_key) ? 'vncell' : 'vncellreq';
}
ai_type_changed();
JS;
	echo "\n</script>\n";

//include the footer
	require_once "resources/footer.php";

?>
