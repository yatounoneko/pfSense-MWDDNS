<?php
/*
 * mwddns/cloudflare.php  –  Cloudflare DNS provider for MWDDNS
 *
 * Placed at: /usr/local/pkg/mwddns/cloudflare.php
 *
 * Implements the standard MWDDNS provider contract:
 *   mwddns_cloudflare_fields()    – field definitions for the edit UI
 *   mwddns_cloudflare_validate()  – validate provider-specific POST data
 *   mwddns_cloudflare_update()    – sync A/AAAA records with the Cloudflare API
 */

define('MWDDNS_CF_API', 'https://api.cloudflare.com/client/v4');
define('MWDDNS_CF_PAGE_SIZE', 100);  // Cloudflare's default page size
define('MWDDNS_CF_MAX_PAGES', 50);

/* =========================================================
 * Provider contract
 * ========================================================= */

/**
 * Field definitions rendered by mwddns_edit.php.
 * Each element: [key, label, type, required, placeholder, help, cvalue, pattern]
 */
function mwddns_cloudflare_fields(): array
{
    return [
        [
            'key'         => 'token',
            'label'       => 'API Token',
            'type'        => 'password',
            'required'    => true,
            'placeholder' => mwddns_t('Cloudflare API Token with DNS edit permission'),
            'help'        => mwddns_t('Create a token at Cloudflare Dashboard → My Profile → API Tokens with Zone → DNS → Edit permission.') .
                             '<br><strong class="text-warning">' .
                             mwddns_t('Tokens are stored in plain text in pfSense\'s config.xml. Restrict the token to only the required zone and permission.') .
                             '</strong>',
        ],
        [
            'key'         => 'zone_id',
            'label'       => 'Zone ID',
            'type'        => 'text',
            'required'    => true,
            'placeholder' => mwddns_t('32-character hex string'),
            'pattern'     => '[0-9a-fA-F]{32}',
            'help'        => mwddns_t('Found in Cloudflare Dashboard → (select domain) → Overview → Zone ID.'),
        ],
        [
            'key'    => 'proxied',
            'label'  => mwddns_t('Cloudflare Proxy (orange cloud)'),
            'type'   => 'checkbox',
            'cvalue' => '1',
            'help'   => mwddns_t('When enabled, traffic is proxied through Cloudflare CDN. TTL is forced to "auto" by Cloudflare.'),
        ],
    ];
}

/**
 * Validate Cloudflare-specific POST fields.
 * Appends error strings to $errors; returns true when clean.
 */
function mwddns_cloudflare_validate(array $post, array &$errors): bool
{
    if (trim($post['token'] ?? '') === '') {
        $errors[] = mwddns_t('Cloudflare API token is required.');
    }
    if (!preg_match('/^[0-9a-f]{32}$/i', trim($post['zone_id'] ?? ''))) {
        $errors[] = mwddns_t('Cloudflare Zone ID must be a 32-character hexadecimal string.');
    }
    return empty($errors);
}

/**
 * Synchronise Cloudflare A and/or AAAA records.
 *
 * $ipsByType  – ['A' => ['1.2.3.4'=>true, …], 'AAAA' => ['::1'=>true, …]]
 * $rule       – saved rule array from config.xml
 *
 * Returns: ['ok' => bool, 'message' => string, 'actions' => [...], 'synced_types' => [...]]
 */
function mwddns_cloudflare_update(array $ipsByType, array $rule, array $removeOnly = [], array $held = []): array
{
    $token   = $rule['token']   ?? '';
    $zone_id = $rule['zone_id'] ?? '';
    $host    = $rule['hostname'] ?? '';
    $ttl     = max(1, (int)($rule['ttl'] ?? 300));
    $proxied = ($rule['proxied'] ?? '0') === '1';

    if ($token === '' || $zone_id === '') {
        return ['ok' => false, 'message' => 'Cloudflare token or zone_id is missing.', 'actions' => []];
    }

    // Cloudflare requires TTL=1 (Auto) for proxied records; any other value is rejected.
    if ($proxied) {
        $ttl = 1;
    }

    $actions  = [];
    $failed = [];

    foreach ($ipsByType as $type => $currentIPs) {
        $cfRecords = mwddns_cf_list_records($token, $zone_id, $host, $type);
        if ($cfRecords === null) {
            $actions[] = ['action' => 'error', 'ip' => '', 'type' => $type, 'ok' => false,
                          'error' => "Failed to fetch {$type} records from Cloudflare."];
            $failed[$type] = true;
            continue;
        }

        // Keyed by canonical address, so "2001:DB8::1" matches "2001:db8::1".
        $cfMap = [];
        foreach ($cfRecords as $rec) {
            $content = (string)($rec['content'] ?? '');
            $cfMap[mwddns_cf_ip_key($content)] = ['id' => $rec['id'], 'ip' => $content];
        }

        $upsertsOK = true;
        $res = ['ok' => true, 'error' => ''];
        foreach (array_keys($currentIPs) as $ip) {
            $key = mwddns_cf_ip_key((string)$ip);
            if (isset($cfMap[$key])) {
                if (isset($held[$type][$key])) {
                    unset($cfMap[$key]);
                    continue;
                }
                $res = mwddns_cf_update_record($token, $zone_id, $cfMap[$key]['id'], $ip, $ttl, $proxied);
                $actions[] = ['action' => 'updated', 'ip' => $ip, 'type' => $type, 'ok' => $res['ok'], 'error' => $res['error']];
                unset($cfMap[$key]);
            } else {
                $res = mwddns_cf_create_record($token, $zone_id, $host, $type, $ip, $ttl, $proxied);
                $actions[] = ['action' => 'created', 'ip' => $ip, 'type' => $type, 'ok' => $res['ok'], 'error' => $res['error']];
            }
            if (!$res['ok']) {
                $failed[$type] = true;
                $upsertsOK = false;
            }
        }

        if (!$upsertsOK) {
            $actions[] = ['action' => 'preserved', 'ip' => '', 'type' => $type, 'ok' => false,
                'error' => 'Old records retained because an add/update operation failed.'];
            continue;
        }

        foreach ($cfMap as $key => $old) {
            if (isset($removeOnly[$type]) && !isset($removeOnly[$type][$key])) {
                continue;
            }
            $res = mwddns_cf_delete_record($token, $zone_id, $old['id']);
            $actions[] = ['action' => 'deleted', 'ip' => $old['ip'], 'type' => $type, 'ok' => $res['ok'], 'error' => $res['error']];
            if (!$res['ok']) {
                $failed[$type] = true;
            }
        }
    }

    return [
        'ok'      => !$failed,
        'message' => $failed ? 'One or more Cloudflare API calls failed.' : 'Records updated successfully.',
        'actions' => $actions,
        'synced_types' => array_keys(array_diff_key($ipsByType, $failed)),
    ];
}

/**
 * In proxy mode, recursive DNS no longer reflects origin A/AAAA records.
 * Tell UI/widget to match against Cloudflare API records instead.
 */
function mwddns_cloudflare_should_use_api_match(array $rule): bool
{
    return ($rule['proxied'] ?? '0') === '1';
}

/**
 * List configured A/AAAA record IPs from Cloudflare for UI/widget matching.
 * Returns null on API error.
 */
function mwddns_cloudflare_list_records(array $rule, string $type): ?array
{
    if (!in_array($type, ['A', 'AAAA'], true)) {
        return null;
    }

    $token   = trim($rule['token'] ?? '');
    $zone_id = trim($rule['zone_id'] ?? '');
    $host    = trim($rule['hostname'] ?? '');
    if ($token === '' || $zone_id === '' || $host === '') {
        return null;
    }

    $records = mwddns_cf_list_records($token, $zone_id, $host, $type);
    if (!is_array($records)) {
        return null;
    }

    $ips = [];
    foreach ($records as $rec) {
        $ip = $rec['content'] ?? '';
        if (is_string($ip) && $ip !== '') {
            $ips[] = $ip;
        }
    }
    return $ips;
}

/* =========================================================
 * Internal Cloudflare API helpers
 * ========================================================= */

/**
 * Execute a Cloudflare REST API request.
 * Returns: ['ok' => bool, 'http' => int, 'data' => array, 'error' => string]
 */
function mwddns_cf_request(string $method, string $url, string $token, ?array $body = null): array
{
    $headers = [
        'Authorization: Bearer ' . $token,
        'Content-Type: application/json',
    ];

    $timeoutMs = mwddns_request_timeout_ms();
    if ($timeoutMs <= 0) {
        return ['ok' => false, 'http' => 0, 'data' => [], 'error' => 'MWDDNS request deadline exceeded.'];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT_MS     => $timeoutMs,
        CURLOPT_CONNECTTIMEOUT_MS => min(5000, $timeoutMs),
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
    ]);

    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }

    $raw  = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    unset($ch); // PHP 8 CurlHandle is released when references are dropped.

    if ($err) {
        return ['ok' => false, 'http' => 0, 'data' => [], 'error' => $err];
    }

    $data = json_decode($raw, true) ?? [];
    $ok   = ($http >= 200 && $http < 300) && !empty($data['success']);

    return [
        'ok'    => $ok,
        'http'  => $http,
        'data'  => $data,
        'error' => $ok ? '' : ($data['errors'][0]['message'] ?? "HTTP $http"),
    ];
}

/**
 * List all A or AAAA records for $hostname in $zone_id.
 * Reads every page reported by result_info, so no stale record escapes
 * deletion. Returns null if any page fails or the listing is incomplete.
 */
function mwddns_cf_list_records(string $token, string $zone_id, string $hostname, string $type = 'A'): ?array
{
    $records = [];
    for ($page = 1; $page <= MWDDNS_CF_MAX_PAGES; $page++) {
        $url = MWDDNS_CF_API . '/zones/' . rawurlencode($zone_id) . '/dns_records?' .
               http_build_query(['name' => $hostname, 'type' => $type,
                                 'page' => $page, 'per_page' => MWDDNS_CF_PAGE_SIZE]);
        $res = mwddns_cf_request('GET', $url, $token);
        if (!$res['ok']) {
            return null;
        }
        $batch = $res['data']['result'] ?? [];
        if (!is_array($batch)) {
            return null;
        }
        $records = array_merge($records, $batch);
        $pages = $res['data']['result_info']['total_pages'] ?? null;
        if (is_numeric($pages) ? $page >= (int)$pages : count($batch) < MWDDNS_CF_PAGE_SIZE) {
            return $records;
        }
        if (count($batch) === 0) {
            return null;  // total_pages promised more results than were returned.
        }
    }
    return null;  // Page limit reached before the end of the listing.
}

/** Comparison key for an address: its canonical form, or the text as given. */
function mwddns_cf_ip_key(string $ip): string
{
    $packed = @inet_pton($ip);
    return $packed === false ? $ip : inet_ntop($packed);
}

/** Create a new Cloudflare A or AAAA record. */
function mwddns_cf_create_record(
    string $token, string $zone_id, string $hostname,
    string $type, string $ip, int $ttl, bool $proxied
): array {
    $url = MWDDNS_CF_API . '/zones/' . rawurlencode($zone_id) . '/dns_records';
    return mwddns_cf_request('POST', $url, $token, [
        'type'    => $type,
        'name'    => $hostname,
        'content' => $ip,
        'ttl'     => $ttl,
        'proxied' => $proxied,
    ]);
}

/**
 * Update an existing Cloudflare A or AAAA record.
 * PATCH changes only the fields sent. PUT would overwrite the record and reset
 * everything omitted, such as its comment, tags and settings.
 */
function mwddns_cf_update_record(
    string $token, string $zone_id, string $record_id,
    string $ip, int $ttl, bool $proxied
): array {
    $url = MWDDNS_CF_API . '/zones/' . rawurlencode($zone_id) .
           '/dns_records/' . rawurlencode($record_id);
    return mwddns_cf_request('PATCH', $url, $token, [
        'content' => $ip,
        'ttl'     => $ttl,
        'proxied' => $proxied,
    ]);
}

/** Delete a Cloudflare DNS record. */
function mwddns_cf_delete_record(string $token, string $zone_id, string $record_id): array
{
    $url = MWDDNS_CF_API . '/zones/' . rawurlencode($zone_id) .
           '/dns_records/' . rawurlencode($record_id);
    return mwddns_cf_request('DELETE', $url, $token);
}
