<?php
/**
 * Settings & Connection Verification Module
 *
 * @package SFLWA_Site_Deployer
 * @version 1.1.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class SFLWA_SD_Settings {

    /**
     * Register hooks and AJAX test endpoints.
     */
    public static function init(): void {
        add_action('admin_post_sflwa_sd_save_settings', [__CLASS__, 'handle_save_settings']);
        add_action('wp_ajax_sflwa_sd_test_whm', [__CLASS__, 'ajax_test_whm']);
        add_action('wp_ajax_sflwa_sd_test_cloudflare', [__CLASS__, 'ajax_test_cloudflare']);
        add_action('wp_ajax_sflwa_sd_test_ssh_key', [__CLASS__, 'ajax_test_ssh_key']);
    }

    /**
     * Retrieve normalized plugin settings.
     *
     * @return array<string, mixed>
     */
    public static function get_settings(): array {
        $defaults = [
            'servers'    => [],
            'cloudflare' => [
                'api_token'      => '',
                'staging_domain' => 'mywp.work',
                'zone_id'        => '',
                'proxied'        => 1,
            ],
            'ssh'        => [
                'key_path' => '',
                'port'     => 22,
            ],
            'mainwp'     => [
                'autoregister_zip_url' => 'https://mainwp.sflwa.net/wp-content/repo/sflwa-mainwp-autoregister-main.zip',
                'elementor_pro_key'    => '',
                'astra_addon_key'      => '',
                'astra_pro_sites_key'  => '',
            ],
        ];

        $saved = get_option(SFLWA_SD_OPTION_KEY, []);
        if (!is_array($saved)) {
            $saved = [];
        }

        $servers = [];
        if (isset($saved['servers']) && is_array($saved['servers'])) {
            foreach ($saved['servers'] as $id => $srv) {
                $servers[$id] = wp_parse_args($srv, [
                    'id'        => $id,
                    'provider'  => 'whm',
                    'label'     => '',
                    'host'      => '',
                    'ip'        => '',
                    'port'      => 2087,
                    'ssh_port'  => 22,
                    'username'  => 'root',
                    'api_token' => '',
                ]);
            }
        }

        return [
            'servers'    => $servers,
            'cloudflare' => wp_parse_args($saved['cloudflare'] ?? [], $defaults['cloudflare']),
            'ssh'        => wp_parse_args($saved['ssh'] ?? [], $defaults['ssh']),
            'mainwp'     => wp_parse_args($saved['mainwp'] ?? [], $defaults['mainwp']),
        ];
    }

    /**
     * Retrieve a single server config by its ID.
     *
     * @param string $server_id Server identifier.
     * @return array<string, mixed>|null
     */
    public static function get_server(string $server_id): ?array {
        $settings = self::get_settings();
        return $settings['servers'][$server_id] ?? null;
    }

    /**
     * Handle POST submission from the Settings page.
     */
    public static function handle_save_settings(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized request.', 'sflwa-site-deployer'));
        }

        check_admin_referer('sflwa_sd_save_settings_nonce');

        $existing = self::get_settings();
        $servers  = [];

        if (!empty($_POST['servers']) && is_array($_POST['servers'])) {
            foreach ($_POST['servers'] as $raw_server) {
                $label = sanitize_text_field($raw_server['label'] ?? '');
                $host  = sanitize_text_field($raw_server['host'] ?? '');

                if ($label === '' && $host === '') {
                    continue;
                }

                $id = !empty($raw_server['id'])
                    ? sanitize_key($raw_server['id'])
                    : 'srv_' . substr(md5($label . $host . wp_generate_password(6, false)), 0, 8);

                // Preserve existing token if field was left blank on edit
                $submitted_token = trim((string) ($raw_server['api_token'] ?? ''));
                $api_token       = $submitted_token !== ''
                    ? sanitize_text_field($submitted_token)
                    : ($existing['servers'][$id]['api_token'] ?? '');

                $servers[$id] = [
                    'id'        => $id,
                    'provider'  => sanitize_key($raw_server['provider'] ?? 'whm'),
                    'label'     => $label,
                    'host'      => $host,
                    'ip'        => sanitize_text_field($raw_server['ip'] ?? ''),
                    'port'      => absint($raw_server['port'] ?? 2087) ?: 2087,
                    'ssh_port'  => absint($raw_server['ssh_port'] ?? 22) ?: 22,
                    'username'  => sanitize_text_field($raw_server['username'] ?? 'root'),
                    'api_token' => $api_token,
                ];
            }
        }

        $cf_submitted_token = trim((string) ($_POST['cloudflare']['api_token'] ?? ''));
        $cf_token           = $cf_submitted_token !== ''
            ? sanitize_text_field($cf_submitted_token)
            : $existing['cloudflare']['api_token'];

        $updated = [
            'servers'    => $servers,
            'cloudflare' => [
                'api_token'      => $cf_token,
                'staging_domain' => strtolower(sanitize_text_field($_POST['cloudflare']['staging_domain'] ?? 'mywp.work')),
                'zone_id'        => sanitize_text_field($_POST['cloudflare']['zone_id'] ?? ''),
                'proxied'        => !empty($_POST['cloudflare']['proxied']) ? 1 : 0,
            ],
            'ssh'        => [
                'key_path' => sanitize_text_field($_POST['ssh']['key_path'] ?? ''),
                'port'     => absint($_POST['ssh']['port'] ?? 22) ?: 22,
            ],
            'mainwp'     => [
                'autoregister_zip_url' => esc_url_raw($_POST['mainwp']['autoregister_zip_url'] ?? ''),
                'elementor_pro_key'    => sanitize_text_field($_POST['mainwp']['elementor_pro_key'] ?? ''),
                'astra_addon_key'      => sanitize_text_field($_POST['mainwp']['astra_addon_key'] ?? ''),
                'astra_pro_sites_key'  => sanitize_text_field($_POST['mainwp']['astra_pro_sites_key'] ?? ''),
            ],
        ];

        update_option(SFLWA_SD_OPTION_KEY, $updated);

        wp_safe_redirect(add_query_arg([
            'page'    => 'sflwa-site-deployer-settings',
            'updated' => '1',
        ], admin_url('admin.php')));
        exit;
    }

    /**
     * AJAX: Verify WHM API credentials & list package count.
     */
    public static function ajax_test_whm(): void {
        check_ajax_referer('sflwa_sd_ajax_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied.']);
        }

        $server_id = sanitize_key($_POST['server_id'] ?? '');
        $server    = self::get_server($server_id);

        if (!$server) {
            wp_send_json_error(['message' => 'Save settings first before testing this server.']);
        }

        if (class_exists('SFLWA_SD_Provider_WHM')) {
            $provider = new SFLWA_SD_Provider_WHM($server);
            $result   = $provider->test_connection();
            if (is_wp_error($result)) {
                wp_send_json_error(['message' => $result->get_error_message()]);
            }
            wp_send_json_success(['message' => $result]);
        }

        $url = sprintf(
            'https://%s:%d/json-api/listpkgs?api.version=1&want=all',
            $server['host'],
            (int) $server['port']
        );

        $response = wp_remote_get($url, [
            'timeout'   => 15,
            'sslverify' => false,
            'headers'   => [
                'Authorization' => 'whm ' . $server['username'] . ':' . $server['api_token'],
            ],
        ]);

        if (is_wp_error($response)) {
            wp_send_json_error(['message' => 'HTTP Error: ' . $response->get_error_message()]);
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($code === 200 && isset($body['metadata']['result']) && (int) $body['metadata']['result'] === 1) {
            $pkg_count = isset($body['data']['pkg']) && is_array($body['data']['pkg']) ? count($body['data']['pkg']) : 0;
            wp_send_json_success([
                'message' => sprintf('Connected to %s! Found %d WHM package(s).', $server['host'], $pkg_count),
            ]);
        }

        $reason = $body['metadata']['reason'] ?? ('HTTP ' . $code);
        wp_send_json_error(['message' => 'WHM API Failed: ' . $reason]);
    }

    /**
     * AJAX: Verify Cloudflare API token and Zone ID.
     */
    public static function ajax_test_cloudflare(): void {
        check_ajax_referer('sflwa_sd_ajax_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied.']);
        }

        $settings = self::get_settings();
        $cf       = $settings['cloudflare'];

        if (empty($cf['api_token']) || empty($cf['zone_id'])) {
            wp_send_json_error(['message' => 'Save your Cloudflare API Token and Zone ID first.']);
        }

        if (class_exists('SFLWA_SD_Cloudflare_API')) {
            $client = new SFLWA_SD_Cloudflare_API($cf['api_token'], $cf['zone_id']);
            $result = $client->test_connection();
            if (is_wp_error($result)) {
                wp_send_json_error(['message' => $result->get_error_message()]);
            }
            wp_send_json_success(['message' => $result]);
        }

        $url      = 'https://api.cloudflare.com/client/v4/zones/' . rawurlencode($cf['zone_id']);
        $response = wp_remote_get($url, [
            'timeout' => 15,
            'headers' => [
                'Authorization' => 'Bearer ' . $cf['api_token'],
                'Content-Type'  => 'application/json',
            ],
        ]);

        if (is_wp_error($response)) {
            wp_send_json_error(['message' => 'HTTP Error: ' . $response->get_error_message()]);
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!empty($body['success']) && !empty($body['result']['name'])) {
            wp_send_json_success([
                'message' => sprintf(
                    'Cloudflare Connected! Zone: %s (Status: %s)',
                    $body['result']['name'],
                    $body['result']['status'] ?? 'active'
                ),
            ]);
        }

        $err = $body['errors'][0]['message'] ?? 'Invalid token or Zone ID.';
        wp_send_json_error(['message' => 'Cloudflare Error: ' . $err]);
    }

    /**
     * AJAX: Verify local SSH private key path, readability, and strict OpenSSH permissions (0600/0400).
     */
    public static function ajax_test_ssh_key(): void {
        check_ajax_referer('sflwa_sd_ajax_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied.']);
        }

        $settings = self::get_settings();
        $key_path = $settings['ssh']['key_path'];

        if ($key_path === '') {
            wp_send_json_error(['message' => 'No SSH private key path configured.']);
        }

        if (!file_exists($key_path)) {
            wp_send_json_error(['message' => 'File does not exist at: ' . $key_path]);
        }

        if (!is_readable($key_path)) {
            wp_send_json_error(['message' => 'File exists but is not readable by PHP user: ' . $key_path]);
        }

        $mode  = fileperms($key_path) & 0777;
        $perms = sprintf('%04o', $mode);

        if (($mode & 0077) !== 0) {
            wp_send_json_error([
                'message' => sprintf(
                    'Permissions %s for %s are too open — OpenSSH will reject it. Run: chmod 600 %s',
                    $perms,
                    basename($key_path),
                    $key_path
                ),
            ]);
        }

        wp_send_json_success([
            'message' => sprintf('SSH private key found and readable (%s, permissions: %s).', basename($key_path), $perms),
        ]);
    }

    /**
     * Render Settings Page HTML + Inline JS for repeater & live connection tests.
     */
    public static function render_page(): void {
        $settings = self::get_settings();
        $servers  = !empty($settings['servers']) ? array_values($settings['servers']) : [
            [
                'id'        => '',
                'provider'  => 'whm',
                'label'     => 'CloudLinux Server 1',
                'host'      => '',
                'ip'        => '',
                'port'      => 2087,
                'ssh_port'  => 22,
                'username'  => 'root',
                'api_token' => '',
            ],
        ];
        ?>
        <div class="wrap" style="max-width: 1050px;">
            <h1><?php esc_html_e('SFLWA Site Deployer — Settings', 'sflwa-site-deployer'); ?> <span style="font-size:13px; color:#666;">v<?php echo esc_html(SFLWA_SD_VERSION); ?></span></h1>

            <?php if (!empty($_GET['updated'])) : ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Settings saved.', 'sflwa-site-deployer'); ?></p></div>
            <?php endif; ?>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="sflwa_sd_save_settings">
                <?php wp_nonce_field('sflwa_sd_save_settings_nonce'); ?>

                <!-- 1. HOSTING SERVERS / PROVIDERS -->
                <div style="background:#fff; border:1px solid #ccd0d4; border-radius:6px; padding:20px; margin-top:20px;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:15px;">
                        <h2 style="margin:0;">1. Hosting Servers &amp; Providers</h2>
                        <button type="button" class="button" id="sflwa-add-server">+ Add Server</button>
                    </div>
                    <p class="description" style="margin-bottom:15px;">Configure your CloudLinux / WHM servers (or future providers), including each server's custom SSH port (e.g., 2233 for MDD, 22 for Liquid Web). Leave an existing API token blank to keep the saved token.</p>

                    <div id="sflwa-servers-container">
                        <?php foreach ($servers as $idx => $srv) : ?>
                            <?php self::render_server_row((int) $idx, $srv); ?>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- 2. CLOUDFLARE STAGING DNS -->
                <div style="background:#fff; border:1px solid #ccd0d4; border-radius:6px; padding:20px; margin-top:20px;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                        <h2 style="margin:0;">2. Cloudflare Staging DNS</h2>
                        <div>
                            <button type="button" class="button" id="sflwa-test-cf">Test Cloudflare Connection</button>
                            <span id="sflwa-cf-status" style="margin-left:10px; font-weight:600;"></span>
                        </div>
                    </div>

                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><label for="cf_staging_domain">Staging Root Domain</label></th>
                            <td>
                                <input type="text" id="cf_staging_domain" name="cloudflare[staging_domain]" value="<?php echo esc_attr($settings['cloudflare']['staging_domain']); ?>" class="regular-text" placeholder="mywp.work">
                                <p class="description">Subdomains are created automatically as <code>{client-slug}.<?php echo esc_html($settings['cloudflare']['staging_domain']); ?></code>.</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="cf_zone_id">Cloudflare Zone ID</label></th>
                            <td>
                                <input type="text" id="cf_zone_id" name="cloudflare[zone_id]" value="<?php echo esc_attr($settings['cloudflare']['zone_id']); ?>" class="regular-text" placeholder="e.g. 023e105f4ecef8ad9ca31a8372d0c353">
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="cf_api_token">Cloudflare Scoped API Token</label></th>
                            <td>
                                <input type="password" id="cf_api_token" name="cloudflare[api_token]" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo !empty($settings['cloudflare']['api_token']) ? '•••••••••••••••• (Saved — leave blank to keep)' : 'Paste Zone:Read + DNS:Edit token'; ?>">
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Proxy Staging Records</th>
                            <td>
                                <label>
                                    <input type="checkbox" name="cloudflare[proxied]" value="1" <?php checked(!empty($settings['cloudflare']['proxied'])); ?>>
                                    Enable Cloudflare Proxy (Orange Cloud) on new staging <code>A</code> records
                                </label>
                            </td>
                        </tr>
                    </table>
                </div>

                <!-- 3. SSH & WP-CLI / MAINWP DEFAULTS -->
                <div style="background:#fff; border:1px solid #ccd0d4; border-radius:6px; padding:20px; margin-top:20px;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                        <h2 style="margin:0;">3. SSH &amp; MainWP Automation Defaults</h2>
                        <div>
                            <button type="button" class="button" id="sflwa-test-ssh">Verify SSH Key File</button>
                            <span id="sflwa-ssh-status" style="margin-left:10px; font-weight:600;"></span>
                        </div>
                    </div>

                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><label for="ssh_key_path">Shared Private SSH Key Path</label></th>
                            <td>
                                <input type="text" id="ssh_key_path" name="ssh[key_path]" value="<?php echo esc_attr($settings['ssh']['key_path']); ?>" class="large-text" placeholder="/home/youruser/.ssh/id_sflwa">
                                <p class="description">Used when connecting via SSH as the cPanel account user (<code>ssh -p {port} -i key_path cpuser@host</code>).</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="ssh_port">Fallback Default SSH Port</label></th>
                            <td>
                                <input type="number" id="ssh_port" name="ssh[port]" value="<?php echo esc_attr((string) $settings['ssh']['port']); ?>" class="small-text">
                                <p class="description">Used for standalone MainWP connections when a custom server port isn't specified.</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="autoregister_zip_url">MainWP Auto-Register Plugin ZIP</label></th>
                            <td>
                                <input type="url" id="autoregister_zip_url" name="mainwp[autoregister_zip_url]" value="<?php echo esc_attr($settings['mainwp']['autoregister_zip_url']); ?>" class="large-text">
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="elementor_pro_key">Elementor Pro License Key</label></th>
                            <td>
                                <input type="password" id="elementor_pro_key" name="mainwp[elementor_pro_key]" value="<?php echo esc_attr($settings['mainwp']['elementor_pro_key']); ?>" class="regular-text" autocomplete="new-password">
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="astra_addon_key">Astra Pro Addon License Key</label></th>
                            <td>
                                <input type="password" id="astra_addon_key" name="mainwp[astra_addon_key]" value="<?php echo esc_attr($settings['mainwp']['astra_addon_key']); ?>" class="regular-text" autocomplete="new-password">
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="astra_pro_sites_key">Astra Starter Templates License Key</label></th>
                            <td>
                                <input type="password" id="astra_pro_sites_key" name="mainwp[astra_pro_sites_key]" value="<?php echo esc_attr($settings['mainwp']['astra_pro_sites_key']); ?>" class="regular-text" autocomplete="new-password">
                            </td>
                        </tr>
                    </table>
                </div>

                <p class="submit">
                    <button type="submit" class="button button-primary button-large">Save All Settings</button>
                </p>
            </form>
        </div>

        <template id="sflwa-server-row-template">
            <?php
            self::render_server_row('__INDEX__', [
                'id'        => '',
                'provider'  => 'whm',
                'label'     => '',
                'host'      => '',
                'ip'        => '',
                'port'      => 2087,
                'ssh_port'  => 22,
                'username'  => 'root',
                'api_token' => '',
            ]);
            ?>
        </template>

        <script>
        jQuery(function($) {
            let serverIndex = $('#sflwa-servers-container .sflwa-server-card').length;

            $('#sflwa-add-server').on('click', function() {
                const tpl = $('#sflwa-server-row-template').html().replace(/__INDEX__/g, serverIndex++);
                $('#sflwa-servers-container').append(tpl);
            });

            $(document).on('click', '.sflwa-remove-server', function() {
                if (confirm('Remove this server configuration?')) {
                    $(this).closest('.sflwa-server-card').remove();
                }
            });

            $(document).on('click', '.sflwa-test-whm-btn', function() {
                const btn = $(this);
                const serverId = btn.data('server-id');
                const statusEl = btn.siblings('.sflwa-whm-status');

                if (!serverId) {
                    statusEl.css('color', '#b32d2e').text('Save settings first.');
                    return;
                }

                btn.prop('disabled', true);
                statusEl.css('color', '#555').text('Testing WHM API...');

                $.post(ajaxurl, {
                    action: 'sflwa_sd_test_whm',
                    nonce: '<?php echo esc_js(wp_create_nonce('sflwa_sd_ajax_nonce')); ?>',
                    server_id: serverId
                }, function(res) {
                    btn.prop('disabled', false);
                    if (res.success) {
                        statusEl.css('color', '#007017').text('✓ ' + res.data.message);
                    } else {
                        statusEl.css('color', '#b32d2e').text('✗ ' + (res.data?.message || 'Error'));
                    }
                }).fail(function() {
                    btn.prop('disabled', false);
                    statusEl.css('color', '#b32d2e').text('✗ AJAX request failed.');
                });
            });

            $('#sflwa-test-cf').on('click', function() {
                const btn = $(this);
                const statusEl = $('#sflwa-cf-status');
                btn.prop('disabled', true);
                statusEl.css('color', '#555').text('Testing Cloudflare...');

                $.post(ajaxurl, {
                    action: 'sflwa_sd_test_cloudflare',
                    nonce: '<?php echo esc_js(wp_create_nonce('sflwa_sd_ajax_nonce')); ?>'
                }, function(res) {
                    btn.prop('disabled', false);
                    if (res.success) {
                        statusEl.css('color', '#007017').text('✓ ' + res.data.message);
                    } else {
                        statusEl.css('color', '#b32d2e').text('✗ ' + (res.data?.message || 'Error'));
                    }
                });
            });

            $('#sflwa-test-ssh').on('click', function() {
                const btn = $(this);
                const statusEl = $('#sflwa-ssh-status');
                btn.prop('disabled', true);
                statusEl.css('color', '#555').text('Checking key...');

                $.post(ajaxurl, {
                    action: 'sflwa_sd_test_ssh_key',
                    nonce: '<?php echo esc_js(wp_create_nonce('sflwa_sd_ajax_nonce')); ?>'
                }, function(res) {
                    btn.prop('disabled', false);
                    if (res.success) {
                        statusEl.css('color', '#007017').text('✓ ' + res.data.message);
                    } else {
                        statusEl.css('color', '#b32d2e').text('✗ ' + (res.data?.message || 'Error'));
                    }
                });
            });
        });
        </script>
        <?php
    }

    /**
     * Render a single server configuration card.
     *
     * @param int|string           $idx Index or placeholder.
     * @param array<string, mixed> $srv Server settings.
     */
    private static function render_server_row($idx, array $srv): void {
        $has_token = !empty($srv['api_token']);
        ?>
        <div class="sflwa-server-card" style="background:#f9f9f9; border:1px solid #dcdcdc; border-radius:5px; padding:15px; margin-bottom:15px;">
            <input type="hidden" name="servers[<?php echo esc_attr((string) $idx); ?>][id]" value="<?php echo esc_attr($srv['id'] ?? ''); ?>">

            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
                <div>
                    <button type="button" class="button sflwa-test-whm-btn" data-server-id="<?php echo esc_attr($srv['id'] ?? ''); ?>">Test WHM Connection</button>
                    <span class="sflwa-whm-status" style="margin-left:10px; font-weight:600;"></span>
                </div>
                <button type="button" class="button-link-delete sflwa-remove-server" style="color:#b32d2e; text-decoration:none; cursor:pointer;">Remove Server</button>
            </div>

            <div style="display:grid; grid-template-columns: repeat(3, 1fr); gap:12px;">
                <div>
                    <label><strong>Provider Type</strong></label><br>
                    <select name="servers[<?php echo esc_attr((string) $idx); ?>][provider]" style="width:100%;">
                        <option value="whm" <?php selected($srv['provider'] ?? 'whm', 'whm'); ?>>WHM / cPanel (CloudLinux)</option>
                    </select>
                </div>
                <div>
                    <label><strong>Server Label</strong></label><br>
                    <input type="text" name="servers[<?php echo esc_attr((string) $idx); ?>][label]" value="<?php echo esc_attr($srv['label'] ?? ''); ?>" placeholder="e.g. CloudLinux Server 1" style="width:100%;">
                </div>
                <div>
                    <label><strong>Hostname (FQDN)</strong></label><br>
                    <input type="text" name="servers[<?php echo esc_attr((string) $idx); ?>][host]" value="<?php echo esc_attr($srv['host'] ?? ''); ?>" placeholder="e.g. server1.yourdomain.com" style="width:100%;">
                </div>
                <div>
                    <label><strong>Server Dedicated IP (for DNS A Record)</strong></label><br>
                    <input type="text" name="servers[<?php echo esc_attr((string) $idx); ?>][ip]" value="<?php echo esc_attr($srv['ip'] ?? ''); ?>" placeholder="e.g. 192.0.2.10" style="width:100%;">
                </div>
                <div>
                    <label><strong>WHM Port / SSH Port / WHM User</strong></label><br>
                    <div style="display:flex; gap:6px;">
                        <input type="number" name="servers[<?php echo esc_attr((string) $idx); ?>][port]" value="<?php echo esc_attr((string) ($srv['port'] ?? 2087)); ?>" title="WHM API Port" placeholder="2087" style="width:75px;">
                        <input type="number" name="servers[<?php echo esc_attr((string) $idx); ?>][ssh_port]" value="<?php echo esc_attr((string) ($srv['ssh_port'] ?? 22)); ?>" title="SSH Port" placeholder="22" style="width:75px;">
                        <input type="text" name="servers[<?php echo esc_attr((string) $idx); ?>][username]" value="<?php echo esc_attr($srv['username'] ?? 'root'); ?>" title="WHM Username" placeholder="root" style="flex:1;">
                    </div>
                </div>
                <div>
                    <label><strong>WHM API Token</strong></label><br>
                    <input type="password" name="servers[<?php echo esc_attr((string) $idx); ?>][api_token]" value="" autocomplete="new-password" placeholder="<?php echo $has_token ? '•••••••• (Saved — leave blank to keep)' : 'Paste WHM API Token'; ?>" style="width:100%;">
                </div>
            </div>
        </div>
        <?php
    }
}