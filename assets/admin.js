/**
 * SFLWA Site Deployer for MainWP — Admin UI & AJAX Orchestration
 *
 * @package SFLWA_Site_Deployer
 * @version 1.3.1
 */
jQuery(function ($) {
    const ASSET_VERSION = '1.3.1';
    const consoleEl = $('#sflwa-live-console');
    let lastAssignedIp = '';

    const modeDescriptions = {
        full: '<strong>Full Staging Build:</strong> Provisions a new cPanel account, creates the proxied Cloudflare staging record, installs WordPress via WP Toolkit, and links MainWP.',
        stage1: '<strong>Create Account &amp; DNS Only:</strong> Creates a new cPanel account on the live domain, creates the Cloudflare staging A record, and parks it onto public_html (no WordPress install).',
        stage2: '<strong>Install WordPress Only:</strong> Pick an existing cPanel account on the server and install WordPress via WP Toolkit onto its staging domain.',
        stage3: '<strong>Go-Live Transition:</strong> Removes the temporary staging site from MainWP, runs Go Live Pro to update serialized URLs to the live domain, re-adds the live URL in MainWP, and activates licenses.',
        mainwp_only: '<strong>MainWP / Cleanup Only:</strong> Installs &amp; registers MainWP Child or runs post-clone cleanup &amp; license activations over SSH.'
    };

    function applyWorkflowMode(mode) {
        if (!mode) return;

        $('.sd-mode-card').css({ border: '1px solid #ccd0d4', background: '#fff' });
        $(`.sd-mode-card[data-mode="${mode}"]`).css({ border: '2px solid #2271b1', background: '#f0f6fc' });
        $(`input[name="sd_workflow_mode"][value="${mode}"]`).prop('checked', true);
        $('#sd_mode_summary').html(modeDescriptions[mode] || '');

        $('.sd-field-row').each(function () {
            const allowed = ($(this).attr('data-modes') || '').split(/\s+/);
            if (allowed.includes(mode)) {
                $(this).show();
            } else {
                $(this).hide();
            }
        });

        $('.sd-action-btn').each(function () {
            const allowed = ($(this).attr('data-modes') || '').split(/\s+/);
            if (allowed.includes(mode)) {
                $(this).show();
            } else {
                $(this).hide();
            }
        });

        if (mode === 'stage3') {
            $('#sd_live_domain_desc').text('Target live domain to switch WordPress and MainWP over to.');
            $('#sd_staging_slug_desc').text('Old staging subdomain to replace with the live domain (and remove from MainWP).');
        } else {
            $('#sd_live_domain_desc').text('Primary cPanel account domain (live DNS is untouched until Go-Live).');
            $('#sd_staging_slug_desc').text('Staging URL where WordPress will be installed.');
        }
    }

    $(document).on('change', 'input[name="sd_workflow_mode"]', function () {
        applyWorkflowMode($(this).val());
    });

    $(document).on('click', '.sd-mode-card', function () {
        const mode = $(this).attr('data-mode');
        if (mode) {
            applyWorkflowMode(mode);
        }
    });

    applyWorkflowMode($('input[name="sd_workflow_mode"]:checked').val() || 'full');

    function logLine(text, prefix = '[INFO]') {
        const now = new Date().toLocaleTimeString();
        const line = `[${now}] ${prefix} ${text}\n`;
        consoleEl.append(document.createTextNode(line));
        consoleEl.scrollTop(consoleEl[0].scrollHeight);
    }

    function setButtonsDisabled(disabled) {
        $('.sd-action-btn').prop('disabled', disabled);
    }

    function getSelectedIds(selector) {
        return $(selector + ':checked').map(function () {
            return $(this).val();
        }).get();
    }

    function getSelectedServerInfo() {
        const opt = $('#sd_server_id option:selected');
        return {
            serverId: $('#sd_server_id').val(),
            host: opt.data('host') || '',
            sshPort: opt.data('ssh-port') || 22,
            ip: opt.data('ip') || ''
        };
    }

    function generateStrongPassword(length = 20) {
        const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$%^&*_-';
        const array = new Uint32Array(length);
        window.crypto.getRandomValues(array);
        let pass = '';
        for (let i = 0; i < length; i++) {
            pass += chars[array[i] % chars.length];
        }
        return pass;
    }

    $('#btn-generate-wp-pass').on('click', function () {
        $('#sd_wp_admin_pass').val(generateStrongPassword(20));
    });

    $('#btn-clear-console').on('click', function () {
        consoleEl.text(`Ready (UI v${ASSET_VERSION}).\n`);
    });

    // Auto-suggest staging slug and cPanel username from live domain (for new account modes)
    $('#sd_live_domain').on('blur', function () {
        const raw = $(this).val().trim().toLowerCase().replace(/^https?:\/\//, '').replace(/^www\./, '').split('/')[0];
        $(this).val(raw);
        if (!raw) return;

        const baseSlug = raw.split('.')[0].replace(/[^a-z0-9-]/g, '');
        if (!$('#sd_staging_slug').val()) {
            $('#sd_staging_slug').val(baseSlug);
        }
        if (!$('#sd_cp_user').val()) {
            let cpUser = baseSlug.replace(/[^a-z0-9]/g, '').slice(0, 16);
            if (/^[0-9]/.test(cpUser)) {
                cpUser = 'c' + cpUser.slice(0, 15);
            }
            $('#sd_cp_user').val(cpUser);
        }
    });

    // Fetch WHM packages AND existing cPanel accounts dynamically when server changes
    $('#sd_server_id').on('change', function () {
        const serverId = $(this).val();
        const pkgSelect = $('#sd_package');
        const acctSelect = $('#sd_existing_account');
        const spinner = $('#sd_pkg_spinner');

        lastAssignedIp = '';
        pkgSelect.prop('disabled', true).html('<option value="">Loading packages...</option>');
        acctSelect.prop('disabled', true).html('<option value="">Loading accounts...</option>');

        if (!serverId) {
            pkgSelect.html('<option value="">— Select a server first —</option>');
            acctSelect.html('<option value="">— Select a server first —</option>');
            return;
        }

        spinner.text('Fetching WHM packages & cPanel accounts...');

        $.post(sflwaSdData.ajaxUrl, {
            action: 'sflwa_sd_get_packages',
            nonce: sflwaSdData.nonce,
            server_id: serverId
        }, function (res) {
            spinner.text('');
            if (!res.success) {
                pkgSelect.html('<option value="">Failed to load packages</option>');
                acctSelect.html('<option value="">Failed to load accounts</option>');
                logLine(res.data?.message || 'Could not fetch server data.', '[ERROR]');
                return;
            }

            let pkgOptions = '<option value="">— Select Hosting Package —</option>';
            (res.data.packages || []).forEach(function (pkg) {
                pkgOptions += `<option value="${pkg.name}">${pkg.label}</option>`;
            });
            pkgSelect.html(pkgOptions).prop('disabled', false);

            let acctOptions = '<option value="">— Select Existing cPanel Account —</option>';
            (res.data.accounts || []).forEach(function (acct) {
                acctOptions += `<option value="${acct.user}" data-domain="${acct.domain}">${acct.label}</option>`;
            });
            acctSelect.html(acctOptions).prop('disabled', false);

            logLine(
                `Loaded ${(res.data.packages || []).length} package(s) and ${(res.data.accounts || []).length} cPanel account(s) from ${res.data.host}.`,
                '[OK]'
            );
        }).fail(function () {
            spinner.text('');
            pkgSelect.html('<option value="">AJAX Error</option>');
            acctSelect.html('<option value="">AJAX Error</option>');
            logLine('AJAX error while loading server packages and accounts.', '[ERROR]');
        });
    });

    // When an existing cPanel account is picked, populate fields & look up its parked staging domain
    $('#sd_existing_account').on('change', function () {
        const opt = $(this).find('option:selected');
        const cpUser = $(this).val();
        const primaryDomain = (opt.data('domain') || '').toString().trim();
        const serverId = $('#sd_server_id').val();
        const stagingRoot = ($('#sd_staging_root').val() || 'mywp.work').trim();
        const domainSpinner = $('#sd_acct_domain_spinner');

        if (!cpUser) return;

        $('#sd_cp_user').val(cpUser);
        if (primaryDomain) {
            $('#sd_live_domain').val(primaryDomain);
        }

        $('#sd_staging_slug').val(cpUser);

        if (!serverId) return;

        domainSpinner.text('Checking parked staging domain...');
        $.post(sflwaSdData.ajaxUrl, {
            action: 'sflwa_sd_get_user_domains',
            nonce: sflwaSdData.nonce,
            server_id: serverId,
            cp_user: cpUser
        }, function (res) {
            domainSpinner.text('');
            if (res.success && Array.isArray(res.data.domains)) {
                const suffix = '.' + stagingRoot.toLowerCase();
                const parkedStaging = res.data.domains.find(d => d.endsWith(suffix));
                if (parkedStaging) {
                    const slug = parkedStaging.slice(0, -suffix.length);
                    $('#sd_staging_slug').val(slug);
                    logLine(`Detected parked staging domain ${parkedStaging} for account "${cpUser}".`, '[INFO]');
                }
            }
        }).fail(function () {
            domainSpinner.text('');
        });
    });

    // Promisified AJAX step helper
    function runStep(action, payload) {
        return new Promise(function (resolve, reject) {
            $.post(sflwaSdData.ajaxUrl, Object.assign({
                action: action,
                nonce: sflwaSdData.nonce
            }, payload), function (res) {
                if (res.success) {
                    resolve(res.data);
                } else {
                    reject(res.data || { message: 'Step failed.' });
                }
            }).fail(function (xhr) {
                reject({ message: `HTTP ${xhr.status} error during ${action}.` });
            });
        });
    }

    // STAGE 1: Create cPanel Account + Cloudflare Staging A Record + Park Domain
    async function runStage1() {
        const srv = getSelectedServerInfo();
        const plan = $('#sd_package').val();
        const liveDomain = $('#sd_live_domain').val().trim();
        const stagingSlug = $('#sd_staging_slug').val().trim();
        const cpUser = $('#sd_cp_user').val().trim();

        if (!srv.serverId || !plan || !liveDomain || !stagingSlug || !cpUser) {
            alert('Please fill in Target Hosting Server, Hosting Package, Client Live Domain, Staging Subdomain, and cPanel Username.');
            return null;
        }

        logLine(`Stage 1A: Creating cPanel account "${cpUser}" for ${liveDomain} (plan: ${plan})...`, '[STAGE 1]');
        const provData = await runStep('sflwa_sd_step_provision', {
            server_id: srv.serverId,
            live_domain: liveDomain,
            cp_user: cpUser,
            plan: plan
        });
        logLine(provData.message, '[OK]');
        logLine(`Generated cPanel Password: ${provData.password}`, '[CREDENTIAL]');
        lastAssignedIp = provData.ip;

        logLine('Stage 1B: Creating proxied Cloudflare staging A record & parking domain onto public_html...', '[STAGE 1]');
        const dnsData = await runStep('sflwa_sd_step_dns_and_park', {
            server_id: srv.serverId,
            live_domain: liveDomain,
            staging_slug: stagingSlug,
            cp_user: cpUser,
            assigned_ip: provData.ip
        });
        logLine(dnsData.message, '[OK]');
        logLine(`Stage 1 Complete! Staging domain ready: https://${dnsData.staging_fqdn}`, '[DONE]');

        return { provData, dnsData };
    }

    // STAGE 2: Install WordPress via WP Toolkit CLI + Optional MainWP Connect
    async function runStage2(stagingFqdnOverride = '') {
        const srv = getSelectedServerInfo();
        const cpUser = $('#sd_cp_user').val().trim();
        const stagingSlug = $('#sd_staging_slug').val().trim();
        const stagingRoot = $('#sd_staging_root').val().trim() || 'mywp.work';
        const stagingFqdn = stagingFqdnOverride || (stagingSlug ? `${stagingSlug}.${stagingRoot}` : '');
        const siteName = $('#sd_site_name').val().trim();
        const wpAdminUser = $('#sd_wp_admin_user').val().trim();
        const wpAdminEmail = $('#sd_wp_admin_email').val().trim();
        const wpAdminPass = $('#sd_wp_admin_pass').val().trim();
        const autoMainwp = $('#sd_auto_connect_mainwp').is(':checked');

        if (!srv.serverId || !cpUser || !stagingFqdn) {
            alert('Please select Target Hosting Server, an Existing cPanel Account (or Username), and Staging Subdomain.');
            return null;
        }

        logLine(`Stage 2: Installing WordPress via WP Toolkit on https://${stagingFqdn}...`, '[STAGE 2]');
        const wpData = await runStep('sflwa_sd_step_install_wp', {
            server_id: srv.serverId,
            cp_user: cpUser,
            staging_slug: stagingSlug,
            staging_fqdn: stagingFqdn,
            site_name: siteName,
            wp_admin_user: wpAdminUser,
            wp_admin_email: wpAdminEmail,
            wp_admin_pass: wpAdminPass
        });
        logLine(wpData.message, '[OK]');
        logLine(`WP Admin Password: ${wpData.wp_pass}`, '[CREDENTIAL]');

        if (autoMainwp) {
            logLine('Stage 2B: Connecting site to MainWP via SSH/WP-CLI...', '[STAGE 2]');
            const mwpData = await runStep('sflwa_sd_step_mainwp_connect', {
                ssh_user: cpUser,
                ssh_host: wpData.host || srv.host,
                ssh_port: wpData.ssh_port || srv.sshPort,
                client_ids: getSelectedIds('.sd-mainwp-client'),
                group_ids: getSelectedIds('.sd-mainwp-group')
            });
            logLine(mwpData.message, '[OK]');
            if (mwpData.output) {
                logLine('\n' + mwpData.output, '[SSH]');
            }
        }

        logLine(`Stage 2 Complete! Staging URL: ${wpData.stagingUrl}`, '[DONE]');
        return wpData;
    }

    // STAGE 3: Go-Live — Remove Temp Site from MainWP, Run Go Live Pro, Re-Add to MainWP & Activate Licenses
    async function runStage3() {
        const srv = getSelectedServerInfo();
        const cpUser = $('#sd_cp_user').val().trim();
        const liveDomain = $('#sd_live_domain').val().trim();
        const stagingSlug = $('#sd_staging_slug').val().trim();
        const stagingRoot = $('#sd_staging_root').val().trim() || 'mywp.work';
        const stagingFqdn = stagingSlug ? `${stagingSlug}.${stagingRoot}` : '';
        const siteName = $('#sd_site_name').val().trim();

        if (!srv.serverId || !cpUser || !liveDomain) {
            alert('Please select Target Hosting Server, Existing cPanel Account (or Username), and Client Live Domain.');
            return null;
        }

        logLine(`Stage 3: Running Go-Live transition (${stagingFqdn || 'staging'} -> ${liveDomain})...`, '[STAGE 3]');
        const goData = await runStep('sflwa_sd_step_golive', {
            ssh_user: cpUser,
            ssh_host: srv.host,
            ssh_port: srv.sshPort,
            staging_domain: stagingFqdn,
            live_domain: liveDomain,
            site_name: siteName,
            client_ids: getSelectedIds('.sd-mainwp-client'),
            group_ids: getSelectedIds('.sd-mainwp-group')
        });
        logLine(goData.message, '[OK]');
        if (goData.output) {
            logLine('\n' + goData.output, '[SSH]');
        }
        logLine(`Stage 3 Complete! Live URL: https://${liveDomain}`, '[DONE]');
        return goData;
    }

    // Button: Stage 1 Only
    $('#btn-stage-1').on('click', async function () {
        setButtonsDisabled(true);
        try {
            await runStage1();
        } catch (err) {
            logLine(err.message || 'Stage 1 failed.', '[ERROR]');
            if (err.output) logLine('\n' + err.output, '[SSH]');
        } finally {
            setButtonsDisabled(false);
        }
    });

    // Button: Stage 2 Only
    $('#btn-stage-2').on('click', async function () {
        setButtonsDisabled(true);
        try {
            await runStage2();
        } catch (err) {
            logLine(err.message || 'Stage 2 failed.', '[ERROR]');
            if (err.output) logLine('\n' + err.output, '[SSH]');
        } finally {
            setButtonsDisabled(false);
        }
    });

    // Button: Stage 3 (Go-Live)
    $('#btn-stage-3').on('click', async function () {
        const liveDomain = $('#sd_live_domain').val().trim();
        if (liveDomain && !confirm(`Run Go-Live for ${liveDomain}? This will remove the staging site from MainWP, run Go Live Pro to https://${liveDomain}, re-add to MainWP, and activate licenses.`)) {
            return;
        }
        setButtonsDisabled(true);
        try {
            await runStage3();
        } catch (err) {
            logLine(err.message || 'Stage 3 failed.', '[ERROR]');
            if (err.output) logLine('\n' + err.output, '[SSH]');
        } finally {
            setButtonsDisabled(false);
        }
    });

    // Button: Full Staging Build (Stages 1 + 2)
    $('#btn-run-full-deploy').on('click', async function () {
        setButtonsDisabled(true);
        consoleEl.text('');
        try {
            const s1 = await runStage1();
            if (s1 && s1.dnsData) {
                await runStage2(s1.dnsData.staging_fqdn);
            }
        } catch (err) {
            logLine(err.message || 'Deployment pipeline halted due to an error.', '[ERROR]');
            if (err.output) logLine('\n' + err.output, '[SSH]');
        } finally {
            setButtonsDisabled(false);
        }
    });

    // Button: Standalone Connect MainWP Only
    $('#btn-mwp-connect').on('click', async function () {
        const srv = getSelectedServerInfo();
        const cpUser = $('#sd_cp_user').val().trim();

        if (!srv.serverId || !cpUser) {
            alert('Please select Target Hosting Server and an Existing cPanel Account.');
            return;
        }

        setButtonsDisabled(true);
        logLine(`Connecting ${cpUser}@${srv.host}:${srv.sshPort} to MainWP...`, '[MAINWP]');

        try {
            const res = await runStep('sflwa_sd_step_mainwp_connect', {
                ssh_user: cpUser,
                ssh_host: srv.host,
                ssh_port: srv.sshPort,
                client_ids: getSelectedIds('.sd-mainwp-client'),
                group_ids: getSelectedIds('.sd-mainwp-group')
            });
            logLine(res.message, '[OK]');
            if (res.output) logLine('\n' + res.output, '[SSH]');
        } catch (err) {
            logLine(err.message || 'MainWP connect failed.', '[ERROR]');
            if (err.output) logLine('\n' + err.output, '[SSH]');
        } finally {
            setButtonsDisabled(false);
        }
    });

    // Button: Standalone Post-Clone Cleanup & Licenses Only
    $('#btn-mwp-cleanup').on('click', async function () {
        const srv = getSelectedServerInfo();
        const cpUser = $('#sd_cp_user').val().trim();
        const siteName = $('#sd_site_name').val().trim();

        if (!srv.serverId || !cpUser) {
            alert('Please select Target Hosting Server and an Existing cPanel Account.');
            return;
        }

        setButtonsDisabled(true);
        logLine(`Running post-clone cleanup & license activations on ${cpUser}@${srv.host}:${srv.sshPort}...`, '[CLEANUP]');

        try {
            const res = await runStep('sflwa_sd_step_cleanup', {
                ssh_user: cpUser,
                ssh_host: srv.host,
                ssh_port: srv.sshPort,
                site_name: siteName,
                client_ids: getSelectedIds('.sd-mainwp-client'),
                group_ids: getSelectedIds('.sd-mainwp-group')
            });
            logLine(res.message, '[OK]');
            if (res.output) logLine('\n' + res.output, '[SSH]');
        } catch (err) {
            logLine(err.message || 'Cleanup failed.', '[ERROR]');
            if (err.output) logLine('\n' + err.output, '[SSH]');
        } finally {
            setButtonsDisabled(false);
        }
    });
});