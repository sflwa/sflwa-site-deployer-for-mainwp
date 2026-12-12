<?php
/**
 * Admin Deployment UI & Step-by-Step AJAX Orchestration
 *
 * @package SFLWA_Site_Deployer
 * @version 1.3.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class SFLWA_SD_Admin_UI {

    /**
     * Register AJAX endpoints for dynamic UI and step-by-step execution.
     */
    public static function init(): void {
        add_action('wp_ajax_sflwa_sd_get_packages', [__CLASS__, 'ajax_get_packages']);
        add_action('wp_ajax_sflwa_sd_get_user_domains', [__CLASS__, 'ajax_get_user_domains']);
        add_action('wp_ajax_sflwa_sd_step_provision', [__CLASS__, 'ajax_step_provision']);
        add_action('wp_ajax_sflwa_sd_step_dns_and_park', [__CLASS__, 'ajax_step_dns_and_park']);
        add_action('wp_ajax_sflwa_sd_step_install_wp', [__CLASS__, 'ajax_step_install_wp']);
        add_action('wp_ajax_sflwa_sd_step_mainwp_connect', [__CLASS__, 'ajax_step_mainwp_connect']);
        add_action('wp_ajax_sflwa_sd_step_cleanup', [__CLASS__, 'ajax_step_cleanup']);
        add_action('wp_ajax_sflwa_sd_step_golive', [__CLASS__, 'ajax_step_golive']);
    }

    /**
     * Validate AJAX nonce and manage_options capability.
     */
    private static function verify_ajax_request(): void {
        check_ajax_referer('sflwa_sd_ajax_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied.']);
        }
    }

    /**
     * AJAX: Fetch hosting packages, existing cPanel accounts, and connection metadata for a selected server.
     */
    public static function ajax_get_packages(): void {
        self::verify_ajax_request();

        $server_id = sanitize_key($_POST['server_id'] ?? '');
        $server    = SFLWA_SD_Settings::get_server($server_id);

        if (!$server) {
            wp_send_json_error(['message' => 'Selected server not found in settings.']);
        }

        $provider = new SFLWA_SD_Provider_WHM($server);
        $packages = $provider->get_packages();

        if (is_wp_error($packages)) {
            wp_send_json_error(['message' => $packages->get_error_message()]);
        }

        $accounts = $provider->get_accounts();
        if (is_wp_error($accounts)) {
            $accounts = [];
        }

        wp_send_json_success([
            'packages' => $packages,
            'accounts' => $accounts,
            'ssh_port' => (int) ($server['ssh_port'] ?? 22),
            'host'     => (string) ($server['host'] ?? ''),
            'ip'       => (string) ($server['ip'] ?? ''),
        ]);
    }

    /**
     * AJAX: Fetch all domains (primary + parked/addon) for a specific cPanel account.
     */
    public static function ajax_get_user_domains(): void {
        self::verify_ajax_request();

        $server_id = sanitize_key($_POST['server_id'] ?? '');
        $cp_user   = strtolower(sanitize_user($_POST['cp_user'] ?? '', true));
        $server    = SFLWA_SD_Settings::get_server($server_id);

        if (!$server || $cp_user === '') {
            wp_send_json_error(['message' => 'Server and cPanel username are required.']);
        }

        $provider = new SFLWA_SD_Provider_WHM($server);
        $domains  = $provider->get_user_domains($cp_user);

        wp_send_json_success([
            'domains' => $domains,
        ]);
    }

    /**
     * AJAX Stage 1A: Provision hosting account with primary/live domain.
     */
    public static function ajax_step_provision(): void {
        self::verify_ajax_request();

        $server_id   = sanitize_key($_POST['server_id'] ?? '');
        $live_domain = strtolower(sanitize_text_field($_POST['live_domain'] ?? ''));
        $cp_user     = strtolower(sanitize_user($_POST['cp_user'] ?? '', true));
        $plan        = sanitize_text_field($_POST['plan'] ?? '');
        $password    = (string) ($_POST['cp_pass'] ?? '');

        if ($password === '') {
            $password = wp_generate_password(20, true, true);
        }

        $server = SFLWA_SD_Settings::get_server($server_id);
        if (!$server) {
            wp_send_json_error(['message' => 'Invalid server selected.']);
        }

        if ($live_domain === '' || $cp_user === '') {
            wp_send_json_error(['message' => 'Live domain and cPanel username are required.']);
        }

        $provider = new SFLWA_SD_Provider_WHM($server);
        $result   = $provider->provision_account([
            'domain'   => $live_domain,
            'username' => $cp_user,
            'password' => $password,
            'plan'     => $plan,
        ]);

        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }

        $assigned_ip = $result['ip'] ?: $server['ip'];

        wp_send_json_success([
            'message'  => sprintf('cPanel account "%s" created for %s on %s (IP: %s).', $cp_user, $live_domain, $server['label'], $assigned_ip),
            'username' => $cp_user,
            'password' => $password,
            'ip'       => $assigned_ip,
            'host'     => $server['host'],
            'ssh_port' => (int) ($server['ssh_port'] ?? 22),
        ]);
    }

    /**
     * AJAX Stage 1B: Create/update Cloudflare staging A record and park domain onto public_html.
     */
    public static function ajax_step_dns_and_park(): void {
        self::verify_ajax_request();

        $server_id    = sanitize_key($_POST['server_id'] ?? '');
        $live_domain  = strtolower(sanitize_text_field($_POST['live_domain'] ?? ''));
        $staging_slug = strtolower(sanitize_title($_POST['staging_slug'] ?? ''));
        $cp_user      = strtolower(sanitize_user($_POST['cp_user'] ?? '', true));
        $assigned_ip  = trim(sanitize_text_field($_POST['assigned_ip'] ?? ''));

        $server   = SFLWA_SD_Settings::get_server($server_id);
        $settings = SFLWA_SD_Settings::get_settings();

        if (!$server) {
            wp_send_json_error(['message' => 'Invalid server selected.']);
        }

        $provider    = new SFLWA_SD_Provider_WHM($server);
        $root_domain = trim((string) ($settings['cloudflare']['staging_domain'] ?? 'mywp.work'));
        $proxied     = !empty($settings['cloudflare']['proxied']);

        if ($assigned_ip === '' || !filter_var($assigned_ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $assigned_ip = $provider->get_account_ip($cp_user);
        }
        $target_ip = $assigned_ip !== '' ? $assigned_ip : trim((string) ($server['ip'] ?? ''));

        if ($staging_slug === '' || $root_domain === '') {
            wp_send_json_error(['message' => 'Staging subdomain slug and root domain are required.']);
        }

        $staging_fqdn = $staging_slug . '.' . $root_domain;

        // 1. Upsert Cloudflare A record
        $cf = SFLWA_SD_Cloudflare_API::from_settings();
        if (is_wp_error($cf)) {
            wp_send_json_error(['message' => $cf->get_error_message()]);
        }

        $dns_res = $cf->upsert_a_record($staging_fqdn, $target_ip, $proxied);
        if (is_wp_error($dns_res)) {
            wp_send_json_error(['message' => 'Cloudflare DNS Error: ' . $dns_res->get_error_message()]);
        }

        // 2. Park staging domain onto cPanel account's public_html
        $park_res = $provider->park_domain($cp_user, $staging_fqdn, $live_domain);
        if (is_wp_error($park_res)) {
            wp_send_json_error([
                'message' => sprintf(
                    'Cloudflare A record %s (%s -> %s), but WHM Park Domain failed: %s',
                    $dns_res['action'],
                    $staging_fqdn,
                    $target_ip,
                    $park_res->get_error_message()
                ),
            ]);
        }

        wp_send_json_success([
            'message'      => sprintf(
                'Cloudflare A record %s (%s -> %s, proxied: %s) & parked onto %s/public_html.',
                $dns_res['action'],
                $staging_fqdn,
                $target_ip,
                $proxied ? 'yes' : 'no',
                $cp_user
            ),
            'staging_fqdn' => $staging_fqdn,
            'host'         => $server['host'],
            'ssh_port'     => (int) ($server['ssh_port'] ?? 22),
        ]);
    }

    /**
     * AJAX Stage 2: Install WordPress via WP Toolkit CLI (`wp-toolkit --install`).
     */
    public static function ajax_step_install_wp(): void {
        self::verify_ajax_request();

        $server_id    = sanitize_key($_POST['server_id'] ?? '');
        $cp_user      = strtolower(sanitize_user($_POST['cp_user'] ?? '', true));
        $staging_slug = strtolower(sanitize_title($_POST['staging_slug'] ?? ''));
        $staging_fqdn = strtolower(sanitize_text_field($_POST['staging_fqdn'] ?? ''));
        $site_name    = sanitize_text_field($_POST['site_name'] ?? '');
        $wp_admin     = sanitize_user($_POST['wp_admin_user'] ?? 'sflwa_admin', true);
        $wp_pass      = trim((string) ($_POST['wp_admin_pass'] ?? ''));
        $wp_email     = sanitize_email($_POST['wp_admin_email'] ?? get_option('admin_email'));

        if ($wp_pass === '') {
            $wp_pass = wp_generate_password(20, true, true);
        }

        $server   = SFLWA_SD_Settings::get_server($server_id);
        $settings = SFLWA_SD_Settings::get_settings();
        if (!$server) {
            wp_send_json_error(['message' => 'Invalid server selected.']);
        }

        if ($staging_fqdn === '' && $staging_slug !== '') {
            $root_domain  = trim((string) ($settings['cloudflare']['staging_domain'] ?? 'mywp.work'));
            $staging_fqdn = $staging_slug . '.' . $root_domain;
        }

        if ($cp_user === '' || $staging_fqdn === '') {
            wp_send_json_error(['message' => 'cPanel username and staging subdomain are required for WordPress install.']);
        }

        $provider = new SFLWA_SD_Provider_WHM($server);
        $res      = $provider->install_wordpress_via_uapi_and_wpcli($cp_user, [
            'domain'      => $staging_fqdn,
            'site_title'  => $site_name !== '' ? $site_name : $staging_fqdn,
            'admin_user'  => $wp_admin ?: 'sflwa_admin',
            'admin_pass'  => $wp_pass,
            'admin_email' => $wp_email ?: get_option('admin_email'),
        ]);

        if (is_wp_error($res)) {
            wp_send_json_error(['message' => 'WP Toolkit Install Error: ' . $res->get_error_message()]);
        }

        wp_send_json_success([
            'message'      => sprintf(
                'WordPress installed via WP Toolkit at https://%s (DB: %s, Admin: %s).',
                $staging_fqdn,
                $res['db_name'],
                $wp_admin
            ),
            'wp_admin'     => $wp_admin,
            'wp_pass'      => $wp_pass,
            'stagingUrl'   => 'https://' . $staging_fqdn,
            'staging_fqdn' => $staging_fqdn,
            'host'         => $server['host'],
            'ssh_port'     => (int) ($server['ssh_port'] ?? 22),
        ]);
    }

    /**
     * AJAX: Connect site to MainWP via SSH + WP-CLI.
     */
    public static function ajax_step_mainwp_connect(): void {
        self::verify_ajax_request();

        $ssh_user   = sanitize_text_field($_POST['ssh_user'] ?? '');
        $ssh_host   = sanitize_text_field($_POST['ssh_host'] ?? '');
        $ssh_port   = absint($_POST['ssh_port'] ?? 22) ?: 22;
        $client_ids = isset($_POST['client_ids']) && is_array($_POST['client_ids']) ? array_map('intval', $_POST['client_ids']) : [];
        $group_ids  = isset($_POST['group_ids']) && is_array($_POST['group_ids']) ? array_map('intval', $_POST['group_ids']) : [];

        $res = SFLWA_SD_MainWP_Connector::connect_child([
            'ssh_user'   => $ssh_user,
            'ssh_host'   => $ssh_host,
            'ssh_port'   => $ssh_port,
            'client_ids' => $client_ids,
            'group_ids'  => $group_ids,
        ]);

        if (is_wp_error($res)) {
            wp_send_json_error(['message' => $res->get_error_message()]);
        }

        if ((int) $res['exit_code'] !== 0) {
            wp_send_json_error([
                'message' => sprintf('SSH command exited with code %d.', $res['exit_code']),
                'output'  => $res['output'],
            ]);
        }

        wp_send_json_success([
            'message' => sprintf('MainWP Child installed and registered on %s.', $res['target']),
            'output'  => $res['output'],
        ]);
    }

    /**
     * AJAX: Post-clone cleanup, site title update, MainWP re-sync & license activations.
     */
    public static function ajax_step_cleanup(): void {
        self::verify_ajax_request();

        $ssh_user   = sanitize_text_field($_POST['ssh_user'] ?? '');
        $ssh_host   = sanitize_text_field($_POST['ssh_host'] ?? '');
        $ssh_port   = absint($_POST['ssh_port'] ?? 22) ?: 22;
        $site_name  = sanitize_text_field($_POST['site_name'] ?? '');
        $client_ids = isset($_POST['client_ids']) && is_array($_POST['client_ids']) ? array_map('intval', $_POST['client_ids']) : [];
        $group_ids  = isset($_POST['group_ids']) && is_array($_POST['group_ids']) ? array_map('intval', $_POST['group_ids']) : [];

        $res = SFLWA_SD_MainWP_Connector::post_clone_cleanup([
            'ssh_user'   => $ssh_user,
            'ssh_host'   => $ssh_host,
            'ssh_port'   => $ssh_port,
            'site_name'  => $site_name,
            'client_ids' => $client_ids,
            'group_ids'  => $group_ids,
        ]);

        if (is_wp_error($res)) {
            wp_send_json_error(['message' => $res->get_error_message()]);
        }

        if ((int) $res['exit_code'] !== 0) {
            wp_send_json_error([
                'message' => sprintf('Cleanup exited with code %d.', $res['exit_code']),
                'output'  => $res['output'],
            ]);
        }

        wp_send_json_success([
            'message' => sprintf('Post-clone cleanup & license activation complete on %s.', $res['target']),
            'output'  => $res['output'],
        ]);
    }

    /**
     * AJAX Stage 3: Remove temp staging site from MainWP, run Go Live Pro URL update,
     * re-register live URL in MainWP, and activate plugin licenses.
     */
    public static function ajax_step_golive(): void {
        self::verify_ajax_request();

        $ssh_user       = sanitize_text_field($_POST['ssh_user'] ?? '');
        $ssh_host       = sanitize_text_field($_POST['ssh_host'] ?? '');
        $ssh_port       = absint($_POST['ssh_port'] ?? 22) ?: 22;
        $staging_domain = sanitize_text_field($_POST['staging_domain'] ?? '');
        $live_domain    = sanitize_text_field($_POST['live_domain'] ?? '');
        $site_name      = sanitize_text_field($_POST['site_name'] ?? '');
        $client_ids     = isset($_POST['client_ids']) && is_array($_POST['client_ids']) ? array_map('intval', $_POST['client_ids']) : [];
        $group_ids      = isset($_POST['group_ids']) && is_array($_POST['group_ids']) ? array_map('intval', $_POST['group_ids']) : [];

        $res = SFLWA_SD_MainWP_Connector::go_live_transition([
            'ssh_user'       => $ssh_user,
            'ssh_host'       => $ssh_host,
            'ssh_port'       => $ssh_port,
            'staging_domain' => $staging_domain,
            'live_domain'    => $live_domain,
            'site_name'      => $site_name,
            'client_ids'     => $client_ids,
            'group_ids'      => $group_ids,
        ]);

        if (is_wp_error($res)) {
            wp_send_json_error(['message' => $res->get_error_message()]);
        }

        if ((int) $res['exit_code'] !== 0) {
            wp_send_json_error([
                'message' => sprintf('Go-Live exited with code %d.', $res['exit_code']),
                'output'  => $res['output'],
            ]);
        }

        wp_send_json_success([
            'message' => sprintf(
                'Go-Live complete! Removed %d old MainWP entry(s), ran Go Live Pro URL update to https://%s, re-registered in MainWP & activated licenses.',
                (int) ($res['removed_mainwp_sites'] ?? 0),
                ltrim((string) preg_replace('#^https?://#', '', $live_domain), '/')
            ),
            'output'  => $res['output'],
        ]);
    }

    /**
     * Render the Mode-First Deployment UI with Existing cPanel Account Picker.
     */
    public static function render_page(): void {
        $settings       = SFLWA_SD_Settings::get_settings();
        $servers        = $settings['servers'];
        $staging_domain = $settings['cloudflare']['staging_domain'] ?? 'mywp.work';
        $mainwp_clients = class_exists('SFLWA_SD_MainWP_Connector') ? SFLWA_SD_MainWP_Connector::get_clients() : [];
        $mainwp_groups  = class_exists('SFLWA_SD_MainWP_Connector') ? SFLWA_SD_MainWP_Connector::get_groups() : [];
        ?>
        <div class="wrap" style="max-width: 1120px;">
            <h1>
                <?php esc_html_e('SFLWA Site Deployer for MainWP', 'sflwa-site-deployer'); ?>
                <span style="font-size:13px; color:#666;">v<?php echo esc_html(SFLWA_SD_VERSION); ?></span>
            </h1>

            <?php if (empty($servers)) : ?>
                <div class="notice notice-warning">
                    <p>
                        No hosting servers configured yet.
                        <a href="<?php echo esc_url(admin_url('admin.php?page=sflwa-site-deployer-settings')); ?>">Configure your servers and Cloudflare API in Settings</a> first.
                    </p>
                </div>
            <?php endif; ?>

            <!-- STEP 1: CHOOSE WORKFLOW MODE FIRST -->
            <div style="background:#fff; border:1px solid #ccd0d4; border-left:4px solid #2271b1; border-radius:6px; padding:18px 20px; margin-top:15px;">
                <h2 style="margin-top:0; margin-bottom:12px;">1. What would you like to do?</h2>
                <div id="sd_mode_cards" style="display:grid; grid-template-columns: repeat(5, 1fr); gap:10px;">
                    <label class="sd-mode-card sd-mode-active" data-mode="full" style="border:2px solid #2271b1; background:#f0f6fc; border-radius:6px; padding:12px; cursor:pointer; display:block;">
                        <input type="radio" name="sd_workflow_mode" value="full" checked style="margin-bottom:6px;">
                        <strong style="display:block; font-size:13px; margin-bottom:4px;">Full Staging Build</strong>
                        <span class="description" style="font-size:12px;">New account + DNS + WordPress + MainWP</span>
                    </label>

                    <label class="sd-mode-card" data-mode="stage1" style="border:1px solid #ccd0d4; background:#fff; border-radius:6px; padding:12px; cursor:pointer; display:block;">
                        <input type="radio" name="sd_workflow_mode" value="stage1" style="margin-bottom:6px;">
                        <strong style="display:block; font-size:13px; margin-bottom:4px;">Create Account &amp; DNS Only</strong>
                        <span class="description" style="font-size:12px;">New cPanel account + Cloudflare staging A record</span>
                    </label>

                    <label class="sd-mode-card" data-mode="stage2" style="border:1px solid #ccd0d4; background:#fff; border-radius:6px; padding:12px; cursor:pointer; display:block;">
                        <input type="radio" name="sd_workflow_mode" value="stage2" style="margin-bottom:6px;">
                        <strong style="display:block; font-size:13px; margin-bottom:4px;">Install WordPress Only</strong>
                        <span class="description" style="font-size:12px;">Pick an existing cPanel account &amp; install WP</span>
                    </label>

                    <label class="sd-mode-card" data-mode="stage3" style="border:1px solid #ccd0d4; background:#fff; border-radius:6px; padding:12px; cursor:pointer; display:block;">
                        <input type="radio" name="sd_workflow_mode" value="stage3" style="margin-bottom:6px;">
                        <strong style="display:block; font-size:13px; margin-bottom:4px;">Go-Live Transition</strong>
                        <span class="description" style="font-size:12px;">Go Live Pro URL swap, re-add MainWP &amp; licenses</span>
                    </label>

                    <label class="sd-mode-card" data-mode="mainwp_only" style="border:1px solid #ccd0d4; background:#fff; border-radius:6px; padding:12px; cursor:pointer; display:block;">
                        <input type="radio" name="sd_workflow_mode" value="mainwp_only" style="margin-bottom:6px;">
                        <strong style="display:block; font-size:13px; margin-bottom:4px;">MainWP / Cleanup Only</strong>
                        <span class="description" style="font-size:12px;">Connect MainWP Child or run post-clone cleanup</span>
                    </label>
                </div>
                <p id="sd_mode_summary" class="description" style="margin-top:12px; margin-bottom:0; font-size:13px; color:#1d2327;">
                    <strong>Full Staging Build:</strong> Provisions a new cPanel account, creates the proxied Cloudflare staging record, installs WordPress via WP Toolkit, and links MainWP.
                </p>
            </div>

            <!-- STEP 2: CONTEXTUAL CONFIGURATION FIELDS -->
            <div style="background:#fff; border:1px solid #ccd0d4; border-radius:6px; padding:20px; margin-top:16px;">
                <h2 style="margin-top:0;">2. Server &amp; Account Details</h2>
                <table class="form-table" role="presentation" style="margin-top:0;">
                    <!-- Always shown: Target Server -->
                    <tr class="sd-field-row" data-modes="full stage1 stage2 stage3 mainwp_only">
                        <th scope="row"><label for="sd_server_id">Target Hosting Server <span style="color:#d63638;">*</span></label></th>
                        <td>
                            <select id="sd_server_id" style="min-width: 360px;">
                                <option value="">— Select Server —</option>
                                <?php foreach ($servers as $srv) : ?>
                                    <option
                                        value="<?php echo esc_attr($srv['id']); ?>"
                                        data-host="<?php echo esc_attr($srv['host']); ?>"
                                        data-ssh-port="<?php echo esc_attr((string) ($srv['ssh_port'] ?? 22)); ?>"
                                        data-ip="<?php echo esc_attr($srv['ip'] ?? ''); ?>"
                                    >
                                        <?php echo esc_html($srv['label'] . ' (' . $srv['host'] . ')'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <span id="sd_pkg_spinner" style="margin-left:10px; color:#555;"></span>
                        </td>
                    </tr>

                    <!-- Shown only for existing-account modes (Stage 2, Stage 3, MainWP Only): Existing cPanel Account Dropdown -->
                    <tr class="sd-field-row" data-modes="stage2 stage3 mainwp_only" style="display:none;">
                        <th scope="row"><label for="sd_existing_account">Existing cPanel Account <span style="color:#d63638;">*</span></label></th>
                        <td>
                            <select id="sd_existing_account" style="min-width: 360px;" disabled>
                                <option value="">— Select a server first —</option>
                            </select>
                            <span id="sd_acct_domain_spinner" style="margin-left:10px; color:#555;"></span>
                            <p class="description">Selecting an account auto-populates the cPanel username, live domain, and any parked <code>.<?php echo esc_html($staging_domain); ?></code> staging domain.</p>
                        </td>
                    </tr>

                    <!-- Shown only when creating a new account (Full & Stage 1): Hosting Package -->
                    <tr class="sd-field-row" data-modes="full stage1">
                        <th scope="row"><label for="sd_package">Hosting Package <span style="color:#d63638;">*</span></label></th>
                        <td>
                            <select id="sd_package" style="min-width: 360px;" disabled>
                                <option value="">— Select a server first —</option>
                            </select>
                        </td>
                    </tr>

                    <!-- Shown for Full, Stage 1, and Stage 3 (Go-Live): Client Live Domain -->
                    <tr class="sd-field-row" data-modes="full stage1 stage3">
                        <th scope="row"><label for="sd_live_domain">Client Live Domain <span style="color:#d63638;">*</span></label></th>
                        <td>
                            <input type="text" id="sd_live_domain" class="regular-text" placeholder="e.g. clientxyz.com">
                            <p class="description" id="sd_live_domain_desc">Primary cPanel account domain (live DNS is untouched until Go-Live).</p>
                        </td>
                    </tr>

                    <!-- Shown for Full, Stage 1, Stage 2, and Stage 3: Staging Subdomain -->
                    <tr class="sd-field-row" data-modes="full stage1 stage2 stage3">
                        <th scope="row"><label for="sd_staging_slug">Staging Subdomain <span style="color:#d63638;">*</span></label></th>
                        <td>
                            <div style="display:flex; align-items:center; gap:6px;">
                                <input type="text" id="sd_staging_slug" class="regular-text" style="width:200px;" placeholder="clientxyz">
                                <strong>.<?php echo esc_html($staging_domain); ?></strong>
                                <input type="hidden" id="sd_staging_root" value="<?php echo esc_attr($staging_domain); ?>">
                            </div>
                            <p class="description" id="sd_staging_slug_desc">Staging URL where WordPress will be installed.</p>
                        </td>
                    </tr>

                    <!-- Always shown: cPanel / SSH Username -->
                    <tr class="sd-field-row" data-modes="full stage1 stage2 stage3 mainwp_only">
                        <th scope="row"><label for="sd_cp_user">cPanel / SSH Username <span style="color:#d63638;">*</span></label></th>
                        <td>
                            <input type="text" id="sd_cp_user" class="regular-text" maxlength="16" placeholder="e.g. clientxyz">
                        </td>
                    </tr>

                    <!-- Shown for Full, Stage 2, Stage 3, MainWP Only: Site Title -->
                    <tr class="sd-field-row" data-modes="full stage2 stage3 mainwp_only">
                        <th scope="row"><label for="sd_site_name">Site Title</label></th>
                        <td>
                            <input type="text" id="sd_site_name" class="regular-text" placeholder="e.g. Client XYZ (optional)">
                        </td>
                    </tr>

                    <!-- Shown only when installing WordPress (Full & Stage 2): WP Admin User & Email -->
                    <tr class="sd-field-row" data-modes="full stage2">
                        <th scope="row"><label for="sd_wp_admin_user">Initial WP Admin User &amp; Email</label></th>
                        <td>
                            <div style="display:flex; gap:10px; max-width:520px;">
                                <input type="text" id="sd_wp_admin_user" value="sflwa_admin" placeholder="Admin username" style="flex:1;">
                                <input type="email" id="sd_wp_admin_email" value="<?php echo esc_attr((string) get_option('admin_email')); ?>" placeholder="Admin email" style="flex:1;">
                            </div>
                        </td>
                    </tr>

                    <!-- Shown only when installing WordPress (Full & Stage 2): WP Admin Password -->
                    <tr class="sd-field-row" data-modes="full stage2">
                        <th scope="row"><label for="sd_wp_admin_pass">Initial WP Admin Password</label></th>
                        <td>
                            <div style="display:flex; gap:8px; max-width:520px;">
                                <input type="text" id="sd_wp_admin_pass" placeholder="Leave blank to auto-generate & display in log" style="flex:1;">
                                <button type="button" class="button" id="btn-generate-wp-pass">Generate</button>
                            </div>
                        </td>
                    </tr>

                    <!-- Shown only when installing WordPress (Full & Stage 2): Auto-Link MainWP -->
                    <tr class="sd-field-row" data-modes="full stage2">
                        <th scope="row">Auto-Link MainWP</th>
                        <td>
                            <label>
                                <input type="checkbox" id="sd_auto_connect_mainwp" value="1" checked>
                                Automatically install <code>mainwp-child</code> and register with selected MainWP Client/Groups after WordPress installs
                            </label>
                        </td>
                    </tr>
                </table>
            </div>

            <!-- MAINWP CLIENT & GROUP SELECTORS (Hidden in Stage 1 Only) -->
            <div id="sd_mainwp_section" class="sd-field-row" data-modes="full stage2 stage3 mainwp_only" style="background:#fff; border:1px solid #ccd0d4; border-radius:6px; padding:20px; margin-top:16px;">
                <h2 style="margin-top:0;">3. MainWP Client &amp; Group Assignment</h2>
                <div style="display:grid; grid-template-columns: 1fr 1fr; gap:20px;">
                    <div>
                        <label><strong>MainWP Client</strong></label>
                        <fieldset style="max-height: 220px; overflow-y: auto; border: 1px solid #ccc; padding: 10px; border-radius: 4px; background: #fafafa; margin-top:6px;">
                            <?php if (!empty($mainwp_clients)) : ?>
                                <?php foreach ($mainwp_clients as $client) : ?>
                                    <label style="display:block; margin-bottom:6px;">
                                        <input type="checkbox" class="sd-mainwp-client" value="<?php echo esc_attr((string) $client->client_id); ?>">
                                        <strong><?php echo esc_html($client->client_name); ?></strong>
                                        <span style="color:#666;">(ID: <?php echo esc_html((string) $client->client_id); ?>)</span>
                                    </label>
                                <?php endforeach; ?>
                            <?php else : ?>
                                <p class="description">No MainWP clients found.</p>
                            <?php endif; ?>
                        </fieldset>
                    </div>
                    <div>
                        <label><strong>MainWP Tags / Groups</strong></label>
                        <fieldset style="max-height: 220px; overflow-y: auto; border: 1px solid #ccc; padding: 10px; border-radius: 4px; background: #fafafa; margin-top:6px;">
                            <?php if (!empty($mainwp_groups)) : ?>
                                <?php foreach ($mainwp_groups as $group) : ?>
                                    <label style="display:block; margin-bottom:6px;">
                                        <input type="checkbox" class="sd-mainwp-group" value="<?php echo esc_attr((string) $group->id); ?>">
                                        <strong><?php echo esc_html($group->name); ?></strong>
                                        <span style="color:#666;">(ID: <?php echo esc_html((string) $group->id); ?>)</span>
                                    </label>
                                <?php endforeach; ?>
                            <?php else : ?>
                                <p class="description">No MainWP groups found.</p>
                            <?php endif; ?>
                        </fieldset>
                    </div>
                </div>
            </div>

            <!-- PRIMARY ACTION BAR -->
            <div style="background:#fff; border:1px solid #ccd0d4; border-radius:6px; padding:18px 20px; margin-top:16px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px;">
                <div style="display:flex; gap:12px; flex-wrap:wrap;">
                    <button type="button" id="btn-run-full-deploy" class="button button-primary button-hero sd-action-btn" data-modes="full">
                        Run Full Staging Build (Account + DNS + WordPress)
                    </button>

                    <button type="button" id="btn-stage-1" class="button button-primary button-hero sd-action-btn" data-modes="stage1" style="display:none;">
                        Run Stage 1: Create Account &amp; Staging DNS
                    </button>

                    <button type="button" id="btn-stage-2" class="button button-primary button-hero sd-action-btn" data-modes="stage2" style="display:none;">
                        Run Stage 2: Install WordPress
                    </button>

                    <button type="button" id="btn-stage-3" class="button button-primary button-hero sd-action-btn" data-modes="stage3" style="display:none;">
                        Run Stage 3: Go-Live &amp; Re-Add MainWP
                    </button>

                    <button type="button" id="btn-mwp-connect" class="button button-primary button-hero sd-action-btn" data-modes="mainwp_only" style="display:none;">
                        Connect MainWP Child
                    </button>

                    <button type="button" id="btn-mwp-cleanup" class="button button-secondary button-hero sd-action-btn" data-modes="mainwp_only" style="display:none;">
                        Run Post-Clone Cleanup &amp; Licenses
                    </button>
                </div>
                <span class="description">Required fields are marked with <span style="color:#d63638;">*</span>.</span>
            </div>

            <!-- LIVE AJAX EXECUTION CONSOLE -->
            <div style="margin-top:20px;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                    <h2 style="margin:0;">Live Execution Log</h2>
                    <button type="button" class="button" id="btn-clear-console">Clear Log</button>
                </div>
                <pre id="sflwa-live-console" style="background:#0f1419; color:#00ff66; padding:18px; font-family:'Courier New', Courier, monospace; font-size:13px; line-height:1.55; border-radius:6px; height:380px; overflow-y:auto; white-space:pre-wrap; word-break:break-word; border:1px solid #333;">Ready.</pre>
            </div>
        </div>
        <?php
    }
}