<?php
declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', '0');

require __DIR__ . '/hestia_api.php';
require __DIR__ . '/dns_lookup.php';
require __DIR__ . '/logic.php';
require __DIR__ . '/auth.php';

$configFile = __DIR__ . '/config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    echo 'config.php is missing. Copy config.sample.php to config.php and fill in real values.';
    exit;
}
$config = require $configFile;

cfsync_require_login($config);

$api = new HestiaApi(
    $config['hestia_host'],
    (int) $config['hestia_port'],
    $config['hestia_access_code'],
    $config['hestia_secret_code'],
    $config['hestia_user']
);

$action = $_GET['action'] ?? $_POST['action'] ?? null;

/* ---------------------------------------------------------------------
 * JSON / file API actions
 * ------------------------------------------------------------------- */

if ($action !== null) {
    header('Cache-Control: no-store');

    try {
        switch ($action) {
            case 'logout':
                $_SESSION = [];
                session_destroy();
                header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
                exit;

            case 'domains':
                json_out(['domains' => array_keys($api->listDnsDomains())]);
                break;

            case 'records':
                $domain = require_domain();
                $records = $api->listDnsRecords($domain);
                $rows = [];
                foreach ($records as $id => $r) {
                    $rows[] = [
                        'id' => $id,
                        'record' => $r['RECORD'] ?? '',
                        'type' => $r['TYPE'] ?? '',
                        'priority' => $r['PRIORITY'] ?? '',
                        'value' => $r['VALUE'] ?? '',
                        'ttl' => $r['TTL'] ?? '',
                        'suspended' => ($r['SUSPENDED'] ?? 'no') === 'yes',
                    ];
                }
                usort($rows, fn($a, $b) => strcmp($a['type'], $b['type']) ?: strcmp($a['record'], $b['record']));
                json_out(['domain' => $domain, 'records' => $rows]);
                break;

            case 'verify':
                $domain = require_domain();
                json_out(['domain' => $domain, 'checks' => build_verify_checklist($api, $domain)]);
                break;

            case 'export':
                $domain = require_domain();
                $text = export_zone_text($api, $domain);
                header('Content-Type: text/plain; charset=utf-8');
                header('Content-Disposition: attachment; filename="' . $domain . '.zone.txt"');
                echo $text;
                break;

            case 'import':
                $domain = require_domain();
                $raw = (string) ($_POST['zone_text'] ?? '');
                if (trim($raw) === '') {
                    throw new RuntimeException('No zone data supplied.');
                }
                json_out(['domain' => $domain, 'results' => import_zone_text($api, $domain, $raw)]);
                break;

            case 'sync_mail_record':
                // One-click "add this expected record to Hestia's own zone" helper,
                // used when the verify checklist shows something missing from Hestia.
                $domain = require_domain();
                $record = (string) ($_POST['record'] ?? '');
                $type = strtoupper((string) ($_POST['type'] ?? ''));
                $value = (string) ($_POST['value'] ?? '');
                $priority = (string) ($_POST['priority'] ?? '');
                if ($type === '' || $value === '') {
                    throw new RuntimeException('Missing type/value.');
                }
                $api->addDnsRecord($domain, $record, $type, $value, $priority);
                json_out(['ok' => true]);
                break;

            default:
                http_response_code(400);
                json_out(['error' => 'Unknown action.']);
        }
    } catch (Throwable $e) {
        http_response_code(400);
        json_out(['error' => $e->getMessage()]);
    }
    exit;
}

/* ---------------------------------------------------------------------
 * HTML shell (dashboard)
 * ------------------------------------------------------------------- */

header('Content-Type: text/html; charset=utf-8');
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>cfsync — DNS &amp; mail sync</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="style.css">
</head>
<body>
<header class="topbar">
  <h1>cfsync</h1>
  <span class="sub">HestiaCP DNS &amp; mail sync</span>
  <a class="logout" href="?action=logout">Sign out</a>
</header>

<div class="layout">
  <nav class="domains">
    <h2>Domains</h2>
    <ul id="domain-list"><li class="muted">Loading…</li></ul>
  </nav>

  <main class="content">
    <div id="empty-state" class="panel muted">Select a domain on the left.</div>

    <div id="domain-panel" class="hidden">
      <h2 id="domain-title"></h2>

      <div class="tabs">
        <button class="tab-btn active" data-tab="verify">Mail Verify</button>
        <button class="tab-btn" data-tab="records">Records</button>
        <button class="tab-btn" data-tab="export">Export Zone</button>
        <button class="tab-btn" data-tab="import">Import Zone</button>
      </div>

      <section id="tab-verify" class="tab-pane">
        <p class="muted">Compares what Hestia expects to publish against what the public internet actually sees right now.</p>
        <div id="verify-list">Loading…</div>
        <button id="verify-refresh" class="btn">Re-verify</button>
      </section>

      <section id="tab-records" class="tab-pane hidden">
        <table class="records-table">
          <thead><tr><th>Record</th><th>Type</th><th>Priority</th><th>Value</th><th>TTL</th></tr></thead>
          <tbody id="records-body"><tr><td colspan="5" class="muted">Loading…</td></tr></tbody>
        </table>
      </section>

      <section id="tab-export" class="tab-pane hidden">
        <p class="muted">Downloads Hestia's zone for this domain as a BIND-style zone file you can hand to any other DNS provider.</p>
        <a id="export-link" class="btn" href="#">Download zone file</a>
      </section>

      <section id="tab-import" class="tab-pane hidden">
        <p class="muted">Paste BIND-style zone lines (e.g. <code>www&nbsp;IN&nbsp;A&nbsp;1.2.3.4</code> or <code>@&nbsp;TXT&nbsp;"v=spf1 ..."</code>). Each line becomes a new record in Hestia via its own API — nothing else is touched.</p>
        <textarea id="import-text" rows="10" placeholder="www IN A 1.2.3.4
@ TXT &quot;v=spf1 a mx ~all&quot;
@ MX 10 mail.example.com"></textarea>
        <button id="import-submit" class="btn">Import records</button>
        <div id="import-results"></div>
      </section>
    </div>
  </main>
</div>

<script>
const state = { domain: null };

function el(id) { return document.getElementById(id); }

async function api(action, params = {}, method = 'GET') {
  const url = new URL(window.location.href);
  url.search = '';
  url.searchParams.set('action', action);
  let opts = { method };
  if (method === 'GET') {
    for (const [k, v] of Object.entries(params)) url.searchParams.set(k, v);
  } else {
    const body = new URLSearchParams(params);
    opts.body = body;
    opts.headers = { 'Content-Type': 'application/x-www-form-urlencoded' };
  }
  const res = await fetch(url, opts);
  const data = await res.json();
  if (!res.ok) throw new Error(data.error || ('HTTP ' + res.status));
  return data;
}

function escapeHtml(s) {
  return String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

async function loadDomains() {
  try {
    const data = await api('domains');
    const list = el('domain-list');
    list.innerHTML = '';
    if (!data.domains.length) {
      list.innerHTML = '<li class="muted">No DNS zones found.</li>';
      return;
    }
    for (const d of data.domains) {
      const li = document.createElement('li');
      li.textContent = d;
      li.dataset.domain = d;
      li.addEventListener('click', () => selectDomain(d));
      list.appendChild(li);
    }
  } catch (e) {
    el('domain-list').innerHTML = '<li class="error">' + escapeHtml(e.message) + '</li>';
  }
}

function selectDomain(domain) {
  state.domain = domain;
  document.querySelectorAll('#domain-list li').forEach(li => li.classList.toggle('active', li.dataset.domain === domain));
  el('empty-state').classList.add('hidden');
  el('domain-panel').classList.remove('hidden');
  el('domain-title').textContent = domain;
  el('export-link').href = '?action=export&domain=' + encodeURIComponent(domain);
  loadVerify();
  loadRecords();
}

function statusBadge(status) {
  const map = {
    match: ['✅', 'ok', 'matches'],
    mismatch: ['⚠️', 'warn', 'differs'],
    not_live: ['❌', 'bad', 'not published'],
    live_only: ['ℹ️', 'warn', 'live, not in Hestia'],
    missing: ['❌', 'bad', 'not configured'],
  };
  const [icon, cls, label] = map[status] || ['?', '', status];
  return '<span class="badge ' + cls + '">' + icon + ' ' + label + '</span>';
}

async function loadVerify() {
  const box = el('verify-list');
  box.innerHTML = 'Checking…';
  try {
    const data = await api('verify', { domain: state.domain });
    box.innerHTML = '';
    for (const c of data.checks) {
      const row = document.createElement('div');
      row.className = 'check-row';
      row.innerHTML = `
        <div class="check-head">
          <strong>${escapeHtml(c.label)}</strong>
          ${statusBadge(c.status)}
        </div>
        <div class="check-grid">
          <div><span class="muted">Expected (Hestia)</span><code>${escapeHtml(c.expected ?? '—')}</code></div>
          <div><span class="muted">Live (public DNS)</span><code>${escapeHtml(c.live ?? '—')}</code></div>
        </div>
      `;
      box.appendChild(row);
    }
  } catch (e) {
    box.innerHTML = '<p class="error">' + escapeHtml(e.message) + '</p>';
  }
}

async function loadRecords() {
  const body = el('records-body');
  body.innerHTML = '<tr><td colspan="5" class="muted">Loading…</td></tr>';
  try {
    const data = await api('records', { domain: state.domain });
    body.innerHTML = '';
    if (!data.records.length) {
      body.innerHTML = '<tr><td colspan="5" class="muted">No records.</td></tr>';
      return;
    }
    for (const r of data.records) {
      const tr = document.createElement('tr');
      tr.innerHTML = `<td>${escapeHtml(r.record || '@')}</td><td>${escapeHtml(r.type)}</td><td>${escapeHtml(r.priority)}</td><td class="val">${escapeHtml(r.value)}</td><td>${escapeHtml(r.ttl)}</td>`;
      body.appendChild(tr);
    }
  } catch (e) {
    body.innerHTML = '<tr><td colspan="5" class="error">' + escapeHtml(e.message) + '</td></tr>';
  }
}

document.querySelectorAll('.tab-btn').forEach(btn => {
  btn.addEventListener('click', () => {
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    document.querySelectorAll('.tab-pane').forEach(p => p.classList.add('hidden'));
    btn.classList.add('active');
    el('tab-' + btn.dataset.tab).classList.remove('hidden');
  });
});

el('verify-refresh').addEventListener('click', loadVerify);

el('import-submit').addEventListener('click', async () => {
  const text = el('import-text').value;
  const resultsBox = el('import-results');
  if (!text.trim()) return;
  resultsBox.innerHTML = 'Importing…';
  try {
    const data = await api('import', { domain: state.domain, zone_text: text }, 'POST');
    resultsBox.innerHTML = data.results.map(r =>
      `<div class="import-row ${r.ok ? 'ok' : 'bad'}">` +
      `<code>${escapeHtml(r.text)}</code> — ${r.ok ? 'added' : escapeHtml(r.error)}` +
      `</div>`
    ).join('');
    loadRecords();
  } catch (e) {
    resultsBox.innerHTML = '<p class="error">' + escapeHtml(e.message) + '</p>';
  }
});

loadDomains();
</script>
</body>
</html>
