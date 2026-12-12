<?php
/**
 * Cloudflare v4 DNS API Client (Staging Subdomain Management)
 *
 * @package SFLWA_Site_Deployer
 * @version 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class SFLWA_SD_Cloudflare_API {

    private const API_BASE = 'https://api.cloudflare.com/client/v4';

    /**
     * Scoped Cloudflare API Token (Zone:Read, DNS:Edit).
     *
     * @var string
     */
    private string $api_token;

    /**
     * Cloudflare Zone ID for the staging root domain (e.g. mywp.work).
     *
     * @var string
     */
    private string $zone_id;

    /**
     * Constructor.
     *
     * @param string $api_token Cloudflare API Token.
     * @param string $zone_id   Cloudflare Zone ID.
     */
    public function __construct(string $api_token, string $zone_id) {
        $this->api_token = trim($api_token);
        $this->zone_id   = trim($zone_id);
    }

    /**
     * Instantiate directly from saved plugin settings.
     *
     * @return self|\WP_Error
     */
    public static function from_settings() {
        $settings = SFLWA_SD_Settings::get_settings();
        $cf       = $settings['cloudflare'] ?? [];

        if (empty($cf['api_token']) || empty($cf['zone_id'])) {
            return new \WP_Error('cf_missing_config', 'Cloudflare API Token or Zone ID is not configured in Settings.');
        }

        return new self((string) $cf['api_token'], (string) $cf['zone_id']);
    }

    /**
     * Execute an HTTP request against the Cloudflare v4 API.
     *
     * @param string               $method   HTTP method (GET, POST, PUT, PATCH, DELETE).
     * @param string               $endpoint Relative path under /client/v4 (e.g. '/zones/{id}/dns_records').
     * @param array<string, mixed> $body     Optional JSON payload for write requests.
     * @return array<string, mixed>|\WP_Error Decoded response body or WP_Error.
     */
    private function request(string $method, string $endpoint, array $body = []) {
        if ($this->api_token === '' || $this->zone_id === '') {
            return new \WP_Error('cf_missing_credentials', 'Cloudflare API credentials are missing.');
        }

        $url  = self::API_BASE . '/' . ltrim($endpoint, '/');
        $args = [
            'method'  => strtoupper($method),
            'timeout' => 20,
            'headers' => [
                'Authorization' => 'Bearer ' . $this->api_token,
                'Content-Type'  => 'application/json',
            ],
        ];

        if (!empty($body) && in_array($args['method'], ['POST', 'PUT', 'PATCH'], true)) {
            $args['body'] = wp_json_encode($body);
        }

        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) {
            return new \WP_Error('cf_http_error', 'Cloudflare HTTP Error: ' . $response->get_error_message());
        }

        $code = wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);

        if (!is_array($data)) {
            return new \WP_Error('cf_invalid_json', sprintf('Invalid JSON from Cloudflare (HTTP %d).', $code));
        }

        if (empty($data['success'])) {
            $messages = [];
            if (!empty($data['errors']) && is_array($data['errors'])) {
                foreach ($data['errors'] as $err) {
                    $messages[] = ($err['message'] ?? 'Unknown Cloudflare error')
                        . (isset($err['code']) ? ' [Code ' . $err['code'] . ']' : '');
                }
            }
            $error_msg = !empty($messages) ? implode('; ', $messages) : ('Cloudflare API failed (HTTP ' . $code . ')');
            return new \WP_Error('cf_api_error', $error_msg, $data);
        }

        return $data;
    }

    /**
     * Verify API token and Zone ID access.
     *
     * @return string|\WP_Error Success summary message or WP_Error.
     */
    public function test_connection() {
        $data = $this->request('GET', 'zones/' . rawurlencode($this->zone_id));
        if (is_wp_error($data)) {
            return $data;
        }

        $zone_name = $data['result']['name'] ?? $this->zone_id;
        $status    = $data['result']['status'] ?? 'unknown';

        return sprintf('Cloudflare Connected! Zone: %s (Status: %s)', $zone_name, $status);
    }

    /**
     * Find an existing A record by exact FQDN.
     *
     * @param string $fqdn Full subdomain (e.g. clientxyz.mywp.work).
     * @return array<string, mixed>|null|\WP_Error Existing record array, null if not found, or WP_Error.
     */
    public function find_a_record(string $fqdn) {
        $endpoint = sprintf(
            'zones/%s/dns_records?type=A&name=%s',
            rawurlencode($this->zone_id),
            rawurlencode(strtolower(trim($fqdn)))
        );

        $data = $this->request('GET', $endpoint);
        if (is_wp_error($data)) {
            return $data;
        }

        $records = $data['result'] ?? [];
        if (is_array($records) && !empty($records[0])) {
            return $records[0];
        }

        return null;
    }

    /**
     * Create or update a staging A record in Cloudflare.
     *
     * @param string $fqdn      Full staging subdomain (e.g. clientxyz.mywp.work).
     * @param string $target_ip Destination server IPv4 address.
     * @param bool   $proxied   Whether to proxy traffic through Cloudflare (orange cloud).
     * @return array<string, mixed>|\WP_Error Record details ['action' => 'created'|'updated', 'id' => ..., 'name' => ..., 'ip' => ..., 'proxied' => ...] or WP_Error.
     */
    public function upsert_a_record(string $fqdn, string $target_ip, bool $proxied = true) {
        $fqdn      = strtolower(trim($fqdn));
        $target_ip = trim($target_ip);

        if ($fqdn === '' || !filter_var($target_ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return new \WP_Error('cf_invalid_params', 'Valid FQDN and IPv4 address are required for DNS record creation.');
        }

        $existing = $this->find_a_record($fqdn);
        if (is_wp_error($existing)) {
            return $existing;
        }

        $payload = [
            'type'    => 'A',
            'name'    => $fqdn,
            'content' => $target_ip,
            'ttl'     => 1, // Automatic TTL
            'proxied' => $proxied,
            'comment' => 'Managed by SFLWA Site Deployer',
        ];

        if ($existing !== null && !empty($existing['id'])) {
            $endpoint = sprintf(
                'zones/%s/dns_records/%s',
                rawurlencode($this->zone_id),
                rawurlencode((string) $existing['id'])
            );
            $res = $this->request('PUT', $endpoint, $payload);
            if (is_wp_error($res)) {
                return $res;
            }

            return [
                'action'  => 'updated',
                'id'      => $res['result']['id'] ?? $existing['id'],
                'name'    => $fqdn,
                'ip'      => $target_ip,
                'proxied' => $proxied,
            ];
        }

        $endpoint = sprintf('zones/%s/dns_records', rawurlencode($this->zone_id));
        $res      = $this->request('POST', $endpoint, $payload);
        if (is_wp_error($res)) {
            return $res;
        }

        return [
            'action'  => 'created',
            'id'      => $res['result']['id'] ?? '',
            'name'    => $fqdn,
            'ip'      => $target_ip,
            'proxied' => $proxied,
        ];
    }

    /**
     * Delete a staging A record by FQDN.
     *
     * @param string $fqdn Full staging subdomain (e.g. clientxyz.mywp.work).
     * @return bool|\WP_Error True if deleted (or didn't exist), or WP_Error.
     */
    public function delete_a_record(string $fqdn) {
        $existing = $this->find_a_record($fqdn);
        if (is_wp_error($existing)) {
            return $existing;
        }

        if ($existing === null || empty($existing['id'])) {
            return true;
        }

        $endpoint = sprintf(
            'zones/%s/dns_records/%s',
            rawurlencode($this->zone_id),
            rawurlencode((string) $existing['id'])
        );

        $res = $this->request('DELETE', $endpoint);
        if (is_wp_error($res)) {
            return $res;
        }

        return true;
    }
}