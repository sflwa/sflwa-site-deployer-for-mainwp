<?php
/**
 * Hosting Provider Interface
 *
 * @package SFLWA_Site_Deployer
 * @version 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

interface SFLWA_SD_Hosting_Provider_Interface {

    /**
     * Verify API credentials and connectivity.
     *
     * @return string|\WP_Error Success summary message or WP_Error.
     */
    public function test_connection();

    /**
     * Fetch available hosting packages/plans from the server.
     *
     * @return array<int, array<string, string>>|\WP_Error List of ['name' => ..., 'label' => ...] or WP_Error.
     */
    public function get_packages();

    /**
     * Provision a new hosting account with the client's primary/live domain.
     *
     * @param array<string, mixed> $params Keys: domain, username, password, plan, contactemail.
     * @return array<string, mixed>|\WP_Error Provisioning metadata or WP_Error.
     */
    public function provision_account(array $params);

    /**
     * Attach/park the staging domain onto the account's public_html root.
     *
     * @param string $username       Account username.
     * @param string $staging_domain Staging FQDN (e.g. clientxyz.mywp.work).
     * @param string $primary_domain Primary account domain (e.g. clientxyz.com).
     * @return bool|\WP_Error True on success or WP_Error.
     */
    public function park_domain(string $username, string $staging_domain, string $primary_domain);
}