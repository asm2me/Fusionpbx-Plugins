<?php

/*
	FusionPBX - AI Agent
	Installs the Lua app into the FreeSWITCH scripts directory
	(<scripts>/app/ai_agents/*.lua) each time App Defaults runs.
	Uses only ai_agent_* variable names: app_defaults files share one scope.
*/

if ($domains_processed == 1) {

	$ai_agent_scripts_dir = $_SESSION['switch']['scripts']['dir'] ?? '';
	if (empty($ai_agent_scripts_dir)) {
		$ai_agent_database = new database;
		$ai_agent_scripts_dir = $ai_agent_database->select(
			"select default_setting_value from v_default_settings
			 where default_setting_category = 'switch' and default_setting_subcategory = 'scripts'
			   and default_setting_name = 'dir' and default_setting_enabled = 'true'", null, 'column');
		unset($ai_agent_database);
	}
	if (empty($ai_agent_scripts_dir)) {
		$ai_agent_scripts_dir = '/usr/share/freeswitch/scripts';
	}

	$ai_agent_source_dir = __DIR__.'/resources/scripts/app/ai_agents';
	$ai_agent_target_dir = rtrim($ai_agent_scripts_dir, '/').'/app/ai_agents';
	if (is_dir($ai_agent_scripts_dir) && is_dir($ai_agent_source_dir)) {
		if (!is_dir($ai_agent_target_dir)) {
			@mkdir($ai_agent_target_dir, 0755, true);
		}
		//keep FreeSWITCH's user as the owner when this runs as root (upgrade.php on the CLI)
		$ai_agent_owner = @fileowner($ai_agent_scripts_dir);
		$ai_agent_as_root = function_exists('posix_getuid') && posix_getuid() === 0 && $ai_agent_owner !== false;
		if ($ai_agent_as_root) @chown($ai_agent_target_dir, $ai_agent_owner);
		foreach (glob($ai_agent_source_dir.'/*.lua') as $ai_agent_file) {
			$ai_agent_target = $ai_agent_target_dir.'/'.basename($ai_agent_file);
			if (@copy($ai_agent_file, $ai_agent_target) && $ai_agent_as_root) {
				@chown($ai_agent_target, $ai_agent_owner);
			}
		}
	}
	unset($ai_agent_scripts_dir, $ai_agent_source_dir, $ai_agent_target_dir, $ai_agent_owner, $ai_agent_as_root, $ai_agent_file, $ai_agent_target);

}

?>
