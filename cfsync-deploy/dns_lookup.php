<?php
/**
 * Public DNS lookups via DNS-over-HTTPS (Google's resolver), used as a
 * "dig from the outside world" check — independent of whatever DNS
 * provider (Cloudflare, registrar, Hestia itself) is authoritative.
 */

function doh_query(string $name, string $type): array
{
    $url = 'https://dns.google/resolve?name=' . urlencode($name) . '&type=' . urlencode($type);
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Accept: application/dns-json'],
    ]);
    $raw = curl_exec($ch);
    curl_close($ch);
    if ($raw === false) {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || empty($data['Answer']) || !is_array($data['Answer'])) {
        return [];
    }

    $typeNum = dns_type_number($type);
    $out = [];
    foreach ($data['Answer'] as $a) {
        if ($typeNum !== null && (int) ($a['type'] ?? -1) !== $typeNum) {
            continue;
        }
        $val = rtrim((string) ($a['data'] ?? ''), '.');
        $out[] = $val;
    }
    return $out;
}

function dns_type_number(string $type): ?int
{
    $map = ['A' => 1, 'NS' => 2, 'CNAME' => 5, 'SOA' => 6, 'MX' => 15, 'TXT' => 16, 'AAAA' => 28, 'SRV' => 33, 'CAA' => 257];
    return $map[strtoupper($type)] ?? null;
}

/** TXT answers from DoH come back with internal quoting/escaping; normalize to the plain string value. */
function clean_txt_value(string $v): string
{
    $v = trim($v);
    // DoH sometimes wraps long TXT strings in quotes and splits them; join split quoted segments.
    if (strlen($v) >= 2 && $v[0] === '"' && substr($v, -1) === '"') {
        $v = substr($v, 1, -1);
    }
    $v = str_replace('" "', '', $v);
    $v = str_replace('\\"', '"', $v);
    return $v;
}

function live_txt_records(string $domain): array
{
    return array_map('clean_txt_value', doh_query($domain, 'TXT'));
}

function live_mx_records(string $domain): array
{
    // "10 mail.example.com" -> keep as-is but normalize spacing.
    return array_map(function ($v) {
        return preg_replace('/\s+/', ' ', trim($v));
    }, doh_query($domain, 'MX'));
}

function find_spf(array $txtRecords): ?string
{
    foreach ($txtRecords as $t) {
        if (stripos($t, 'v=spf1') === 0) {
            return $t;
        }
    }
    return null;
}

function find_dmarc(array $txtRecords): ?string
{
    foreach ($txtRecords as $t) {
        if (stripos($t, 'v=DMARC1') === 0) {
            return $t;
        }
    }
    return null;
}

function find_dkim(array $txtRecords): ?string
{
    foreach ($txtRecords as $t) {
        if (stripos($t, 'v=DKIM1') !== false || stripos($t, 'k=rsa') !== false) {
            return $t;
        }
    }
    return null;
}

/** Loosely compares two TXT-ish values, ignoring whitespace/quote differences. */
function values_equivalent(?string $a, ?string $b): bool
{
    if ($a === null || $b === null) {
        return false;
    }
    $norm = function (string $s): string {
        $s = str_replace(['"', "'"], '', $s);
        $s = preg_replace('/\s+/', ' ', trim($s));
        return strtolower($s);
    };
    return $norm($a) === $norm($b);
}
