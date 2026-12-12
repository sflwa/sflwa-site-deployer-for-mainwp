<?php
/**
 * MainWP Connector & Post-Clone Cleanup / Go-Live Orchestrator
 *
 * @package SFLWA_Site_Deployer
 * @version 1.2.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class SFLWA_SD_MainWP_Connector {

    private const GO_LIVE_PRO_ZIP_URL = 'https://mainwp.sflwa.net/wp-content/repo/go-live-update-urls-pro-7.1.0.zip';

    /**
     * Fetch all MainWP Clients from local MainWP database tables.
     *
     * @return array<int, object>
     */
    public static function get_clients(): array {
        global $wpdb;
        $table = $wpdb->prefix . 'mainwp_wp_clients';

        $like = $wpdb->esc_like($table);
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $like)) !== $table) {
            return [];
        }

        $rows = $wpdb->get_results("SELECT client_id, name AS client_name FROM {$table} ORDER BY name ASC");
        return is_array($rows) ? $rows : [];
    }

    /**
     * Fetch all MainWP Tags / Groups from local MainWP database tables.
     *
     * @return array<int, object>
     */
    public static function get_groups(): array {
        global $wpdb;
        $table = $wpdb->prefix . 'mainwp_group';

        $like = $wpdb->esc_like($table);
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $like)) !== $table) {
            return [];
        }

        $rows = $wpdb->get_results("SELECT id, name FROM {$table} ORDER BY name ASC");
        return is_array($rows) ? $rows : [];
    }

    /**
     * Remove an existing site entry from MainWP Dashboard tables by matching its domain/URL.
     *
     * @param string $domain_or_url Staging or live domain/URL (e.g. 'cascadesdev.mywp.work').
     * @return array{removed: int, site_ids: array<int, int>}
     */
    public static function remove_site_by_url(string $domain_or_url): array {
        global $wpdb;

        $clean = strtolower(trim($domain_or_url));
        $clean = preg_replace('#^https?://#', '', $clean);
        $clean = rtrim((string) $clean, '/');

        if ($clean === '') {
            return ['removed' => 0, 'site_ids' => []];
        }

        $wp_table = $wpdb->prefix . 'mainwp_wp';
        $like_tbl = $wpdb->esc_like($wp_table);
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $like_tbl)) !== $wp_table) {
            return ['removed' => 0, 'site_ids' => []];
        }

        $like_url = '%' . $wpdb->esc_like($clean) . '%';
        $site_ids = $wpdb->get_col(
            $wpdb->prepare("SELECT id FROM {$wp_table} WHERE url LIKE %s", $like_url)
        );

        if (empty($site_ids)) {
            return ['removed' => 0, 'site_ids' => []];
        }

        $removed_ids = [];
        foreach ($site_ids as $raw_id) {
            $site_id = (int) $raw_id;
            if ($site_id <= 0) {
                continue;
            }

            if (class_exists('\MainWP\Dashboard\MainWP_Manage_Sites_Handler') && method_exists('\MainWP\Dashboard\MainWP_Manage_Sites_Handler', 'remove_website')) {
                \MainWP\Dashboard\MainWP_Manage_Sites_Handler::remove_website($site_id);
            } else {
                $wpdb->delete($wp_table, ['id' => $site_id], ['%d']);
                foreach (['mainwp_wp_sync', 'mainwp_wp_options', 'mainwp_wp_group'] as $sub) {
                    $sub_table = $wpdb->prefix . $sub;
                    $sub_like  = $wpdb->esc_like($sub_table);
                    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $sub_like)) === $sub_table) {
                        $wpdb->delete($sub_table, ['wpid' => $site_id], ['%d']);
                    }
                }
            }

            $removed_ids[] = $site_id;
        }

        return [
            'removed'  => count($removed_ids),
            'site_ids' => $removed_ids,
        ];
    }

    /**
     * Build the `wp sflwa-mainwp register` CLI command with `--group` and `--client` flags from UI checkboxes.
     *
     * @param array<int, int> $client_ids MainWP client IDs.
     * @param array<int, int> $group_ids  MainWP group IDs.
     * @return string
     */
    private static function build_register_command(array $client_ids = [], array $group_ids = []): string {
        $clean_groups  = array_values(array_filter(array_map('intval', $group_ids), static fn($id) => $id > 0));
        $clean_clients = array_values(array_filter(array_map('intval', $client_ids), static fn($id) => $id > 0));

        $parts = ['wp sflwa-mainwp register'];

        if (!empty($clean_groups)) {
            $parts[] = '--group=' . escapeshellarg(implode(',', $clean_groups));
        }

        if (!empty($clean_clients)) {
            $parts[] = '--client=' . escapeshellarg(implode(',', $clean_clients));
        }

        return implode(' ', $parts);
    }

    /**
     * Resolve the auto-register plugin ZIP URL from settings.
     *
     * @param array<string, mixed> $mwp MainWP settings array.
     * @return string
     */
    private static function get_autoregister_zip_url(array $mwp): string {
        $url = trim((string) ($mwp['autoregister_zip_url'] ?? ($mwp['autoreg_zip_url'] ?? '')));
        if ($url === '') {
            $url = 'https://mainwp.sflwa.net/wp-content/repo/sflwa-mainwp-autoregister-main.zip';
        }
        return $url;
    }

    /**
     * Build the remote WP-CLI command list to install and register MainWP Child.
     *
     * @param array<int, int> $client_ids MainWP client IDs.
     * @param array<int, int> $group_ids  MainWP group IDs.
     * @return array{commands: array<int, string>, secrets: array<int, string>}
     */
    public static function build_connect_commands(array $client_ids = [], array $group_ids = []): array {
        $settings = SFLWA_SD_Settings::get_settings();
        $mwp      = $settings['mainwp'] ?? [];
        $zip_url  = self::get_autoregister_zip_url($mwp);

        $commands = [
            'cd public_html',
            'wp plugin install mainwp-child --activate',
            sprintf('wp plugin install %s --activate --force', escapeshellarg($zip_url)),
            self::build_register_command($client_ids, $group_ids),
            'wp plugin deactivate sflwa-mainwp-autoregister || true',
        ];

        return [
            'commands' => $commands,
            'secrets'  => [],
        ];
    }

    /**
     * Build the remote WP-CLI command list for license activations & post-clone cleanup.
     *
     * @param string          $site_name  Optional site title update.
     * @param array<int, int> $client_ids MainWP client IDs.
     * @param array<int, int> $group_ids  MainWP group IDs.
     * @return array{commands: array<int, string>, secrets: array<int, string>}
     */
    public static function build_cleanup_commands(string $site_name = '', array $client_ids = [], array $group_ids = []): array {
        $settings = SFLWA_SD_Settings::get_settings();
        $mwp      = $settings['mainwp'] ?? [];
        $zip_url  = self::get_autoregister_zip_url($mwp);
        $secrets  = [];

        $commands = [
            'cd public_html',
        ];

        if ($site_name !== '') {
            $commands[] = sprintf('wp option update blogname %s', escapeshellarg($site_name));
        }

        $commands[] = 'wp plugin install mainwp-child --activate || true';
        $commands[] = sprintf(
            'if ! wp plugin is-installed sflwa-mainwp-autoregister >/dev/null 2>&1; then wp plugin install %s --activate; else wp plugin activate sflwa-mainwp-autoregister; fi',
            escapeshellarg($zip_url)
        );
        $commands[] = self::build_register_command($client_ids, $group_ids);
        $commands[] = 'wp plugin deactivate sflwa-mainwp-autoregister || true';

        $elementor_key = trim((string) ($mwp['elementor_pro_key'] ?? ''));
        if ($elementor_key !== '') {
            $secrets[]  = $elementor_key;
            $commands[] = sprintf('wp elementor-pro license activate %s || true', escapeshellarg($elementor_key));
        }

        $astra_addon_key = trim((string) ($mwp['astra_addon_key'] ?? ''));
        if ($astra_addon_key !== '') {
            $secrets[]  = $astra_addon_key;
            $commands[] = sprintf(
                'if wp cli has-command "astra-addon license"; then wp astra-addon license activate %s || true; fi',
                escapeshellarg($astra_addon_key)
            );
        }

        $astra_sites_key = trim((string) ($mwp['astra_pro_sites_key'] ?? ''));
        if ($astra_sites_key !== '') {
            $secrets[]  = $astra_sites_key;
            $commands[] = sprintf(
                'if wp cli has-command "astra-sites license"; then wp astra-sites license activate %s || true; fi',
                escapeshellarg($astra_sites_key)
            );
        }

        return [
            'commands' => $commands,
            'secrets'  => $secrets,
        ];
    }

    /**
     * Execute Piece 2A: Connect site to MainWP over SSH.
     *
     * @param array<string, mixed> $params Keys: ssh_user, ssh_host, ssh_port, client_ids, group_ids.
     * @return array<string, mixed>|\WP_Error
     */
    public static function connect_child(array $params) {
        $ssh_user   = trim((string) ($params['ssh_user'] ?? ''));
        $ssh_host   = trim((string) ($params['ssh_host'] ?? ''));
        $ssh_port   = (int) ($params['ssh_port'] ?? 22);
        $client_ids = (array) ($params['client_ids'] ?? []);
        $group_ids  = (array) ($params['group_ids'] ?? []);

        if ($ssh_user === '' || $ssh_host === '') {
            return new \WP_Error('mwp_missing_ssh', 'SSH username and host are required.');
        }

        $built  = self::build_connect_commands($client_ids, $group_ids);
        $runner = new SFLWA_SD_SSH_Runner('', $ssh_port);

        return $runner->run($ssh_user, $ssh_host, $built['commands'], 120, $built['secrets']);
    }

    /**
     * Execute Piece 2B: Post-clone cleanup & license activations over SSH.
     *
     * @param array<string, mixed> $params Keys: ssh_user, ssh_host, ssh_port, site_name, client_ids, group_ids.
     * @return array<string, mixed>|\WP_Error
     */
    public static function post_clone_cleanup(array $params) {
        $ssh_user   = trim((string) ($params['ssh_user'] ?? ''));
        $ssh_host   = trim((string) ($params['ssh_host'] ?? ''));
        $ssh_port   = (int) ($params['ssh_port'] ?? 22);
        $site_name  = trim((string) ($params['site_name'] ?? ''));
        $client_ids = (array) ($params['client_ids'] ?? []);
        $group_ids  = (array) ($params['group_ids'] ?? []);

        if ($ssh_user === '' || $ssh_host === '') {
            return new \WP_Error('mwp_missing_ssh', 'SSH username and host are required.');
        }

        $built  = self::build_cleanup_commands($site_name, $client_ids, $group_ids);
        $runner = new SFLWA_SD_SSH_Runner('', $ssh_port);

        return $runner->run($ssh_user, $ssh_host, $built['commands'], 120, $built['secrets']);
    }

    /**
     * Execute Stage 3 (Go-Live): Remove temp staging site from MainWP, ensure Go Live Update URLs Pro
     * is installed/active, export a pre-golive SQL backup, update staging + scanned DB temp domains
     * (`*.mywp.work` / `*.nxcli.io`) and `http://` -> `https://` via `wp go-live update`,
     * re-register the live URL in MainWP, and activate plugin licenses.
     *
     * @param array<string, mixed> $params Keys: ssh_user, ssh_host, ssh_port, staging_domain, live_domain, site_name, client_ids, group_ids.
     * @return array<string, mixed>|\WP_Error
     */
    public static function go_live_transition(array $params) {
        $ssh_user       = trim((string) ($params['ssh_user'] ?? ''));
        $ssh_host       = trim((string) ($params['ssh_host'] ?? ''));
        $ssh_port       = (int) ($params['ssh_port'] ?? 22);
        $staging_domain = strtolower(trim((string) ($params['staging_domain'] ?? '')));
        $live_domain    = strtolower(trim((string) ($params['live_domain'] ?? '')));
        $site_name      = trim((string) ($params['site_name'] ?? ''));
        $client_ids     = (array) ($params['client_ids'] ?? []);
        $group_ids      = (array) ($params['group_ids'] ?? []);

        $staging_domain = rtrim((string) preg_replace('#^https?://#', '', $staging_domain), '/');
        $live_domain    = rtrim((string) preg_replace('#^https?://#', '', $live_domain), '/');

        if ($ssh_user === '' || $ssh_host === '' || $live_domain === '') {
            return new \WP_Error('golive_missing_params', 'SSH username, target host, and live domain are required for Go-Live.');
        }

        $settings     = SFLWA_SD_Settings::get_settings();
        $staging_root = strtolower(trim((string) ($settings['cloudflare']['staging_domain'] ?? 'mywp.work')));
        if ($staging_root === '') {
            $staging_root = 'mywp.work';
        }

        // 1. Remove old staging & duplicate live record(s) from MainWP Dashboard database
        $removed_count = 0;
        if ($staging_domain !== '') {
            $rem           = self::remove_site_by_url($staging_domain);
            $removed_count = $rem['removed'];
        }
        $rem_live       = self::remove_site_by_url($live_domain);
        $removed_count += $rem_live['removed'];

        // 2. Ensure Go Live Update URLs (free + Pro 7.1.0) are installed/active, back up DB, and run `wp go-live update`
        $live_https    = 'https://' . $live_domain;
        $live_http     = 'http://' . $live_domain;
        $escaped_root  = preg_quote($staging_root, '/');
        $regex_pattern = '[a-z0-9-]+\\.(' . $escaped_root . '|nxcli\\.io)';

        $commands = [
            'cd public_html',
            'if ! wp core is-installed >/dev/null 2>&1; then echo "ERROR: No WordPress installation found in $(pwd)." && exit 1; fi',
            'if ! wp plugin is-installed go-live-update-urls >/dev/null 2>&1; then wp plugin install go-live-update-urls --activate --quiet; elif ! wp plugin is-active go-live-update-urls >/dev/null 2>&1; then wp plugin activate go-live-update-urls --quiet; fi',
            sprintf(
                'if ! wp plugin is-installed go-live-update-urls-pro >/dev/null 2>&1; then wp plugin install %s --activate --force --quiet; elif ! wp plugin is-active go-live-update-urls-pro >/dev/null 2>&1; then wp plugin activate go-live-update-urls-pro --quiet; fi',
                escapeshellarg(self::GO_LIVE_PRO_ZIP_URL)
            ),
            'if ! wp help go-live >/dev/null 2>&1; then echo "ERROR: wp go-live command is still not available." && exit 1; fi',
            'BACKUP_FILE="pre-golive-$(date +%Y%m%d-%H%M%S).sql" && wp db export "$BACKUP_FILE" --quiet && echo "Database backed up to: $(pwd)/$BACKUP_FILE"',
        ];

        // Explicitly replace the UI-specified staging domain first
        if ($staging_domain !== '' && $staging_domain !== $live_domain) {
            $commands[] = sprintf(
                'wp go-live update %s %s && wp go-live update %s %s',
                escapeshellarg('http://' . $staging_domain),
                escapeshellarg($live_https),
                escapeshellarg('https://' . $staging_domain),
                escapeshellarg($live_https)
            );
        }

        // Also scan DB export for any remaining *.mywp.work or *.nxcli.io domains (matching /usr/local/bin/sflwa-updatedomain)
        $commands[] = sprintf(
            'TEMP_DOMAINS=$(wp db export - 2>/dev/null | grep -oiE %s | tr "[:upper:]" "[:lower:]" | sort -u); ' .
            'for t in $TEMP_DOMAINS; do ' .
                'if [ "$t" != %s ]; then ' .
                    'echo "Updating detected temp domain $t -> %s" && ' .
                    'wp go-live update "http://$t" %s && ' .
                    'wp go-live update "https://$t" %s; ' .
                'fi; ' .
            'done',
            escapeshellarg($regex_pattern),
            escapeshellarg($live_domain),
            $live_https,
            escapeshellarg($live_https),
            escapeshellarg($live_https)
        );

        // Enforce https:// on the live domain
        $commands[] = sprintf(
            'wp go-live update %s %s',
            escapeshellarg($live_http),
            escapeshellarg($live_https)
        );

        $commands[] = 'wp cache flush --quiet || true';
        $commands[] = 'wp rewrite flush --quiet || true';

        // 3. Re-register live URL in MainWP with `--group` & `--client` and activate plugin licenses
        $cleanup      = self::build_cleanup_commands($site_name, $client_ids, $group_ids);
        $cleanup_cmds = array_filter($cleanup['commands'], static fn($c) => $c !== 'cd public_html');
        $commands     = array_merge($commands, $cleanup_cmds);

        $runner = new SFLWA_SD_SSH_Runner('', $ssh_port);
        $res    = $runner->run($ssh_user, $ssh_host, $commands, 180, $cleanup['secrets']);

        if (is_wp_error($res)) {
            return $res;
        }

        $res['removed_mainwp_sites'] = $removed_count;
        return $res;
    }
}