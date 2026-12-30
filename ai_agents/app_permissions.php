<?php

	$y = 0;
	foreach (['ai_agent', 'ai_agent_provider'] as $ai_agent_object) {
		foreach (['view', 'add', 'edit', 'delete'] as $ai_agent_action) {
			$apps[$x]['permissions'][$y]['name'] = $ai_agent_object.'_'.$ai_agent_action;
			$apps[$x]['permissions'][$y]['groups'][] = 'superadmin';
			$apps[$x]['permissions'][$y]['groups'][] = 'admin';
			$y++;
		}
	}
	unset($ai_agent_object, $ai_agent_action);

?>
