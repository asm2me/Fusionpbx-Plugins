<?php

//includes
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once dirname(__DIR__, 2) . "/resources/check_auth.php";
	require_once __DIR__ . "/resources/classes/ai_agents.php";

//check permissions
	if (!permission_exists('ai_agent_view')) {
		echo "access denied";
		exit;
	}

//add multi-lingual support
	$language = new text;
	$text = $language->get();

	$domain_uuid = $_SESSION['domain_uuid'];
	$domain_name = $_SESSION['domain_name'];
	$ai = new ai_agents;

//delete
	if (($_POST['action'] ?? '') === 'delete' && permission_exists('ai_agent_delete')) {
		$token = new token;
		if (!$token->validate($_SERVER['PHP_SELF'])) {
			message::add($text['message-invalid_token'] ?? 'Invalid token', 'negative');
			header('Location: ai_agents.php');
			exit;
		}
		$uuids = array_filter((array)($_POST['uuids'] ?? []), 'is_uuid');
		if ($ai->delete_agents($domain_uuid, $domain_name, $uuids) > 0) {
			message::add($text['message-delete']);
		}
		header('Location: ai_agents.php');
		exit;
	}

//get the data
	$agents = $ai->get_agents($domain_uuid);
	$provider_count = count($ai->get_providers($domain_uuid));
	$ai_settings = $ai->settings($domain_uuid);

//create token
	$object = new token;
	$token = $object->create($_SERVER['PHP_SELF']);

//include the header
	$document['title'] = $text['title-ai_agents'];
	require_once "resources/header.php";

//show the content
	echo "<div class='action_bar' id='action_bar'>\n";
	echo "	<div class='heading'><b>".$text['title-ai_agents']." (".count($agents).")</b></div>\n";
	echo "	<div class='actions'>\n";
	if (permission_exists('ai_agent_provider_view')) {
		echo button::create(['type'=>'button','label'=>$text['button-providers'],'icon'=>'key','link'=>'ai_agent_providers.php']);
	}
	if (permission_exists('ai_agent_add') && $provider_count > 0) {
		echo button::create(['type'=>'button','label'=>$text['button-add'],'icon'=>'plus','link'=>'ai_agent_edit.php']);
	}
	if (permission_exists('ai_agent_delete') && $agents) {
		echo button::create(['type'=>'button','label'=>$text['button-delete'],'icon'=>'trash','onclick'=>"if (confirm('".$text['confirm-delete']."')) { document.getElementById('frm_list').submit(); }"]);
	}
	echo "	</div>\n";
	echo "	<div style='clear: both;'></div>\n";
	echo "</div>\n";

	echo $text['description-ai_agents']."\n";
	echo "<br /><br />\n";

	if ($provider_count === 0) {
		echo "<div class='card' style='padding: 15px;'>".$text['message-no_providers']." ";
		if (permission_exists('ai_agent_provider_add')) {
			echo button::create(['type'=>'button','label'=>$text['button-add'].' '.$text['label-provider'],'icon'=>'plus','link'=>'ai_agent_provider_edit.php']);
		}
		echo "</div><br />\n";
	}

	echo "<form id='frm_list' method='post'>\n";
	echo "<input type='hidden' name='action' value='delete'>\n";
	echo "<input type='hidden' name='".$token['name']."' value='".$token['hash']."'>\n";
	echo "<div class='card'>\n";
	echo "<table class='list'>\n";
	echo "<tr class='list-header'>\n";
	if (permission_exists('ai_agent_delete')) {
		echo "	<th class='checkbox'><input type='checkbox' onclick=\"document.querySelectorAll('.cb_row').forEach(c => c.checked = this.checked);\"></th>\n";
	}
	echo "	<th>".$text['label-agent_extension']."</th>\n";
	echo "	<th>".$text['label-agent_name']."</th>\n";
	echo "	<th>".$text['label-provider']."</th>\n";
	echo "	<th class='hide-sm-dn'>".$text['label-dials']."</th>\n";
	echo "	<th class='center'>".$text['label-agent_record']."</th>\n";
	echo "	<th class='center'>".$text['label-enabled']."</th>\n";
	echo "	<th class='hide-sm-dn'>".$text['label-description']."</th>\n";
	echo "</tr>\n";

	foreach ($agents as $row) {
		$edit = 'ai_agent_edit.php?id='.urlencode($row['ai_agent_uuid']);
		$type = $row['provider_type'] ?? '';
		echo "<tr class='list-row' href='".$edit."'>\n";
		if (permission_exists('ai_agent_delete')) {
			echo "	<td class='checkbox'><input type='checkbox' class='cb_row' name='uuids[]' value='".escape($row['ai_agent_uuid'])."' onclick='event.stopPropagation();'></td>\n";
		}
		echo "	<td><a href='".$edit."'>".escape($row['agent_extension'])."</a></td>\n";
		echo "	<td>".escape($row['agent_name'])."</td>\n";
		echo "	<td>".escape(($row['provider_name'] ?? '').' ('.(ai_agents::PROVIDERS[$type] ?? $type).')')."</td>\n";
		echo "	<td class='hide-sm-dn'><code>".escape($ai->sip_target($row, $type, $ai_settings))."</code></td>\n";
		echo "	<td class='center'>".escape($row['agent_record'] === 'true' ? $text['label-true'] : $text['label-false'])."</td>\n";
		echo "	<td class='center'>".escape($row['agent_enabled'] === 'true' ? $text['label-true'] : $text['label-false'])."</td>\n";
		echo "	<td class='description overflow hide-sm-dn'>".escape($row['agent_description'])."</td>\n";
		echo "</tr>\n";
	}

	echo "</table>\n";
	echo "</div>\n";
	echo "</form>\n";

//include the footer
	require_once "resources/footer.php";

?>
