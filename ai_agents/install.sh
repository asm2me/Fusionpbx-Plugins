#!/bin/bash
#
# Install or update the AI Agent app on a FusionPBX server.
# Run as root from the copied app folder:   sudo bash install.sh
#
# Installs this app only (it does not run the full FusionPBX upgrade, so other
# apps, the menu and group permissions are left as they are):
#   1. copies the app to /var/www/fusionpbx/app/ai_agents (an existing copy is kept as ai_agents.bak.<time>)
#   2. creates its tables (upgrade.php --schema adds missing tables/fields only)
#   3. copies the Lua app to <scripts>/app/ai_agents
#   4. adds the menu item under Applications (superadmin, admin), the permissions
#      (superadmin, admin and, when present, Superadmin2, admin2) and the default settings
# Running it again is safe: rows that already exist are skipped.

set -euo pipefail
trap 'echo "FAILED at line $LINENO: $BASH_COMMAND" >&2' ERR

[ "$(id -u)" -eq 0 ] || { echo "run as root: sudo bash $0"; exit 1; }

SRC="$(cd "$(dirname "$0")" && pwd)"
WEB=/var/www/fusionpbx
APP="$WEB/app/ai_agents"
CONF=""
for f in /etc/fusionpbx/config.conf /usr/local/etc/fusionpbx/config.conf; do
	if [ -f "$f" ]; then CONF="$f"; break; fi
done
[ -f "$SRC/app_config.php" ] || { echo "app files not found next to $0"; exit 1; }
[ -n "$CONF" ] || { echo "FusionPBX config.conf not found"; exit 1; }

conf() { sed -nE "s/^$1 *= *(.*)$/\1/p" "$CONF" | head -1; }
export PGPASSWORD="$(conf database.0.password)"
DB_PORT="$(conf database.0.port)"
PSQL=(psql -h "$(conf database.0.host)" -p "${DB_PORT:-5432}" -U "$(conf database.0.username)" -d "$(conf database.0.name)" -v ON_ERROR_STOP=1 -qAt)

echo "== 1. app files"
if [ "$SRC" != "$APP" ]; then
	if [ -d "$APP" ]; then
		mv "$APP" "$APP.bak.$(date +%s)"
	fi
	cp -r "$SRC" "$APP"
fi
chown -R www-data:www-data "$APP"
ls "$APP"

echo "== 2. tables"
(cd "$WEB" && php core/upgrade/upgrade.php --schema >/tmp/ai_agents_schema.log 2>&1) || { echo "schema update failed, see /tmp/ai_agents_schema.log"; exit 1; }
"${PSQL[@]}" -c "select table_name from information_schema.tables where table_name in ('v_ai_agents','v_ai_agent_providers') order by 1"

echo "== 3. Lua app"
SCRIPTS=$("${PSQL[@]}" -c "select default_setting_value from v_default_settings where default_setting_category='switch' and default_setting_subcategory='scripts' and default_setting_name='dir' and default_setting_enabled='true' limit 1")
SCRIPTS=${SCRIPTS:-/usr/share/freeswitch/scripts}
mkdir -p "$SCRIPTS/app/ai_agents"
cp "$APP"/resources/scripts/app/ai_agents/*.lua "$SCRIPTS/app/ai_agents/"
chown -R "$(stat -c %U "$SCRIPTS")": "$SCRIPTS/app/ai_agents"
ls -l "$SCRIPTS/app/ai_agents"

echo "== 4. menu, permissions, default settings"
"${PSQL[@]}" <<'SQL'
begin;

-- menu item under "Applications" of every menu that has one and lacks the item
insert into v_menu_items (menu_item_uuid, menu_uuid, menu_item_parent_uuid, uuid, menu_item_title, menu_item_link, menu_item_icon, menu_item_category, insert_date)
select gen_random_uuid(), p.menu_uuid, p.menu_item_uuid, '9623db1c-4911-4f46-8d1a-840ecaa0a270', 'AI Agent', '/app/ai_agents/ai_agents.php', 'fa-solid fa-robot', 'internal', now()
from v_menu_items p
where p.menu_item_parent_uuid is null and p.menu_item_title = 'Applications'
  and not exists (select 1 from v_menu_items m where m.menu_uuid = p.menu_uuid and m.menu_item_link = '/app/ai_agents/ai_agents.php');

insert into v_menu_item_groups (menu_item_group_uuid, menu_uuid, menu_item_uuid, group_name, group_uuid, insert_date)
select gen_random_uuid(), m.menu_uuid, m.menu_item_uuid, g.group_name, g.group_uuid, now()
from v_menu_items m
join v_groups g on g.group_name in ('superadmin', 'admin') and g.domain_uuid is null
where m.menu_item_link = '/app/ai_agents/ai_agents.php'
  and not exists (select 1 from v_menu_item_groups x where x.menu_item_uuid = m.menu_item_uuid and x.group_uuid = g.group_uuid);

-- menu titles: the menu only shows items that have a title row for the user's language
insert into v_menu_languages (menu_language_uuid, menu_uuid, menu_item_uuid, menu_language, menu_item_title, insert_date)
select gen_random_uuid(), m.menu_uuid, m.menu_item_uuid, l.menu_language,
	case when l.menu_language like 'ar-%' then 'وكيل الذكاء الاصطناعي' else 'AI Agent' end, now()
from v_menu_items m
join (select distinct menu_uuid, menu_language from v_menu_languages) l on l.menu_uuid = m.menu_uuid
where m.menu_item_link = '/app/ai_agents/ai_agents.php'
  and not exists (select 1 from v_menu_languages x where x.menu_item_uuid = m.menu_item_uuid and x.menu_language = l.menu_language);

-- permissions
insert into v_group_permissions (group_permission_uuid, domain_uuid, permission_name, permission_protected, permission_assigned, group_name, group_uuid, insert_date)
select gen_random_uuid(), null, p.name, 'false', 'true', g.group_name, g.group_uuid, now()
from (values ('ai_agent_view'), ('ai_agent_add'), ('ai_agent_edit'), ('ai_agent_delete'),
             ('ai_agent_provider_view'), ('ai_agent_provider_add'), ('ai_agent_provider_edit'), ('ai_agent_provider_delete')) as p(name)
join v_groups g on g.group_name in ('superadmin', 'admin', 'Superadmin2', 'admin2') and g.domain_uuid is null
where not exists (select 1 from v_group_permissions x where x.permission_name = p.name and x.group_uuid = g.group_uuid);

-- default settings (same values and UUIDs as app_config.php)
insert into v_default_settings (default_setting_uuid, default_setting_category, default_setting_subcategory, default_setting_name, default_setting_value, default_setting_enabled, default_setting_description, insert_date)
select s.uuid::uuid, 'ai_agents', s.sub, s.type, s.value, 'true', s.description, now()
from (values
	('3521f894-9b13-48cf-b8ef-9f304eeaecf3', 'sip_profile', 'text', 'public', 'SIP profile used to send calls to the AI provider. It must have a public IP.'),
	('ee3e0dff-35ff-447c-abc6-61d0df80552f', 'elevenlabs_sip_host', 'text', 'sip.rtc.elevenlabs.io;transport=tcp', 'ElevenLabs SIP host and URI parameters. Calls go to sip:<number>@<this>.'),
	('20d5652a-7301-479b-8c5a-f2dda2a6a850', 'vapi_sip_host', 'text', 'sip.vapi.ai', 'Vapi SIP host (sip.eu.vapi.ai for EU accounts). Calls go to sip:<sip user>@<this>.'),
	('e1afd10f-278a-4acd-87cc-3090b131e8c5', 'retell_sip_host', 'text', 'sip.retellai.com;transport=tcp', 'Retell SIP host and URI parameters. Calls go to sip:<call_id>@<this>.'),
	('1710fa99-a643-491f-bd4b-037a10f26f7e', 'api_timeout', 'numeric', '8', 'Seconds to wait for a provider API (Retell registers every call through its API).'),
	('c6b6cf40-3670-44ef-8758-4e08967e8e95', 'dialplan_order', 'numeric', '101', 'Dialplan order of the extension created for each agent.'),
	('80c48601-d11e-4824-8536-9646702e2da9', 'ollama_timeout', 'numeric', '60', 'Ollama: seconds to wait for each reply from the model.'),
	('7d7f594a-6c9c-41d0-b26f-0900fc8a3261', 'ollama_max_turns', 'numeric', '20', 'Ollama: most caller/agent exchanges in one call before it ends.'),
	('350e4e38-bb6f-4492-850a-d9acd03e8f06', 'ollama_max_speech', 'numeric', '30', 'Ollama: longest caller utterance recorded, in seconds.'),
	('53966c72-8b62-4fc4-9ba3-e6377ea995af', 'ollama_silence_seconds', 'numeric', '2', 'Ollama: seconds of silence that end the caller''s turn.'),
	('5a738bce-4fa3-431d-a695-91257ec0d006', 'ollama_silence_threshold', 'numeric', '200', 'Ollama: energy level below which audio counts as silence. Raise it on noisy lines.'),
	('470d3081-205b-4319-a568-a663d3832c50', 'speech_timeout', 'numeric', '30', 'Ollama: seconds to wait for the speech-to-text and text-to-speech servers.')
) as s(uuid, sub, type, value, description)
where not exists (select 1 from v_default_settings d where d.default_setting_category = 'ai_agents' and d.default_setting_subcategory = s.sub);

commit;

select 'menu: ' || m.menu_item_title || ' under ' || p.menu_item_title || ' for ' || string_agg(g.group_name, ',')
from v_menu_items m join v_menu_items p on p.menu_item_uuid = m.menu_item_parent_uuid
left join v_menu_item_groups g on g.menu_item_uuid = m.menu_item_uuid
where m.menu_item_link = '/app/ai_agents/ai_agents.php' group by m.menu_item_title, p.menu_item_title;
select 'menu titles: ' || count(*) from v_menu_languages l join v_menu_items m using (menu_item_uuid) where m.menu_item_link = '/app/ai_agents/ai_agents.php';
select 'permissions: ' || count(*) from v_group_permissions where permission_name like 'ai_agent%';
select 'default settings: ' || count(*) from v_default_settings where default_setting_category = 'ai_agents';
SQL

echo
echo "Done. Log out and back in to see Applications > AI Agent (the menu is cached in the session)."
