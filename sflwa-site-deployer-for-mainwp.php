<?php
/**
 * Plugin Name:       SFLWA Site Deployer for MainWP
 * Description:       Multi-provider hosting provisioning, Cloudflare staging DNS automation, and independent MainWP child deployment.
 * Version:           1.3.2
 * Author:            SFLWA
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Text Domain:       sflwa-site-deployer
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SFLWA_SD_VERSION', '1.3.2');
define('SFLWA_SD_PLUGIN_FILE', __FILE__);
define('SFLWA_SD_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('SFLWA_SD_PLUGIN_URL', plugin_dir_url(__FILE__));
define('SFLWA_SD_OPTION_KEY', 'sflwa_sd_settings');

/**
 * Main Plugin Bootstrap Class
 */
final class SFLWA_Site_Deployer {

    /**
     * Singleton instance.
     *
     * @var SFLWA_Site_Deployer|null
     */
    private static ?SFLWA_Site_Deployer $instance = null;

    /**
     * Get singleton instance.
     *
     * @return SFLWA_Site_Deployer
     */
    public static function instance(): SFLWA_Site_Deployer {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor.
     */
    private function __construct() {
        $this->load_dependencies();
        $this->init_hooks();
    }

    /**
     * Require modular class files as they are added.
     */
    private function load_dependencies(): void {
        $files = [
            'includes/class-settings.php',
            'includes/providers/interface-hosting-provider.php',
            'includes/providers/class-provider-whm.php',
            'includes/class-cloudflare-api.php',
            'includes/class-ssh-runner.php',
            'includes/class-mainwp-connector.php',
            'includes/class-admin-ui.php',
        ];

        foreach ($files as $relative_path) {
            $full_path = SFLWA_SD_PLUGIN_DIR . $relative_path;
            if (file_exists($full_path)) {
                require_once $full_path;
            }
        }
    }

    /**
     * Register WordPress admin menus, assets, and AJAX endpoints.
     */
    private function init_hooks(): void {
        add_action('admin_menu', [$this, 'register_admin_menus']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);

        // Initialize modules once classes exist
        if (class_exists('SFLWA_SD_Settings')) {
            SFLWA_SD_Settings::init();
        }

        if (class_exists('SFLWA_SD_Admin_UI')) {
            SFLWA_SD_Admin_UI::init();
        }
    }

    /**
     * Register top-level Deployer menu and Settings submenu.
     */
    public function register_admin_menus(): void {
        add_menu_page(
            __('Site Deployer', 'sflwa-site-deployer'),
            __('Site Deployer', 'sflwa-site-deployer'),
            'manage_options',
            'sflwa-site-deployer',
            [$this, 'render_deployer_screen'],
            'dashicons-cloud-upload',
            58
        );

        add_submenu_page(
            'sflwa-site-deployer',
            __('Deploy Site', 'sflwa-site-deployer'),
            __('Deploy Site', 'sflwa-site-deployer'),
            'manage_options',
            'sflwa-site-deployer',
            [$this, 'render_deployer_screen']
        );

        add_submenu_page(
            'sflwa-site-deployer',
            __('Deployer Settings', 'sflwa-site-deployer'),
            __('Settings', 'sflwa-site-deployer'),
            'manage_options',
            'sflwa-site-deployer-settings',
            [$this, 'render_settings_screen']
        );
    }

    /**
     * Enqueue admin CSS/JS only on plugin pages.
     *
     * @param string $hook_suffix Current admin page hook.
     */
    public function enqueue_admin_assets(string $hook_suffix): void {
        $allowed_hooks = [
            'toplevel_page_sflwa-site-deployer',
            'site-deployer_page_sflwa-site-deployer-settings',
        ];

        if (!in_array($hook_suffix, $allowed_hooks, true)) {
            return;
        }

        $js_path = SFLWA_SD_PLUGIN_DIR . 'assets/admin.js';
        if (file_exists($js_path)) {
            wp_enqueue_script(
                'sflwa-sd-admin',
                SFLWA_SD_PLUGIN_URL . 'assets/admin.js',
                ['jquery'],
                SFLWA_SD_VERSION,
                true
            );

            wp_localize_script('sflwa-sd-admin', 'sflwaSdData', [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce'   => wp_create_nonce('sflwa_sd_ajax_nonce'),
            ]);
        }
    }

    /**
     * Render main deployment screen (delegates to SFLWA_SD_Admin_UI).
     */
    public function render_deployer_screen(): void {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (class_exists('SFLWA_SD_Admin_UI')) {
            SFLWA_SD_Admin_UI::render_page();
        } else {
            echo '<div class="wrap"><h1>SFLWA Site Deployer</h1><p>Admin UI module not loaded yet.</p></div>';
        }
    }

    /**
     * Render settings screen (delegates to SFLWA_SD_Settings).
     */
    public function render_settings_screen(): void {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (class_exists('SFLWA_SD_Settings')) {
            SFLWA_SD_Settings::render_page();
        } else {
            echo '<div class="wrap"><h1>Deployer Settings</h1><p>Settings module not loaded yet.</p></div>';
        }
    }
}

// Boot the plugin
add_action('plugins_loaded', static function (): void {
    SFLWA_Site_Deployer::instance();
});