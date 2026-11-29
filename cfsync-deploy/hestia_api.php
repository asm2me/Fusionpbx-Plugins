<?php
/**
 * Minimal HestiaCP REST API client.
 * Docs: https://hestiacp.com/docs/reference/api.html
 *
 * Uses the modern "hash" (access_key:secret_key) auth and returncode=no
 * (data mode): HTTP 200/204 = success, body is the raw command output
 * (JSON-decoded automatically when it looks like JSON); any other HTTP
 * status means the body is an error message (often "Error: ...").
 */

class HestiaApiException extends Exception {}

class HestiaApi
{
    private string $host;
    private int $port;
    private string $hash; // "access_code:secret_code"
    private string $user;
    private string $scheme;

    public function __construct(string $host, int $port, string $accessCode, string $secretCode, string $user, string $scheme = 'https')
    {
        $this->host = $host;
        $this->port = $port;
        $this->hash = $accessCode . ':' . $secretCode;
        $this->user = $user;
        $this->scheme = $scheme; // overridable only for local testing against a plain-HTTP fake server
    }

    /**
     * Low-level call. $args is a positional list mapped to arg1, arg2, ...
     * Returns decoded JSON (array) when the response is valid JSON,
     * otherwise the raw trimmed string ('' for a 204 No Content success).
     */
    public function call(string $cmd, array $args = [])
    {
        $post = [
            'hash' => $this->hash,
            'returncode' => 'no',
            'cmd' => $cmd,
        ];
        foreach (array_values($args) as $i => $val) {
            $post['arg' . ($i + 1)] = (string) $val;
        }

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $this->scheme . '://' . $this->host . ':' . $this->port . '/api/',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($post),
            CURLOPT_TIMEOUT => 20,
        ]);
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new HestiaApiException("Connection error calling $cmd: $err");
        }
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $raw = trim((string) $raw);

        if ($httpCode === 200 || $httpCode === 204) {
            if ($raw === '') {
                return '';
            }
            $decoded = json_decode($raw, true);
            return (json_last_error() === JSON_ERROR_NONE) ? $decoded : $raw;
        }

        $msg = $raw;
        if (stripos($msg, 'Error:') === 0) {
            $msg = trim(substr($msg, 6));
        }
        if ($msg === '') {
            $msg = "HTTP $httpCode (no message)";
        }
        throw new HestiaApiException("Hestia API error ($cmd): $msg");
    }

    public function listDnsDomains(): array
    {
        $data = $this->call('v-list-dns-domains', [$this->user, 'json']);
        return is_array($data) ? $data : [];
    }

    public function listDnsRecords(string $domain): array
    {
        $data = $this->call('v-list-dns-records', [$this->user, $domain, 'json']);
        return is_array($data) ? $data : [];
    }

    /** Returns the raw DKIM DNS line, e.g. mail._domainkey IN TXT "v=DKIM1; k=rsa; p=...". */
    public function getMailDomainDkimDns(string $domain): ?string
    {
        try {
            $data = $this->call('v-list-mail-domain-dkim-dns', [$this->user, $domain]);
            if (is_string($data) && $data !== '') {
                return $data;
            }
            return null;
        } catch (HestiaApiException $e) {
            return null;
        }
    }

    /**
     * Add a DNS record.
     * v-add-dns-record USER DOMAIN RECORD TYPE VALUE [PRIORITY] [ID] [RESTART] [TTL]
     */
    public function addDnsRecord(string $domain, string $record, string $type, string $value, string $priority = ''): void
    {
        $this->call('v-add-dns-record', [$this->user, $domain, $record, $type, $value, $priority, '', 'yes']);
    }

    public function getUser(): string
    {
        return $this->user;
    }
}
