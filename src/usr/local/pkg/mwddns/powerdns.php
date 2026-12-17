<?php
/*
 * mwddns/powerdns.php  –  PowerDNS provider for MWDDNS
 *
 * Placed at: /usr/local/pkg/mwddns/powerdns.php
 *
 * Supports provider key:  powerdns
 *
 * Authentication: X-API-Key header (PowerDNS HTTP API built-in auth).
 * API version:    /api/v1
 * Protocol:       REST – PATCH on /zones/<zone_id> with RRset replacement.
 *                 A single PATCH replaces the entire RRset for a name+type,
 *                 so we never need to know individual record IDs.
 *
 * Provider contract:
 *   mwddns_powerdns_fields()
 *   mwddns_powerdns_validate()
 *   mwddns_powerdns_update()
 */

/* =========================================================
 * Provider contract
 * ========================================================= */

function mwddns_powerdns_fields(): array
{
    return [
        [
            'key'         => 'pdns_url',
            'label'       => mwddns_t('API Server URL'),
            'type'        => 'text',
            'required'    => true,
            'placeholder' => 'https://dns.example.com',
            'help'        => mwddns_t('Base URL of the PowerDNS HTTP API, without a trailing slash. Include the port if non-standard (default 8081 for authoritative server).'),
        ],
        [
            'key'         => 'pdns_scheme',
            'label'       => mwddns_t('Connection protocol'),
            'type'        => 'select',
            'required'    => true,
            'options'     => ['https' => 'HTTPS', 'http' => 'HTTP'],
            'help'        => mwddns_t('Choose HTTP or HTTPS. HTTP sends the API key and DNS changes without encryption; use a trusted protected connection. HTTPS verifies the server certificate.'),
        ],
        [
            'key'         => 'pdns_api_key',
            'label'       => mwddns_t('API Key'),
            'type'        => 'password',
            'required'    => true,
            'placeholder' => mwddns_t('PowerDNS API key'),
            'help'        => mwddns_t('Set via api-key= in pdns.conf. Sent as the X-API-Key HTTP header. Stored in plain text in pfSense config.xml.'),
        ],
        [
            'key'         => 'pdns_server_id',
            'label'       => mwddns_t('Server ID'),
            'type'        => 'text',
            'required'    => false,
            'placeholder' => 'localhost',
            'help'        => mwddns_t('PowerDNS server identifier (almost always "localhost"). Leave blank to use the default.'),
        ],
        [
            'key'         => 'pdns_zone',
            'label'       => mwddns_t('Zone Name'),
            'type'        => 'text',
            'required'    => true,
            'placeholder' => mwddns_t('e.g. example.com'),
            'help'        => mwddns_t('The authoritative zone name in PowerDNS that contains the hostname to update. Do not include a trailing dot.'),
        ],
        [
            'key'    => 'pdns_full_zone_read',
            'label'  => mwddns_t('Read the whole zone'),
            'type'   => 'checkbox',
            'cvalue' => '1',
            'help'   => mwddns_t('On PowerDNS 4.9 and earlier, enable this if filtered reads omit disabled records (e.g. with gmysql, gpgsql or gsqlite3). PowerDNS 5.0 and later include them by default. MWDDNS reads the whole zone once per rule. If the read times out or exceeds 4 MiB, MWDDNS writes the records without comparing them.'),
        ],
    ];
}

function mwddns_pdns_remote_http(string $url): bool
{
    $parts = parse_url($url);
    if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'http') {
        return false;
    }
    $host = strtolower(trim($parts['host'] ?? '', '[]'));
    $loopback = in_array($host, ['localhost', '::1'], true) ||
        (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) &&
            strncmp($host, '127.', 4) === 0);
    return !$loopback;
}

/** Legacy rules derive the scheme from their URL without rewriting config.xml. */
function mwddns_pdns_normalize_transport(array $rule): array
{
    if (isset($rule['pdns_scheme']) && in_array($rule['pdns_scheme'], ['http', 'https'], true)) {
        $url = trim($rule['pdns_url'] ?? '');
        if ($url !== '') {
            $rule['pdns_url'] = $rule['pdns_scheme'] . '://' .
                preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $url);
        }
    }
    return $rule;
}

/** The administrator chooses HTTP/HTTPS; neither permits unsafe URL/header syntax. */
function mwddns_pdns_transport_error(array $rule): string
{
    if (isset($rule['pdns_scheme']) && !in_array($rule['pdns_scheme'], ['http', 'https'], true)) {
        return 'Choose HTTP or HTTPS.';
    }
    $rule = mwddns_pdns_normalize_transport($rule);
    $url = trim($rule['pdns_url'] ?? '');
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host']) ||
        !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) ||
        isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) ||
        isset($parts['fragment']) || preg_match('/[\x00-\x20\x7f]/', $url)) {
        return 'PowerDNS URL must be an HTTP(S) base URL without credentials, query or fragment.';
    }
    if (preg_match('/[\x00-\x1f\x7f]/', $rule['pdns_api_key'] ?? '')) {
        return 'PowerDNS API key must not contain control characters.';
    }
    return '';
}

function mwddns_powerdns_validate(array $post, array &$errors): bool
{
    $transportError = mwddns_pdns_transport_error($post);
    if ($transportError !== '') {
        $errors[] = mwddns_t($transportError);
    }
    if (trim($post['pdns_api_key'] ?? '') === '') {
        $errors[] = mwddns_t('PowerDNS API Key is required.');
    }
    if (!preg_match('/^([a-zA-Z0-9\-]+\.)+[a-zA-Z]{2,}$/', trim($post['pdns_zone'] ?? ''))) {
        $errors[] = mwddns_t('PowerDNS Zone Name must be a valid domain name (e.g. example.com).');
    }
    return empty($errors);
}

/**
 * Synchronise PowerDNS A and/or AAAA records via RRset PATCH.
 *
 * $ipsByType  – ['A' => ['1.2.3.4'=>true, …], 'AAAA' => ['::1'=>true, …]]
 * $rule       – saved rule array from config.xml
 *
 * Returns: ['ok' => bool, 'message' => string, 'actions' => [...]]
 */
function mwddns_powerdns_update(array $ipsByType, array $rule): array
{
    $rule = mwddns_pdns_normalize_transport($rule);
    $baseUrl  = rtrim(trim($rule['pdns_url']      ?? ''), '/');
    $apiKey   = trim($rule['pdns_api_key']   ?? '');
    $serverId = trim($rule['pdns_server_id'] ?? '') ?: 'localhost';
    $zone     = trim($rule['pdns_zone']      ?? '');
    $hostname = trim($rule['hostname']       ?? '');
    // PowerDNS TTLs are plain seconds with no automatic value, so the GUI's
    // "1 = automatic" would publish a one-second TTL. Use 300 s instead.
    $ttl      = (int)($rule['ttl']    ?? 300);
    $ttl      = $ttl <= 1 ? 300 : $ttl;

    if ($baseUrl === '' || $apiKey === '' || $zone === '') {
        return ['ok' => false, 'message' => 'PowerDNS URL, API key, or zone is missing.', 'actions' => []];
    }

    $transportError = mwddns_pdns_transport_error($rule);
    if ($transportError !== '') {
        return ['ok' => false, 'message' => $transportError, 'actions' => []];
    }
    if (mwddns_pdns_remote_http($baseUrl)) {
        mwddns_log('PowerDNS HTTP selected: API key and DNS changes are not encrypted. Use HTTPS or a protected connection.', LOG_WARNING);
    }

    // PowerDNS zone IDs use a trailing dot
    $zoneId   = rtrim($zone, '.') . '.';
    $fqdn     = rtrim($hostname, '.') . '.';  // record name must have trailing dot

    $rrsets   = [];
    $actions  = [];
    $anyError = false;

    $url = $baseUrl . '/api/v1/servers/' . rawurlencode($serverId) . '/zones/' . rawurlencode($zoneId);

    // One read of the whole zone serves all record types.
    $zoneRrsets = ($rule['pdns_full_zone_read'] ?? '0') === '1'
        ? mwddns_pdns_read_rrsets($url, $apiKey)
        : false;

    foreach ($ipsByType as $type => $currentIPs) {
        // PowerDNS raises the SOA serial on every PATCH of a zone with
        // SOA-EDIT-API, even when nothing changed. Skip RRsets that match.
        // Some servers return the whole zone for each filtered GET. Release
        // the previous result before decoding the next one.
        unset($rrsetsNow);
        $rrsetsNow = ($rule['pdns_full_zone_read'] ?? '0') === '1'
            ? $zoneRrsets
            : mwddns_pdns_read_rrsets($url, $apiKey, $fqdn, $type);
        if ($rrsetsNow !== null && mwddns_pdns_rrset_matches($rrsetsNow, $fqdn, $type, array_keys($currentIPs), $ttl)) {
            foreach (array_keys($currentIPs) as $ip) {
                $actions[] = ['action' => 'unchanged', 'ip' => $ip, 'type' => $type, 'ok' => true, 'error' => ''];
            }
            continue;
        }

        // Build the records array: all current IPs become the new RRset content
        $records = [];
        foreach (array_keys($currentIPs) as $ip) {
            $records[] = ['content' => $ip, 'disabled' => false];
            $actions[] = ['action' => 'upserted', 'ip' => $ip, 'type' => $type, 'ok' => true, 'error' => ''];
        }

        $rrsets[] = [
            'name'       => $fqdn,
            'type'       => $type,
            'ttl'        => $ttl,
            'changetype' => 'REPLACE',
            'records'    => $records,
        ];
    }

    if (empty($ipsByType)) {
        return ['ok' => false, 'message' => 'No RRsets to update.', 'actions' => []];
    }
    if (empty($rrsets)) {
        return ['ok' => true, 'message' => 'Records already up to date.', 'actions' => $actions];
    }

    $res = mwddns_pdns_request('PATCH', $url, $apiKey, ['rrsets' => $rrsets]);

    if (!$res['ok']) {
        // Mark all pre-logged actions as failed
        foreach ($actions as &$a) {
            if ($a['action'] === 'unchanged') {
                continue;
            }
            $a['ok']    = false;
            $a['error'] = $res['error'];
        }
        unset($a);
        $anyError = true;
    }

    return [
        'ok'      => !$anyError,
        'message' => $anyError ? 'PowerDNS API call failed: ' . $res['error'] : 'Records updated successfully.',
        'actions' => $actions,
    ];
}

/* =========================================================
 * Internal PowerDNS HTTP API helpers
 * ========================================================= */

// Time a lookup must leave for the PATCH. A WebGUI update has 20 s in all;
// a slow GET must not use the time the write needs.
const MWDDNS_PDNS_WRITE_RESERVE_MS = 10000;
const MWDDNS_PDNS_MIN_LOOKUP_MS    = 1000;
const MWDDNS_PDNS_MAX_LOOKUP_BYTES = 4 * 1024 * 1024;

/**
 * Read RRsets of the zone: one name and type, or the whole zone without them.
 * Returns null when they cannot be read, so the caller writes.
 * Reads only use the time beyond MWDDNS_PDNS_WRITE_RESERVE_MS; when less is
 * left, nothing is read.
 *
 * On PowerDNS 4.9 and earlier, filtered reads can omit disabled records
 * (e.g. with gmysql, gpgsql or gsqlite3). The whole-zone list includes them.
 */
function mwddns_pdns_read_rrsets(string $zoneUrl, string $apiKey, ?string $fqdn = null, ?string $type = null): ?array
{
    $lookupMs = mwddns_request_timeout_ms() - MWDDNS_PDNS_WRITE_RESERVE_MS;
    if (isset($GLOBALS['mwddns_batch_lookup_ms'])) {
        $lookupMs = min($lookupMs, $GLOBALS['mwddns_batch_lookup_ms']);
    }
    if ($lookupMs < MWDDNS_PDNS_MIN_LOOKUP_MS) {
        return null;
    }
    if ($fqdn !== null) {
        $zoneUrl .= '?' . http_build_query(['rrset_name' => $fqdn, 'rrset_type' => $type]);
    }
    // Charge elapsed read time, including failures and JSON decoding. Time
    // spent on writes or other providers does not consume this allowance.
    $started = hrtime(true);
    try {
        $res = mwddns_pdns_request('GET', $zoneUrl, $apiKey, null, $lookupMs);
    } finally {
        if (isset($GLOBALS['mwddns_batch_lookup_ms'])) {
            $elapsedMs = (int)ceil((hrtime(true) - $started) / 1000000);
            $GLOBALS['mwddns_batch_lookup_ms'] = max(0, $GLOBALS['mwddns_batch_lookup_ms'] - $elapsedMs);
        }
    }
    // A partial response cannot establish that an RRset is complete.
    if (!$res['ok'] || $res['http'] !== 200 || !is_array($res['data']['rrsets'] ?? null)) {
        return null;
    }
    return $res['data']['rrsets'];
}

/**
 * Check whether an RRset already has exactly the wanted addresses and TTL.
 * $rrsets may hold other names and types too (whole zone, or a server that
 * ignores the filter); only the wanted name and type count.
 */
function mwddns_pdns_rrset_matches(array $rrsets, string $fqdn, string $type, array $ips, int $ttl): bool
{
    $current = [];
    foreach ($rrsets as $rrset) {
        if (strcasecmp((string)($rrset['name'] ?? ''), $fqdn) !== 0 || ($rrset['type'] ?? '') !== $type) {
            continue;
        }
        if ((int)($rrset['ttl'] ?? 0) !== $ttl) {
            return false;
        }
        foreach ($rrset['records'] ?? [] as $record) {
            $address = @inet_pton((string)($record['content'] ?? ''));
            if (!empty($record['disabled']) || $address === false) {
                return false;
            }
            $current[] = $address;
        }
    }

    $wanted = array_map('inet_pton', array_map('strval', $ips));
    // Packed addresses are binary strings; the default sort may compare
    // numeric-looking ones as numbers and keep ties in input order.
    sort($current, SORT_STRING);
    sort($wanted, SORT_STRING);
    return $current === $wanted;
}

/**
 * Execute a PowerDNS REST API request.
 * Returns: ['ok' => bool, 'http' => int, 'data' => array, 'error' => string]
 */
function mwddns_pdns_request(string $method, string $url, string $apiKey, ?array $body = null, ?int $maxMs = null): array
{
    $headers = [
        'X-API-Key: ' . $apiKey,
        'Content-Type: application/json',
        'Accept: application/json',
    ];

    $timeoutMs = mwddns_request_timeout_ms();
    if ($maxMs !== null) {
        $timeoutMs = min($timeoutMs, $maxMs);
    }
    if ($timeoutMs <= 0) {
        return ['ok' => false, 'http' => 0, 'data' => [], 'error' => 'MWDDNS request deadline exceeded.'];
    }
    $raw = '';
    $isLookup = strtoupper($method) === 'GET';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        // Check every chunk before buffering it. A filtered GET can also
        // return the entire zone, with no Content-Length to check up front.
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$raw, $isLookup): int {
            $bytes = strlen($chunk);
            if ($isLookup && strlen($raw) + $bytes > MWDDNS_PDNS_MAX_LOOKUP_BYTES) {
                return 0; // Abort the transfer. Never decode a partial response.
            }
            $raw .= $chunk;
            return $bytes;
        },
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT_MS     => $timeoutMs,
        CURLOPT_CONNECTTIMEOUT_MS => min(5000, $timeoutMs),
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
    ]);

    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }

    $sent = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    unset($ch); // PHP 8 uses CurlHandle objects; curl_close is deprecated in 8.5.

    if ($sent === false || $err !== '') {
        return ['ok' => false, 'http' => 0, 'data' => [], 'error' => $err ?: 'PowerDNS transfer failed.'];
    }

    // PowerDNS returns 204 No Content on a successful PATCH
    $ok   = ($http >= 200 && $http < 300);
    $data = $raw !== '' ? (json_decode($raw, true) ?? []) : [];

    return [
        'ok'    => $ok,
        'http'  => $http,
        'data'  => $data,
        'error' => $ok ? '' : ($data['error'] ?? "HTTP $http"),
    ];
}
