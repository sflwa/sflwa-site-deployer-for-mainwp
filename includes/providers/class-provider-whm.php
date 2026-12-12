<?php
/**
 * WHM / cPanel Hosting Provider (WHM API 1 on Port 2087 + WP Toolkit CLI over SSH)
 *
 * @package SFLWA_Site_Deployer
 * @version 1.3.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class SFLWA_SD_Provider_WHM implements SFLWA_SD_Hosting_Provider_Interface {

    /**
     * Server configuration array from SFLWA_SD_Settings.
     *
     * @var array<string, mixed>
     */
    private array $server;

    /**
     * Constructor.
     *
     * @param array<string, mixed> $server Server configuration.
     */
    public function __construct(array $server) {
        $this->server = $server;
    }

    /**
     * Execute a WHM API 1 request.
     *
     * @param string               $endpoint WHM function name (e.g. 'listpkgs', 'createacct').
     * @param array<string, mixed> $query    Query parameters.
     * @param int                  $timeout  Request timeout in seconds.
     * @return array<string, mixed>|\WP_Error Decoded JSON response or WP_Error.
     */
    private function request(string $endpoint, array $query = [], int $timeout = 30) {
        if (empty($this->server['host']) || empty($this->server['api_token'])) {
            return new \WP_Error('whm_missing_config', 'WHM host or API token is missing.');
        }

        $query['api.version'] = 1;

        $base_url = sprintf(
            'https://%s:%d/json-api/%s',
            $this->server['host'],
            (int) ($this->server['port'] ?? 2087),
            ltrim($endpoint, '/')
        );

        $url = add_query_arg($query, $base_url);

        $response = wp_remote_get($url, [
            'timeout'   => $timeout,
            'sslverify' => false,
            'headers'   => [
                'Authorization' => 'whm ' . ($this->server['username'] ?? 'root') . ':' . $this->server['api_token'],
            ],
        ]);

        if (is_wp_error($response)) {
            return new \WP_Error('whm_http_error', 'WHM HTTP Error: ' . $response->get_error_message());
        }

        $code = wp_remote_retrieve_response_code($response);
        $raw  = wp_remote_retrieve_body($response);
        $data = json_decode($raw, true);

        if (!is_array($data)) {
            return new \WP_Error('whm_invalid_json', sprintf('Invalid JSON from WHM (HTTP %d).', $code));
        }

        if ($code !== 200) {
            return new \WP_Error('whm_http_status', sprintf('WHM returned HTTP %d.', $code), $data);
        }

        // Format A: Standard WHM API 1 metadata wrapper
        if (isset($data['metadata']['result'])) {
            if ((int) $data['metadata']['result'] !== 1) {
                $reason = $data['metadata']['reason'] ?? 'WHM metadata result returned 0.';
                return new \WP_Error('whm_api_error', $reason, $data);
            }
            return $data;
        }

        // Format B: Legacy/Account WHM response wrapper (createacct returns result[0].status)
        if (isset($data['result'][0]['status'])) {
            if ((int) $data['result'][0]['status'] !== 1) {
                $reason = $data['result'][0]['statusmsg'] ?? 'WHM result[0] status returned 0.';
                return new \WP_Error('whm_api_error', $reason, $data);
            }
            return $data;
        }

        // Format C: cPanel UAPI proxy wrapper
        if (isset($data['result']['status'])) {
            if ((int) $data['result']['status'] !== 1) {
                $errors = $data['result']['errors'] ?? ['cPanel UAPI returned status 0.'];
                return new \WP_Error('whm_uapi_error', implode('; ', (array) $errors), $data);
            }
            return $data;
        }

        // Format D: Top-level error field
        if (!empty($data['error'])) {
            return new \WP_Error('whm_api_error', (string) $data['error'], $data);
        }

        return new \WP_Error('whm_unknown_response', 'Unrecognized WHM API response structure: ' . substr($raw, 0, 300), $data);
    }

    /**
     * Verify WHM API credentials & list package count.
     *
     * @return string|\WP_Error
     */
    public function test_connection() {
        $packages = $this->get_packages();
        if (is_wp_error($packages)) {
            return $packages;
        }

        return sprintf(
            'Connected to %s! Found %d WHM package(s).',
            $this->server['host'],
            count($packages)
        );
    }

    /**
     * Fetch all available WHM packages (including reseller-owned packages).
     *
     * @return array<int, array<string, string>>|\WP_Error
     */
    public function get_packages() {
        $data = $this->request('listpkgs', ['want' => 'all'], 20);
        if (is_wp_error($data)) {
            return $data;
        }

        $raw_pkgs = $data['data']['pkg'] ?? [];
        if (!is_array($raw_pkgs)) {
            return [];
        }

        $packages = [];
        foreach ($raw_pkgs as $pkg) {
            $name = (string) ($pkg['name'] ?? '');
            if ($name === '' || str_starts_with($name, 'extensions')) {
                continue;
            }

            $owner = (string) ($pkg['owner'] ?? 'root');
            $full_name = ($owner !== '' && $owner !== 'root' && !str_starts_with($name, $owner . '_'))
                ? $owner . '_' . $name
                : $name;

            $quota = isset($pkg['QUOTA']) && $pkg['QUOTA'] !== 'unlimited'
                ? $pkg['QUOTA'] . 'MB'
                : 'Unlimited Disk';

            $packages[] = [
                'name'  => $full_name,
                'label' => sprintf('%s (%s)', $full_name, $quota),
            ];
        }

        return $packages;
    }

    /**
     * Fetch existing cPanel accounts on this WHM server via listaccts.
     *
     * @return array<int, array<string, string>>|\WP_Error
     */
    public function get_accounts() {
        $data = $this->request('listaccts', [
            'api.columns.enable' => 1,
            'api.columns.a'      => 'user',
            'api.columns.b'      => 'domain',
            'api.columns.c'      => 'plan',
            'api.columns.d'      => 'suspended',
            'api.sort.enable'    => 1,
            'api.sort.a.field'   => 'user',
        ], 25);

        if (is_wp_error($data)) {
            return $data;
        }

        $raw_accts = $data['data']['acct'] ?? [];
        if (!is_array($raw_accts)) {
            return [];
        }

        $accounts = [];
        foreach ($raw_accts as $acct) {
            $user   = (string) ($acct['user'] ?? '');
            $domain = (string) ($acct['domain'] ?? '');
            if ($user === '') {
                continue;
            }

            $suspended = !empty($acct['suspended']) ? ' [SUSPENDED]' : '';
            $accounts[] = [
                'user'   => $user,
                'domain' => $domain,
                'plan'   => (string) ($acct['plan'] ?? ''),
                'label'  => sprintf('%s (%s)%s', $user, $domain, $suspended),
            ];
        }

        return $accounts;
    }

    /**
     * Fetch all domains (main + parked/addon) belonging to a cPanel account via get_domain_info.
     *
     * @param string $username cPanel username.
     * @return array<int, string>
     */
    public function get_user_domains(string $username): array {
        $data = $this->request('get_domain_info', [], 20);
        if (is_wp_error($data)) {
            return [];
        }

        $domains = [];
        $list    = $data['data']['domains'] ?? [];
        if (is_array($list)) {
            foreach ($list as $entry) {
                if (($entry['user'] ?? '') === $username && !empty($entry['domain'])) {
                    $domains[] = strtolower((string) $entry['domain']);
                }
            }
        }

        return $domains;
    }

    /**
     * Look up the exact IPv4 address assigned to a cPanel account via accountsummary.
     *
     * @param string $username cPanel username.
     * @return string IPv4 address or empty string if unavailable.
     */
    public function get_account_ip(string $username): string {
        $data = $this->request('accountsummary', ['user' => strtolower(trim($username))], 15);
        if (is_wp_error($data)) {
            return '';
        }

        return trim((string) ($data['data']['acct'][0]['ip'] ?? ''));
    }

    /**
     * Create a new cPanel account using the live domain.
     *
     * @param array<string, mixed> $params Keys: domain, username, password, plan, contactemail.
     * @return array<string, mixed>|\WP_Error
     */
    public function provision_account(array $params) {
        $domain   = strtolower(trim((string) ($params['domain'] ?? '')));
        $username = strtolower(trim((string) ($params['username'] ?? '')));
        $password = (string) ($params['password'] ?? wp_generate_password(20, true, true));
        $plan     = trim((string) ($params['plan'] ?? ''));
        $email    = sanitize_email((string) ($params['contactemail'] ?? get_option('admin_email')));

        if ($domain === '' || $username === '') {
            return new \WP_Error('whm_missing_params', 'Domain and cPanel username are required.');
        }

        $query = [
            'username'     => $username,
            'domain'       => $domain,
            'password'     => $password,
            'contactemail' => $email,
            'plan'         => ($plan !== '') ? $plan : 'default',
            'hasshell'     => 1,
            'dkim'         => 1,
            'spf'          => 1,
            'savepkg'      => 0,
        ];

        $data = $this->request('createacct', $query, 90);
        if (is_wp_error($data)) {
            return $data;
        }

        $created_ip = trim((string) (
            $data['data']['ip']
            ?? ($data['result'][0]['options']['ip'] ?? '')
        ));

        if ($created_ip === '' || !filter_var($created_ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $created_ip = $this->get_account_ip($username);
        }

        if ($created_ip === '') {
            $created_ip = (string) ($this->server['ip'] ?? '');
        }

        $raw_output = $data['metadata']['output']['raw']
            ?? ($data['result'][0]['rawout'] ?? '');

        return [
            'username' => $username,
            'domain'   => $domain,
            'password' => $password,
            'ip'       => $created_ip,
            'raw'      => $raw_output,
        ];
    }

    /**
     * Park the staging domain (e.g. clientxyz.mywp.work) onto public_html.
     *
     * @param string $username       cPanel username.
     * @param string $staging_domain Staging FQDN.
     * @param string $primary_domain Primary live domain.
     * @return bool|\WP_Error
     */
    public function park_domain(string $username, string $staging_domain, string $primary_domain) {
        $data = $this->request('create_parked_domain_for_user', [
            'username'         => $username,
            'domain'           => strtolower(trim($staging_domain)),
            'web_vhost_domain' => strtolower(trim($primary_domain)),
        ], 45);

        if (is_wp_error($data)) {
            return $data;
        }

        return true;
    }

    /**
     * Install WordPress via cPanel WP Toolkit CLI (`wp-toolkit --install`) over SSH as root.
     *
     * @param string               $username cPanel username.
     * @param array<string, mixed> $wp_args  Keys: domain, site_title, admin_user, admin_pass, admin_email.
     * @return array<string, mixed>|\WP_Error
     */
    public function install_wordpress_via_uapi_and_wpcli(string $username, array $wp_args) {
        $username = strtolower(trim($username));
        $suffix   = strtolower(wp_generate_password(5, false, false));

        // Full cPanel username_ prefix; MariaDB caps usernames at 32 chars and DB names at 64 chars
        $db_name = substr($username . '_wp' . $suffix, 0, 64);
        $db_user = substr($username . '_u' . $suffix, 0, 32);
        $db_pass = wp_generate_password(20, false, false);

        $domain      = strtolower(trim((string) ($wp_args['domain'] ?? '')));
        $site_title  = (string) ($wp_args['site_title'] ?? $domain);
        $admin_user  = (string) ($wp_args['admin_user'] ?? 'sflwa_admin');
        $admin_pass  = (string) ($wp_args['admin_pass'] ?? wp_generate_password(20, true, true));
        $admin_email = (string) ($wp_args['admin_email'] ?? get_option('admin_email'));
        $ssh_port    = (int) ($this->server['ssh_port'] ?? 22);
        $ssh_host    = (string) ($this->server['host'] ?? '');
        $ssh_root    = trim((string) ($this->server['username'] ?? 'root')) ?: 'root';

        $install_cmd = sprintf(
            'ADMIN_PASSWORD=%s DB_PASSWORD=%s wp-toolkit --install ' .
            '-domain-name %s ' .
            '-protocol https ' .
            '-site-title %s ' .
            '-username %s ' .
            '-admin-email %s ' .
            '-db-name %s ' .
            '-db-user %s ' .
            '-table-prefix wp_ ' .
            '-language en_US ' .
            '-auto-updates true ' .
            '-show-progress no',
            escapeshellarg($admin_pass),
            escapeshellarg($db_pass),
            escapeshellarg($domain),
            escapeshellarg($site_title),
            escapeshellarg($admin_user),
            escapeshellarg($admin_email),
            escapeshellarg($db_name),
            escapeshellarg($db_user)
        );

        $runner  = new SFLWA_SD_SSH_Runner('', $ssh_port);
        $ssh_res = $runner->run(
            $ssh_root,
            $ssh_host,
            [$install_cmd],
            180,
            [$admin_pass, $db_pass]
        );

        if (is_wp_error($ssh_res)) {
            return $ssh_res;
        }

        if ((int) $ssh_res['exit_code'] !== 0) {
            return new \WP_Error(
                'wpt_cli_install_error',
                sprintf('wp-toolkit --install exited with code %d: %s', $ssh_res['exit_code'], $ssh_res['output'])
            );
        }

        return [
            'db_name'    => $db_name,
            'db_user'    => $db_user,
            'ssh_output' => $ssh_res['output'],
        ];
    }
}