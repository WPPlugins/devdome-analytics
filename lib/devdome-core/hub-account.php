<?php
/**
 * DevDome Tools — suite-wide account connection state + disconnect handler.
 *
 * The account exists for one user-facing purpose: the optional DevDome Monitoring service
 * (email alerts + the account dashboard). This file holds the server-verified
 * connection-state helper and the hub Disconnect handler. Nothing here gates any feature.
 */

defined('ABSPATH') || exit;

/**
 * Suite-wide, server-VERIFIED account connection state: {ok, account_id, email}.
 * "Connected" means the suite's site token (option devdcorev1_site_token, provisioned by the
 * one-click connect in any DevDome plugin) is linked to a DevDome account RIGHT NOW — the
 * alert service resolves token -> account -> email. Local option presence alone (stale or
 * test leftovers) never renders a connected UI. Cached: a transient marker skips the remote
 * call on normal page loads and a persistent last-known state survives transient outages.
 * function_exists-guarded so plugins can ship helpers of the same name safely.
 */
if (!function_exists('devdcorev1_connection_state')) {
    function devdcorev1_connection_state($force = false)
    {
        $state = get_option('devdcorev1_conn_state', array('ok' => 0, 'account_id' => '', 'email' => ''));
        if (!is_array($state)) {
            $state = array('ok' => 0, 'account_id' => '', 'email' => '');
        }
        if (!$force && get_transient('devdcorev1_conn_checked')) {
            return $state;
        }
        $token = (string) get_option('devdcorev1_site_token', '');
        if ('' === $token) {
            // No token = never connected anywhere in the suite. Definitive, no remote call.
            $state = array('ok' => 0, 'account_id' => '', 'email' => '');
            update_option('devdcorev1_conn_state', $state, false);
            set_transient('devdcorev1_conn_checked', 1, 12 * HOUR_IN_SECONDS);
            return $state;
        }
        // No calling home before the user opts in (wp.org Guideline 7): the token is
        // auto-provisioned locally, so its mere presence is NOT consent. Until some explicit
        // connect action has been recorded on this site — a completed connect, a saved Account
        // ID, or the user pressing a Connect button (devdcorev1_connect_started, stamped by
        // devdcorev1_hub_handle_connect_go) — the state is definitively "not connected" and no
        // remote request is made. Deliberately NOT transient-cached: the first connect action
        // must be able to verify immediately.
        if (empty($state['ok'])
            && '' === (string) get_option('devdcorev1_connected_at', '')
            && '' === (string) get_option('devdcorev1_account_id', '')
            && !get_option('devdcorev1_connect_started', 0)) {
            return array('ok' => 0, 'account_id' => '', 'email' => '');
        }
        $site = (string) get_option('devdcorev1_site_id', '');
        if ('' === $site) {
            $site = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        }
        $resp = wp_remote_get(
            add_query_arg(array('site' => $site, 'token' => $token), 'https://api.devdome.com/plugin/account'),
            array('timeout' => 8)
        );
        if (is_wp_error($resp)) {
            set_transient('devdcorev1_conn_checked', 1, 10 * MINUTE_IN_SECONDS); // outage: keep last known
            return $state;
        }
        $code = (int) wp_remote_retrieve_response_code($resp);
        $data = json_decode(wp_remote_retrieve_body($resp), true);
        if (200 === $code && is_array($data) && !empty($data['email']) && is_email($data['email'])) {
            $acct = isset($data['account_id']) ? strtoupper(sanitize_text_field($data['account_id'])) : '';
            $state = array(
                'ok'         => 1,
                'account_id' => preg_match('/^DD\d{8}$/', $acct) ? $acct : '',
                'email'      => sanitize_email($data['email']),
            );
            update_option('devdcorev1_conn_state', $state, false);
            set_transient('devdcorev1_conn_checked', 1, 12 * HOUR_IN_SECONDS);
        } elseif (in_array($code, array(400, 401, 403, 404), true)) {
            // Definitive: the token is not linked to an account (or was unlinked server-side).
            $state = array('ok' => 0, 'account_id' => '', 'email' => '');
            update_option('devdcorev1_conn_state', $state, false);
            set_transient('devdcorev1_conn_checked', 1, HOUR_IN_SECONDS);
        } else {
            set_transient('devdcorev1_conn_checked', 1, 10 * MINUTE_IN_SECONDS); // 5xx: keep last known
        }
        return $state;
    }
}

/** Convenience: is the site connected to a DevDome account (server-verified, cached)? */
if (!function_exists('devdcorev1_account_is_connected')) {
    function devdcorev1_account_is_connected()
    {
        $state = devdcorev1_connection_state();
        return !empty($state['ok']);
    }
}

/**
 * The hub's "Connect Via DevDome Account" button posts here (admin-post). This is the explicit
 * opt-in: it stamps devdcorev1_connect_started — which is what first allows
 * devdcorev1_connection_state() to verify remotely — and only then sends the browser to
 * devdome.com to sign in. Before this click, the suite makes no account request at all.
 */
function devdcorev1_hub_handle_connect_go()
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to do that.', 'devdome-core'));
    }
    check_admin_referer('devdcorev1_connect_go');
    update_option('devdcorev1_connect_started', time(), false);
    $account_url = rtrim((string) apply_filters('devdcorev1_account_url', 'https://devdome.com'), '/');
    $url = $account_url . '/connect/?' . http_build_query(array(
        'site'   => (string) wp_parse_url(home_url(), PHP_URL_HOST),
        'return' => admin_url('admin.php?page=' . (defined('DEVDCOREV1_TOOLS_MENU_SLUG') ? DEVDCOREV1_TOOLS_MENU_SLUG : 'devdome-tools')),
        'state'  => wp_create_nonce('devdcorev1_hub_connect'),
    ));
    wp_redirect($url); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- fixed first-party host, never user input.
    exit;
}
add_action('admin_post_devdcorev1_connect_go', 'devdcorev1_hub_handle_connect_go');

/**
 * Handle the hub Disconnect: unlink the site from the account server-side (token-authenticated;
 * the site token never leaves WordPress), then clear every local connect artifact so the
 * verified state flips to disconnected everywhere.
 */
function devdcorev1_hub_handle_account()
{
    if (empty($_POST['devdcorev1_disconnect']) || !current_user_can('manage_options')) {
        return;
    }
    check_admin_referer('devdcorev1_account', '_ddacct');
    update_option('devdcorev1_account_connected', 0);
    $site  = (string) get_option('devdcorev1_site_id', '');
    $token = (string) get_option('devdcorev1_site_token', '');
    if ($site !== '' && $token !== '') {
        wp_remote_post('https://api.devdome.com/plugin/disconnect', array(
            'timeout' => 10,
            'headers' => array('Content-Type' => 'application/json'),
            'body'    => wp_json_encode(array('site' => $site, 'token' => $token)),
        ));
    }
    delete_option('devdcorev1_conn_state');
    delete_transient('devdcorev1_conn_checked');
    delete_option('devdcorev1_connected_at');
    delete_option('devdcorev1_account_email');
    delete_option('devdcorev1_connect_started');
    delete_option('devdcorev1_hub_connect_dismissed'); // the connect card should reappear
    devdcorev1_connection_state(true); // re-verify now so the UI flips immediately
    wp_safe_redirect(add_query_arg(
        array('page' => DEVDCOREV1_TOOLS_MENU_SLUG, 'ddacct' => 'disconnected'),
        admin_url('admin.php')
    ));
    exit;
}
add_action('admin_init', 'devdcorev1_hub_handle_account');
