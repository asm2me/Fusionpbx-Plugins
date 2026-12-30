<?php

//includes
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once dirname(__DIR__, 2) . "/resources/check_auth.php";
	require_once __DIR__ . "/resources/classes/ai_agents.php";

//check permissions
	if (!permission_exists('ai_agent_provider_view')) {
		echo "access denied";
		exit;
	}

//add multi-lingual support
	$language = new text;
	$text = $language->get();

	$domain_uuid = $_SESSION['domain_uuid'];
	$ai = new ai_agents;

//delete
	if (($_POST['action'] ?? '') === 'delete' && permission_exists('ai_agent_provider_delete')) {
		$token = new token;
		if (!$token->validate($_SERVER['PHP_SELF'])) {
			message::add($text['message-invalid_token'] ?? 'Invalid token', 'negative');
			header('Location: ai_agent_providers.php');
			exit;
		}
		$uuids = array_filter((array)($_POST['uuids'] ?? []), 'is_uuid');
		$result = $ai->delete_providers($domain_uuid, $uuids);
		if ($result['deleted'] > 0) {
			message::add($text['message-delete']);
		}
		if (!empty($result['skipped'])) {
			message::add($text['message-provider_in_use'].' '.implode(', ', $result['skipped']), 'negative', 6000);
		}
		header('Location: ai_agent_providers.php');
		exit;
	}

//get the data
	$providers = $ai->get_providers($domain_uuid);
	$agent_counts = [];
	foreach ($ai->get_agents($domain_uuid) as $row) {
		$agent_counts[$row['ai_agent_provider_uuid']] = ($agent_counts[$row['ai_agent_provider_uuid']] ?? 0) + 1;
	}

//create token
	$object = new token;
	$token = $object->create($_SERVER['PHP_SELF']);

//include the header
	$document['title'] = $text['title-ai_agent_providers'];
	require_once "resources/header.php";

//show the content
	echo "<div class='action_bar' id='action_bar'>\n";
	echo "	<div class='heading'><b>".$text['title-ai_agent_providers']." (".count($providers).")</b></div>\n";
	echo "	<div class='actions'>\n";
	echo button::create(['type'=>'button','label'=>$text['button-agents'],'icon'=>'robot','link'=>'ai_agents.php']);
	if (permission_exists('ai_agent_provider_add')) {
		echo button::create(['type'=>'button','label'=>$text['button-add'],'icon'=>'plus','link'=>'ai_agent_provider_edit.php']);
	}
	if (permission_exists('ai_agent_provider_delete') && $providers) {
		echo button::create(['type'=>'button','label'=>$text['button-delete'],'icon'=>'trash','onclick'=>"if (confirm('".$text['confirm-delete']."')) { document.getElementById('frm_list').submit(); }"]);
	}
	echo "	</div>\n";
	echo "	<div style='clear: both;'></div>\n";
	echo "</div>\n";

	echo $text['description-ai_agent_providers']."\n";
	echo "<br /><br />\n";

	echo "<form id='frm_list' method='post'>\n";
	echo "<input type='hidden' name='action' value='delete'>\n";
	echo "<input type='hidden' name='".$token['name']."' value='".$token['hash']."'>\n";
	echo "<div class='card'>\n";
	echo "<table class='list'>\n";
	echo "<tr class='list-header'>\n";
	if (permission_exists('ai_agent_provider_delete')) {
		echo "	<th class='checkbox'><input type='checkbox' onclick=\"document.querySelectorAll('.cb_row').forEach(c => c.checked = this.checked);\"></th>\n";
	}
	echo "	<th>".$text['label-provider_name']."</th>\n";
	echo "	<th>".$text['label-provider_type']."</th>\n";
	echo "	<th>".$text['label-provider_api_key']."</th>\n";
	echo "	<th>".$text['label-provider_sip_username']." / ".$text['label-provider_url']."</th>\n";
	echo "	<th class='center'>".$text['label-agents']."</th>\n";
	echo "	<th class='center'>".$text['label-enabled']."</th>\n";
	echo "	<th class='hide-sm-dn'>".$text['label-description']."</th>\n";
	echo "</tr>\n";

	foreach ($providers as $row) {
		$edit = 'ai_agent_provider_edit.php?id='.urlencode($row['ai_agent_provider_uuid']);
		$key = $row['provider_api_key'];
		$masked = $key === '' ? '' : str_repeat('•', 6).substr($key, -4);
		echo "<tr class='list-row' href='".$edit."'>\n";
		if (permission_exists('ai_agent_provider_delete')) {
			echo "	<td class='checkbox'><input type='checkbox' class='cb_row' name='uuids[]' value='".escape($row['ai_agent_provider_uuid'])."' onclick='event.stopPropagation();'></td>\n";
		}
		echo "	<td><a href='".$edit."'>".escape($row['provider_name'])."</a></td>\n";
		echo "	<td>".escape(ai_agents::PROVIDERS[$row['provider_type']] ?? $row['provider_type'])."</td>\n";
		echo "	<td><code>".escape($masked)."</code></td>\n";
		echo "	<td>".escape($row['provider_type'] === 'ollama' ? $row['provider_url'] : $row['provider_sip_username'])."</td>\n";
		echo "	<td class='center'>".(int)($agent_counts[$row['ai_agent_provider_uuid']] ?? 0)."</td>\n";
		echo "	<td class='center'>".escape($row['provider_enabled'] === 'true' ? $text['label-true'] : $text['label-false'])."</td>\n";
		echo "	<td class='description overflow hide-sm-dn'>".escape($row['provider_description'])."</td>\n";
		echo "</tr>\n";
	}
	if (!$providers) {
		echo "<tr class='list-row'><td colspan='8' style='text-align:center; padding:20px;'>".$text['message-no_providers']."</td></tr>\n";
	}

	echo "</table>\n";
	echo "</div>\n";
	echo "</form>\n";

//include the footer
	require_once "resources/footer.php";

?>
