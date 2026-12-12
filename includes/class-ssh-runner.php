<?php
/**
 * SSH Command Execution Runner (Per-Server Port & Shared Key Support)
 *
 * @package SFLWA_Site_Deployer
 * @version 1.1.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class SFLWA_SD_SSH_Runner {

    /**
     * Path to local private SSH key.
     *
     * @var string
     */
    private string $key_path;

    /**
     * SSH port (e.g. 2233 for MDD, 22 for Liquid Web).
     *
     * @var int
     */
    private int $port;

    /**
     * Constructor.
     *
     * @param string   $key_path Path to SSH private key.
     * @param int|null $port     Optional port override; falls back to global setting.
     */
    public function __construct(string $key_path = '', ?int $port = null) {
        $settings       = SFLWA_SD_Settings::get_settings();
        $this->key_path = $key_path !== '' ? $key_path : (string) ($settings['ssh']['key_path'] ?? '');
        $this->port     = ($port !== null && $port > 0) ? $port : (int) ($settings['ssh']['port'] ?? 22);
    }

    /**
     * Build a runner instance configured for a specific saved server ID.
     *
     * @param string $server_id Server ID from settings.
     * @return self
     */
    public static function for_server(string $server_id): self {
        $server = SFLWA_SD_Settings::get_server($server_id);
        $port   = isset($server['ssh_port']) ? (int) $server['ssh_port'] : null;
        return new self('', $port);
    }

    /**
     * Validate local key file and verify TCP reachability on the target host:port.
     *
     * @param string $host Target hostname or IPv4 address.
     * @return true|\WP_Error
     */
    public function preflight_check(string $host) {
        if ($this->key_path === '' || !file_exists($this->key_path) || !is_readable($this->key_path)) {
            return new \WP_Error(
                'ssh_key_invalid',
                sprintf('SSH private key not found or unreadable at: %s', $this->key_path ?: '(not configured)')
            );
        }

        $host = trim($host);
        if ($host === '') {
            return new \WP_Error('ssh_missing_host', 'Target SSH host/IP is empty.');
        }

        $resolved_ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
        if ($resolved_ip === $host && !filter_var($host, FILTER_VALIDATE_IP)) {
            return new \WP_Error('ssh_dns_unresolved', sprintf('Host "%s" does not resolve via DNS yet.', $host));
        }

        $conn = @fsockopen($resolved_ip, $this->port, $errno, $errstr, 4);
        if (!$conn) {
            return new \WP_Error(
                'ssh_port_closed',
                sprintf('SSH unreachable on %s:%d (%s)', $resolved_ip, $this->port, $errstr ?: 'Connection timed out')
            );
        }

        fclose($conn);
        return true;
    }

    /**
     * Execute one or more sequential commands over SSH and capture full output.
     *
     * @param string            $username      Remote SSH / cPanel username.
     * @param string            $host          Remote hostname or IP.
     * @param array<int,string> $commands      Commands to join with &&.
     * @param int               $timeout       Max execution seconds.
     * @param array<int,string> $extra_secrets Additional runtime secrets to redact from output.
     * @return array<string, mixed>|\WP_Error ['exit_code' => int, 'output' => string, 'target' => string] or WP_Error.
     */
    public function run(string $username, string $host, array $commands, int $timeout = 120, array $extra_secrets = []) {
        $preflight = $this->preflight_check($host);
        if (is_wp_error($preflight)) {
            return $preflight;
        }

        $username = trim($username);
        $host     = trim($host);

        if ($username === '') {
            return new \WP_Error('ssh_missing_user', 'SSH username is required.');
        }

        $clean_cmds = array_values(array_filter(array_map('trim', $commands), static fn($c) => $c !== ''));
        if (empty($clean_cmds)) {
            return new \WP_Error('ssh_empty_commands', 'No remote commands provided.');
        }

        $remote_chain = implode(' && ', $clean_cmds);

        $ssh_cmd = sprintf(
            'ssh -p %d -i %s -o BatchMode=yes -o ConnectTimeout=10 -o IdentitiesOnly=yes -o IdentityAgent=none -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null %s %s 2>&1',
            $this->port,
            escapeshellarg($this->key_path),
            escapeshellarg($username . '@' . $host),
            escapeshellarg($remote_chain)
        );

        $descriptor_spec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($ssh_cmd, $descriptor_spec, $pipes);
        if (!is_resource($process)) {
            return new \WP_Error('ssh_proc_open_failed', 'Failed to initialize local SSH process.');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $output     = '';
        $start_time = time();

        while (true) {
            $status = proc_get_status($process);

            $stdout = stream_get_contents($pipes[1]);
            if ($stdout !== false && $stdout !== '') {
                $output .= $stdout;
            }

            $stderr = stream_get_contents($pipes[2]);
            if ($stderr !== false && $stderr !== '') {
                $output .= $stderr;
            }

            if (!$status['running']) {
                break;
            }

            if ((time() - $start_time) > $timeout) {
                proc_terminate($process, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                return new \WP_Error('ssh_timeout', sprintf('SSH command exceeded %d second timeout.', $timeout));
            }

            usleep(25000);
        }

        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit_code = proc_close($process);

        // Mask sensitive license keys and runtime passwords in returned console logs
        $masked_log = self::mask_secrets($output, $extra_secrets);

        return [
            'exit_code' => $exit_code,
            'output'    => trim($masked_log),
            'target'    => sprintf('%s@%s:%d', $username, $host, $this->port),
        ];
    }

    /**
     * Redact configured license keys and runtime secrets from terminal logs before returning to UI.
     *
     * @param string            $text          Raw console output.
     * @param array<int,string> $extra_secrets Additional runtime secrets to redact.
     * @return string
     */
    private static function mask_secrets(string $text, array $extra_secrets = []): string {
        $settings = SFLWA_SD_Settings::get_settings();
        $secrets  = array_unique(array_filter(array_merge([
            $settings['mainwp']['api_password'] ?? '',
            $settings['mainwp']['elementor_pro_key'] ?? '',
            $settings['mainwp']['astra_addon_key'] ?? '',
            $settings['mainwp']['astra_pro_sites_key'] ?? '',
            $settings['licenses']['elementor_pro_key'] ?? '',
            $settings['licenses']['gravity_forms_key'] ?? '',
            $settings['licenses']['wp_rocket_key'] ?? '',
        ], $extra_secrets)));

        foreach ($secrets as $secret) {
            $secret = (string) $secret;
            if (strlen($secret) > 6) {
                $text = str_replace($secret, substr($secret, 0, 4) . '••••••••', $text);
            }
        }

        return $text;
    }
}