<?php
/*
 * mwddns/alidns.php  –  Alibaba Cloud DNS provider for MWDDNS
 *
 * Placed at: /usr/local/pkg/mwddns/alidns.php
 *
 * Supports two provider keys registered in mwddns.inc:
 *   alidns_intl  –  International endpoint (ap-southeast-1)
 *   alidns_cn    –  China mainland endpoint  (default region)
 *
 * Authentication: Alibaba Cloud RPC V1 (HMAC-SHA1).
 * API product:    Alidns (Cloud DNS)
 * API version:    2015-01-09
 *
 * Provider contract functions exposed:
 *   mwddns_alidns_intl_fields()   / mwddns_alidns_cn_fields()
 *   mwddns_alidns_intl_validate() / mwddns_alidns_cn_validate()
 *   mwddns_alidns_intl_update()   / mwddns_alidns_cn_update()
 */

define('MWDDNS_ALIDNS_API_VERSION', '2015-01-09');
define('MWDDNS_ALIDNS_PAGE_SIZE',   500);  // DescribeDomainRecords maximum
define('MWDDNS_ALIDNS_MAX_PAGES',   20);   // 10,000 keyword matches
// Endpoint map keyed by provider key
define('MWDDNS_ALIDNS_ENDPOINTS', serialize([
    'alidns_intl' => 'https://alidns.ap-southeast-1.aliyuncs.com',
    'alidns_cn'   => 'https://alidns.aliyuncs.com',
]));

/* =========================================================
 * Provider contract – International
 * ========================================================= */

function mwddns_alidns_intl_fields(): array
{
    return mwddns_alidns_fields('alidns_intl');
}

function mwddns_alidns_intl_validate(array $post, array &$errors): bool
{
    return mwddns_alidns_validate_impl($post, $errors);
}

function mwddns_alidns_intl_update(array $ipsByType, array $rule, array $removeOnly = [], array $held = []): array
{
    return mwddns_alidns_update_impl($ipsByType, $rule, 'alidns_intl', $removeOnly, $held);
}

/* =========================================================
 * Provider contract – China
 * ========================================================= */

function mwddns_alidns_cn_fields(): array
{
    return mwddns_alidns_fields('alidns_cn');
}

function mwddns_alidns_cn_validate(array $post, array &$errors): bool
{
    return mwddns_alidns_validate_impl($post, $errors);
}

function mwddns_alidns_cn_update(array $ipsByType, array $rule, array $removeOnly = [], array $held = []): array
{
    return mwddns_alidns_update_impl($ipsByType, $rule, 'alidns_cn', $removeOnly, $held);
}

/* =========================================================
 * Shared field definitions
 * ========================================================= */

function mwddns_alidns_fields(string $providerKey): array
{
    $regionNote = ($providerKey === 'alidns_cn')
        ? mwddns_t('Endpoint: China mainland (alidns.aliyuncs.com)')
        : mwddns_t('Endpoint: International / Asia Pacific (alidns.ap-southeast-1.aliyuncs.com)');

    return [
        [
            'key'         => 'access_key_id',
            'label'       => 'AccessKey ID',
            'type'        => 'text',
            'required'    => true,
            'placeholder' => mwddns_t('Alibaba Cloud AccessKey ID'),
            'help'        => mwddns_t('Found in Alibaba Cloud Console → AccessKey Management.') .
                             ' <em>' . $regionNote . '</em>',
        ],
        [
            'key'         => 'access_key_secret',
            'label'       => 'AccessKey Secret',
            'type'        => 'password',
            'required'    => true,
            'placeholder' => mwddns_t('Alibaba Cloud AccessKey Secret'),
            'help'        => mwddns_t('Keep secret. Stored in plain text in pfSense config.xml. Use a RAM sub-account with only DNS permissions.'),
        ],
        [
            'key'         => 'ali_domain',
            'label'       => mwddns_t('Root Domain'),
            'type'        => 'text',
            'required'    => true,
            'placeholder' => mwddns_t('e.g. example.com'),
            'help'        => mwddns_t('The root domain registered in Alibaba Cloud DNS. The subdomain prefix (RR) is derived automatically from the Hostname field.'),
        ],
    ];
}

/* =========================================================
 * Shared validation
 * ========================================================= */

function mwddns_alidns_validate_impl(array $post, array &$errors): bool
{
    if (trim($post['access_key_id'] ?? '') === '') {
        $errors[] = mwddns_t('Alibaba Cloud AccessKey ID is required.');
    }
    if (trim($post['access_key_secret'] ?? '') === '') {
        $errors[] = mwddns_t('Alibaba Cloud AccessKey Secret is required.');
    }
    if (!preg_match('/^([a-zA-Z0-9\-]+\.)+[a-zA-Z]{2,}$/', trim($post['ali_domain'] ?? ''))) {
        $errors[] = mwddns_t('Root Domain must be a valid domain name (e.g. example.com).');
    }
    return empty($errors);
}

/* =========================================================
 * Shared update implementation
 * ========================================================= */

function mwddns_alidns_update_impl(array $ipsByType, array $rule, string $providerKey,
    array $removeOnly = [], array $held = []): array
{
    $akId    = trim($rule['access_key_id']     ?? '');
    $akSec   = trim($rule['access_key_secret'] ?? '');
    $domain  = trim($rule['ali_domain']        ?? '');
    $host    = trim($rule['hostname']          ?? '');
    $ttl     = max(600, (int)($rule['ttl'] ?? 600));  // AliDNS minimum TTL is 600s

    if ($akId === '' || $akSec === '' || $domain === '') {
        return ['ok' => false, 'message' => 'Alibaba Cloud credentials or domain are missing.', 'actions' => []];
    }

    // Derive the RR (subdomain prefix) from hostname and root domain
    $rr = mwddns_alidns_derive_rr($host, $domain);
    if ($rr === null) {
        return ['ok' => false, 'message' => "Hostname '{$host}' does not belong to domain '{$domain}'.", 'actions' => []];
    }

    $endpoints = unserialize(MWDDNS_ALIDNS_ENDPOINTS);
    $endpoint  = $endpoints[$providerKey];

    $actions  = [];
    $failed = [];

    foreach ($ipsByType as $type => $currentIPs) {
        $records = mwddns_alidns_list_records($akId, $akSec, $endpoint, $domain, $rr, $type);
        if ($records === null) {
            $actions[] = ['action' => 'error', 'ip' => '', 'type' => $type, 'ok' => false,
                          'error' => "Failed to fetch {$type} records from Alibaba Cloud DNS."];
            $failed[$type] = true;
            continue;
        }

        // Use the same canonical IPv6 spelling as the WAN history.
        $aliMap = [];
        foreach ($records as $rec) {
            $packed = @inet_pton($rec['Value']);
            $aliMap[$packed === false ? $rec['Value'] : inet_ntop($packed)] = $rec['RecordId'];
        }

        $upsertsOK = true;
        $res = ['ok' => true, 'error' => ''];
        foreach (array_keys($currentIPs) as $ip) {
            if (isset($aliMap[$ip])) {
                if (isset($held[$type][$ip])) {
                    unset($aliMap[$ip]);
                    continue;
                }
                $res = mwddns_alidns_update_record($akId, $akSec, $endpoint, $aliMap[$ip], $rr, $type, $ip, $ttl);
                $actions[] = ['action' => 'updated', 'ip' => $ip, 'type' => $type, 'ok' => $res['ok'], 'error' => $res['error']];
                unset($aliMap[$ip]);
            } else {
                $res = mwddns_alidns_add_record($akId, $akSec, $endpoint, $domain, $rr, $type, $ip, $ttl);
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

        foreach ($aliMap as $oldIP => $recordId) {
            if (isset($removeOnly[$type]) && !isset($removeOnly[$type][$oldIP])) {
                continue;
            }
            $res = mwddns_alidns_delete_record($akId, $akSec, $endpoint, $recordId);
            $actions[] = ['action' => 'deleted', 'ip' => $oldIP, 'type' => $type, 'ok' => $res['ok'], 'error' => $res['error']];
            if (!$res['ok']) {
                $failed[$type] = true;
            }
        }
    }

    return [
        'ok'      => !$failed,
        'message' => $failed ? 'One or more Alibaba Cloud DNS API calls failed.' : 'Records updated successfully.',
        'actions' => $actions,
        'synced_types' => array_keys(array_diff_key($ipsByType, $failed)),
    ];
}

/**
 * Derive the DNS RR (subdomain prefix) from a FQDN and root domain.
 * Returns '@' for the apex, or the subdomain label(s), or null if hostname
 * does not end with the root domain.
 *
 * Example: ('home.example.com', 'example.com') → 'home'
 *          ('example.com',      'example.com') → '@'
 */
function mwddns_alidns_derive_rr(string $hostname, string $domain): ?string
{
    $hostname = rtrim(strtolower($hostname), '.');
    $domain   = rtrim(strtolower($domain), '.');

    if ($hostname === $domain) {
        return '@';
    }

    $suffix = '.' . $domain;
    if (str_ends_with($hostname, $suffix)) {
        return substr($hostname, 0, strlen($hostname) - strlen($suffix));
    }

    return null;
}

/* =========================================================
 * Alibaba Cloud DNS API calls (RPC V1 / HMAC-SHA1)
 * ========================================================= */

/**
 * Encode a value using RFC3986 (Alibaba Cloud V1 percentEncode spec).
 * PHP's rawurlencode is RFC3986-compliant for this purpose.
 */
function mwddns_alidns_penc(string $s): string
{
    return rawurlencode($s);
}

/**
 * Sign and execute an Alibaba Cloud RPC V1 API call.
 * Returns: ['ok' => bool, 'http' => int, 'data' => array, 'error' => string]
 */
function mwddns_alidns_call(
    string $akId, string $akSec, string $endpoint,
    string $action, array $params
): array {
    $commonParams = [
        'Action'           => $action,
        'AccessKeyId'      => $akId,
        'Format'           => 'JSON',
        'Version'          => MWDDNS_ALIDNS_API_VERSION,
        'SignatureMethod'   => 'HMAC-SHA1',
        'SignatureVersion'  => '1.0',
        'SignatureNonce'    => bin2hex(random_bytes(16)),
        'Timestamp'        => gmdate('Y-m-d\TH:i:s\Z'),
    ];

    $all = array_merge($commonParams, $params);
    ksort($all);

    // Build canonical query string (RFC3986 encoded)
    $parts = [];
    foreach ($all as $k => $v) {
        $parts[] = mwddns_alidns_penc((string)$k) . '=' . mwddns_alidns_penc((string)$v);
    }
    $canonicalQuery = implode('&', $parts);

    // String to sign: "GET&%2F&<encoded_canonical_query>"
    $stringToSign = 'GET&%2F&' . mwddns_alidns_penc($canonicalQuery);
    $signature    = base64_encode(hash_hmac('sha1', $stringToSign, $akSec . '&', true));
    $all['Signature'] = $signature;

    $url = $endpoint . '/?' . http_build_query($all);

    $timeoutMs = mwddns_request_timeout_ms();
    if ($timeoutMs <= 0) {
        return ['ok' => false, 'http' => 0, 'data' => [], 'error' => 'MWDDNS request deadline exceeded.'];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT_MS     => $timeoutMs,
        CURLOPT_CONNECTTIMEOUT_MS => min(5000, $timeoutMs),
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPGET        => true,
    ]);

    $raw  = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    unset($ch); // PHP 8 CurlHandle is released when references are dropped.

    if ($err) {
        return ['ok' => false, 'http' => 0, 'data' => [], 'error' => $err];
    }

    $data = json_decode($raw, true) ?? [];
    $ok   = ($http >= 200 && $http < 300) && !isset($data['Code']);

    return [
        'ok'    => $ok,
        'http'  => $http,
        'data'  => $data,
        'error' => $ok ? '' : ($data['Message'] ?? $data['Code'] ?? "HTTP $http"),
    ];
}

/**
 * List A or AAAA records for a given RR under a domain.
 * Returns array of record objects, or null on error.
 *
 * RRKeyWord is a fuzzy match, so other names containing the RR (www0, www1, ...)
 * share the result set. Read every page before filtering: a partial list would
 * hide stale records from deletion. An incomplete read returns null.
 */
function mwddns_alidns_list_records(
    string $akId, string $akSec, string $endpoint,
    string $domain, string $rr, string $type = 'A'
): ?array {
    $matches = [];
    $seen    = 0;
    for ($page = 1; $page <= MWDDNS_ALIDNS_MAX_PAGES; $page++) {
        $res = mwddns_alidns_call($akId, $akSec, $endpoint, 'DescribeDomainRecords', [
            'DomainName'  => $domain,
            'RRKeyWord'   => $rr,
            'TypeKeyWord' => $type,
            'PageNumber'  => $page,
            'PageSize'    => MWDDNS_ALIDNS_PAGE_SIZE,
        ]);
        if (!$res['ok']) {
            return null;
        }

        // AliDNS collapses a single record into an object, not an array
        $raw = $res['data']['DomainRecords']['Record'] ?? [];
        if (!is_array($raw)) {
            return null;
        }
        if (isset($raw['RecordId'])) {
            $raw = [$raw];
        }
        $seen += count($raw);

        // Keep only exact RR + type matches (keyword search returns partial matches)
        foreach ($raw as $r) {
            if (is_array($r) && ($r['RR'] ?? null) === $rr && ($r['Type'] ?? null) === $type) {
                $matches[] = $r;
            }
        }

        $total = $res['data']['TotalCount'] ?? null;
        if (is_numeric($total)) {
            if ($seen >= (int)$total) {
                return $matches;
            }
            if (count($raw) === 0) {
                return null;  // Fewer records than TotalCount: the listing is incomplete.
            }
        } elseif (count($raw) < MWDDNS_ALIDNS_PAGE_SIZE) {
            return $matches;  // No TotalCount: a short page is the last page.
        }
    }
    return null;  // Page limit reached before the end of the listing.
}

/** Add a new A or AAAA record. */
function mwddns_alidns_add_record(
    string $akId, string $akSec, string $endpoint,
    string $domain, string $rr, string $type, string $ip, int $ttl
): array {
    return mwddns_alidns_call($akId, $akSec, $endpoint, 'AddDomainRecord', [
        'DomainName' => $domain,
        'RR'         => $rr,
        'Type'       => $type,
        'Value'      => $ip,
        'TTL'        => $ttl,
    ]);
}

/** Update an existing A or AAAA record by RecordId. */
function mwddns_alidns_update_record(
    string $akId, string $akSec, string $endpoint,
    string $recordId, string $rr, string $type, string $ip, int $ttl
): array {
    return mwddns_alidns_call($akId, $akSec, $endpoint, 'UpdateDomainRecord', [
        'RecordId' => $recordId,
        'RR'       => $rr,
        'Type'     => $type,
        'Value'    => $ip,
        'TTL'      => $ttl,
    ]);
}

/** Delete a DNS record by RecordId. */
function mwddns_alidns_delete_record(
    string $akId, string $akSec, string $endpoint,
    string $recordId
): array {
    return mwddns_alidns_call($akId, $akSec, $endpoint, 'DeleteDomainRecord', [
        'RecordId' => $recordId,
    ]);
}
