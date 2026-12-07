<?php
/**
 * Plugin Name: Emayler Mail
 * Plugin URI: https://emayler.com/
 * Description: Connects your site domain to Emayler mailboxes. Create the domain, see the DNS records to publish, and create mailboxes with generated passwords. This is not SMTP for WordPress transactional mail.
 * Version: 0.1.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Emayler
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: emayler-mail
 *
 * @package EmaylerMail
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('EMAYLER_MAIL_VERSION')) {
    define('EMAYLER_MAIL_VERSION', '0.1.0');
}

function emayler_mail_load_textdomain() {
    load_plugin_textdomain('emayler-mail', false, dirname(plugin_basename(__FILE__)) . '/languages');
}
add_action('plugins_loaded', 'emayler_mail_load_textdomain');

function emayler_mail_default_api_base_url() {
    return 'https://api.emayler.com';
}

function emayler_mail_default_domain() {
    $host = wp_parse_url(site_url(), PHP_URL_HOST);
    if (is_string($host) && $host !== '') {
        return strtolower($host);
    }
    return '';
}

function emayler_mail_generate_idempotency_key($prefix) {
    if (function_exists('wp_generate_uuid4')) {
        return $prefix . '-' . wp_generate_uuid4();
    }
    return uniqid($prefix . '-', true);
}

function emayler_mail_configured_domain() {
    $saved = get_option('emayler_mail_domain', '');
    if (is_string($saved) && trim($saved) !== '') {
        return strtolower(trim($saved));
    }
    return emayler_mail_default_domain();
}

function emayler_mail_sanitize_api_base_url($value) {
    $value = is_string($value) ? trim($value) : '';
    if ($value === '') {
        return emayler_mail_default_api_base_url();
    }
    $url = esc_url_raw($value);
    if ($url === '') {
        return emayler_mail_default_api_base_url();
    }
    $scheme = wp_parse_url($url, PHP_URL_SCHEME);
    if (!is_string($scheme) || $scheme === '') {
        $url = esc_url_raw('https://' . $url);
    }
    return rtrim($url, '/');
}

function emayler_mail_sanitize_api_key($value) {
    $value = is_string($value) ? trim(sanitize_text_field($value)) : '';
    if ($value === '') {
        $existing = get_option('emayler_mail_api_key', '');
        return is_string($existing) ? $existing : '';
    }
    return $value;
}

function emayler_mail_is_valid_domain($value) {
    return is_string($value) && preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $value) === 1;
}

function emayler_mail_sanitize_domain($value) {
    $value = is_string($value) ? strtolower(trim($value)) : '';
    if ($value !== '' && strpos($value, '://') !== false) {
        $host = wp_parse_url($value, PHP_URL_HOST);
        if (is_string($host) && $host !== '') {
            $value = strtolower($host);
        }
    }
    $parts = explode('/', $value);
    $value = $parts[0];
    $parts = explode(':', $value);
    $value = rtrim($parts[0], '.');
    $value = sanitize_text_field($value);
    if (emayler_mail_is_valid_domain($value)) {
        return $value;
    }
    $previous = get_option('emayler_mail_domain', '');
    if (emayler_mail_is_valid_domain($previous)) {
        return $previous;
    }
    return emayler_mail_default_domain();
}

function emayler_mail_register_settings() {
    register_setting('emayler_mail_settings', 'emayler_mail_api_base_url', array(
        'type' => 'string',
        'sanitize_callback' => 'emayler_mail_sanitize_api_base_url',
        'default' => emayler_mail_default_api_base_url(),
    ));
    register_setting('emayler_mail_settings', 'emayler_mail_api_key', array(
        'type' => 'string',
        'sanitize_callback' => 'emayler_mail_sanitize_api_key',
        'default' => '',
    ));
    register_setting('emayler_mail_settings', 'emayler_mail_domain', array(
        'type' => 'string',
        'sanitize_callback' => 'emayler_mail_sanitize_domain',
        'default' => emayler_mail_default_domain(),
    ));

    add_settings_section('emayler_mail_main', esc_html__('Emayler connection', 'emayler-mail'), 'emayler_mail_settings_section_text', 'emayler_mail_settings_page');
    add_settings_field('emayler_mail_api_base_url', esc_html__('API base URL', 'emayler-mail'), 'emayler_mail_field_api_base_url', 'emayler_mail_settings_page', 'emayler_mail_main');
    add_settings_field('emayler_mail_api_key', esc_html__('API key', 'emayler-mail'), 'emayler_mail_field_api_key', 'emayler_mail_settings_page', 'emayler_mail_main');
    add_settings_field('emayler_mail_domain', esc_html__('Domain to connect', 'emayler-mail'), 'emayler_mail_field_domain', 'emayler_mail_settings_page', 'emayler_mail_main');
}
add_action('admin_init', 'emayler_mail_register_settings');

function emayler_mail_settings_section_text() {
    echo '<p>' . esc_html__('These values are stored in this site database and used only for requests from this plugin to the Emayler API.', 'emayler-mail') . '</p>';
}

function emayler_mail_field_api_base_url() {
    $value = get_option('emayler_mail_api_base_url', emayler_mail_default_api_base_url());
    if (!is_string($value) || $value === '') {
        $value = emayler_mail_default_api_base_url();
    }
    echo '<input type="url" class="regular-text" name="emayler_mail_api_base_url" id="emayler_mail_api_base_url" value="' . esc_attr($value) . '" />';
}

function emayler_mail_field_api_key() {
    $has_key = (string) get_option('emayler_mail_api_key', '') !== '';
    $placeholder = $has_key ? '••••••••••••••••' : '';
    echo '<input type="password" class="regular-text" name="emayler_mail_api_key" id="emayler_mail_api_key" value="" placeholder="' . esc_attr($placeholder) . '" autocomplete="off" />';
    if ($has_key) {
        echo '<p class="description">' . esc_html__('A key is saved. Leave this blank to keep it, or paste a new key to replace it.', 'emayler-mail') . '</p>';
    } else {
        echo '<p class="description">' . esc_html__('Paste an organisation scoped API key (emk_...) with the write scope. The write scope is needed to create domains and mailboxes.', 'emayler-mail') . '</p>';
    }
}

function emayler_mail_field_domain() {
    echo '<input type="text" class="regular-text" name="emayler_mail_domain" id="emayler_mail_domain" value="' . esc_attr(emayler_mail_configured_domain()) . '" />';
    echo '<p class="description">' . esc_html__('The domain that receives mail in a mailbox. Defaults to the host of this site.', 'emayler-mail') . '</p>';
}

function emayler_mail_admin_menu() {
    add_menu_page(esc_html__('Emayler Mail', 'emayler-mail'), esc_html__('Emayler Mail', 'emayler-mail'), 'manage_options', 'emayler-mail', 'emayler_mail_render_main_page', 'dashicons-email-alt2', 58);
    add_options_page(esc_html__('Emayler Mail', 'emayler-mail'), esc_html__('Emayler Mail', 'emayler-mail'), 'manage_options', 'emayler-mail-settings', 'emayler_mail_render_settings_page');
}
add_action('admin_menu', 'emayler_mail_admin_menu');

function emayler_mail_plugin_action_links($links) {
    $links[] = '<a href="' . esc_url(admin_url('admin.php?page=emayler-mail')) . '">' . esc_html__('Open Emayler Mail', 'emayler-mail') . '</a>';
    return $links;
}
add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'emayler_mail_plugin_action_links');

function emayler_mail_set_notice($type, $message) {
    set_transient('emayler_mail_notice_' . get_current_user_id(), array('type' => $type, 'message' => $message), 120);
}

function emayler_mail_one_time_password_transient_key() {
    return 'emayler_mail_one_time_password_' . get_current_user_id();
}

function emayler_mail_admin_notices() {
    if (!current_user_can('manage_options')) {
        return;
    }
    $key = 'emayler_mail_notice_' . get_current_user_id();
    $notice = get_transient($key);
    if (!is_array($notice) || !isset($notice['message'])) {
        return;
    }
    delete_transient($key);
    $type = isset($notice['type']) && $notice['type'] === 'success' ? 'success' : 'error';
    echo '<div class="notice notice-' . esc_attr($type) . ' is-dismissible"><p>' . esc_html((string) $notice['message']) . '</p></div>';
}
add_action('admin_notices', 'emayler_mail_admin_notices');

function emayler_mail_api_request($method, $path, $body = null, $idempotency_key = '') {
    $api_key = get_option('emayler_mail_api_key', '');
    if (!is_string($api_key) || trim($api_key) === '') {
        return array(
            'ok' => false,
            'status' => 0,
            'data' => null,
            'error' => __('No Emayler API key is saved. Add one under Settings, Emayler Mail, then try again.', 'emayler-mail'),
        );
    }
    $base = get_option('emayler_mail_api_base_url', emayler_mail_default_api_base_url());
    if (!is_string($base) || trim($base) === '') {
        $base = emayler_mail_default_api_base_url();
    }
    $url = rtrim($base, '/') . $path;

    $args = array(
        'method' => $method,
        'timeout' => 20,
        'headers' => array(
            'Authorization' => 'Bearer ' . trim($api_key),
            'Accept' => 'application/json',
        ),
    );
    if (is_string($idempotency_key) && $idempotency_key !== '') {
        $args['headers']['Idempotency-Key'] = $idempotency_key;
    }
    if ($body !== null) {
        $args['headers']['Content-Type'] = 'application/json';
        $args['body'] = wp_json_encode($body);
    }

    $response = wp_remote_request($url, $args);
    if (is_wp_error($response)) {
        return array(
            'ok' => false,
            'status' => 0,
            'data' => null,
            'error' => sprintf(
                /* translators: %1$s: HTTP method, %2$s: API request path, %3$s: error message. */
                __('Request to the Emayler API failed (%1$s %2$s): %3$s', 'emayler-mail'),
                $method,
                $path,
                $response->get_error_message()
            ),
        );
    }

    $status = (int) wp_remote_retrieve_response_code($response);
    $raw = wp_remote_retrieve_body($response);
    $data = json_decode(is_string($raw) ? $raw : '', true);

    if ($status < 200 || $status >= 300) {
        $detail = '';
        $code = '';
        if (is_array($data)) {
            if (isset($data['detail']) && is_string($data['detail']) && $data['detail'] !== '') {
                $detail = $data['detail'];
            } elseif (isset($data['title']) && is_string($data['title']) && $data['title'] !== '') {
                $detail = $data['title'];
            }
            if (isset($data['code']) && is_string($data['code']) && $data['code'] !== '') {
                $code = $data['code'];
            }
        }
        if ($detail === '') {
            /* translators: %1$s: API request path, %2$d: HTTP status code. */
            $detail = sprintf(__('The Emayler API returned HTTP %2$d for %1$s and sent no problem detail.', 'emayler-mail'), $path, $status);
        }
        if ($code !== '') {
            /* translators: %1$s: error code, %2$d: HTTP status code. */
            $detail .= ' (' . sprintf(__('code: %1$s, HTTP %2$d', 'emayler-mail'), $code, $status) . ')';
        } else {
            /* translators: %d: HTTP status code. */
            $detail .= ' (' . sprintf(__('HTTP %d', 'emayler-mail'), $status) . ')';
        }
        return array('ok' => false, 'status' => $status, 'data' => $data, 'error' => $detail);
    }

    return array('ok' => true, 'status' => $status, 'data' => $data, 'error' => '');
}

function emayler_mail_extract_list($data) {
    if (is_array($data) && isset($data['data']) && is_array($data['data'])) {
        return $data['data'];
    }
    if (is_array($data)) {
        return $data;
    }
    return array();
}

function emayler_mail_clear_cached_domain_id() {
    delete_option('emayler_mail_domain_id');
    delete_option('emayler_mail_domain_id_for');
}
add_action('update_option_emayler_mail_api_key', 'emayler_mail_clear_cached_domain_id');
add_action('update_option_emayler_mail_api_base_url', 'emayler_mail_clear_cached_domain_id');
add_action('update_option_emayler_mail_domain', 'emayler_mail_clear_cached_domain_id');
add_action('add_option_emayler_mail_api_key', 'emayler_mail_clear_cached_domain_id');
add_action('add_option_emayler_mail_api_base_url', 'emayler_mail_clear_cached_domain_id');
add_action('add_option_emayler_mail_domain', 'emayler_mail_clear_cached_domain_id');

function emayler_mail_resolve_domain_id($domain) {
    $stored_id = get_option('emayler_mail_domain_id', '');
    $stored_for = get_option('emayler_mail_domain_id_for', '');
    if (is_string($stored_id) && $stored_id !== '' && is_string($stored_for) && $stored_for === $domain) {
        return array('id' => $stored_id, 'error' => '');
    }
    $response = emayler_mail_api_request('GET', '/v1/domains');
    if (!$response['ok']) {
        return array('id' => '', 'error' => $response['error']);
    }
    foreach (emayler_mail_extract_list($response['data']) as $item) {
        if (is_array($item) && isset($item['id'], $item['name']) && is_string($item['name']) && strtolower($item['name']) === $domain) {
            $id = (string) $item['id'];
            update_option('emayler_mail_domain_id', $id);
            update_option('emayler_mail_domain_id_for', $domain);
            return array('id' => $id, 'error' => '');
        }
    }
    return array('id' => '', 'error' => '');
}

function emayler_mail_format_date($value) {
    if (!is_string($value) || $value === '') {
        return '';
    }
    $timestamp = strtotime($value);
    if ($timestamp === false) {
        return $value;
    }
    return date_i18n('Y-m-d H:i', $timestamp);
}

function emayler_mail_require_admin() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to use Emayler Mail. An administrator who can manage options is required.', 'emayler-mail'));
    }
}

function emayler_mail_render_settings_page() {
    emayler_mail_require_admin();
    ?>
    <div class="wrap">
        <h1><?php echo esc_html__('Emayler Mail settings', 'emayler-mail'); ?></h1>
        <div class="notice notice-warning inline" style="margin-left: 0;">
            <p><strong><?php echo esc_html__('This plugin connects your domain to Emayler mailboxes. It does not send WordPress transactional mail (no SMTP). For transactional email use a dedicated SMTP/transactional setup.', 'emayler-mail'); ?></strong></p>
        </div>
        <p><?php echo esc_html__('After saving, open Emayler Mail from the admin menu to connect the domain, publish the DNS records shown there, and create mailboxes.', 'emayler-mail'); ?> <a href="<?php echo esc_url(admin_url('admin.php?page=emayler-mail')); ?>"><?php echo esc_html__('Open Emayler Mail', 'emayler-mail'); ?></a></p>
        <form method="post" action="<?php echo esc_url(admin_url('options.php')); ?>">
            <?php settings_fields('emayler_mail_settings'); ?>
            <?php do_settings_sections('emayler_mail_settings_page'); ?>
            <?php submit_button(esc_html__('Save settings', 'emayler-mail')); ?>
        </form>
    </div>
    <?php
}

function emayler_mail_connect_handler() {
    emayler_mail_require_admin();
    check_admin_referer('emayler_mail_connect');

    $domain = emayler_mail_configured_domain();
    $redirect = admin_url('admin.php?page=emayler-mail');

    if ($domain === '') {
        emayler_mail_set_notice('error', __('No domain is configured. Set the domain to connect under Settings, Emayler Mail, then try again.', 'emayler-mail'));
        wp_safe_redirect($redirect);
        exit;
    }

    $idempotency_key = isset($_POST['emayler_mail_idempotency_key']) && is_string($_POST['emayler_mail_idempotency_key']) ? sanitize_text_field(wp_unslash($_POST['emayler_mail_idempotency_key'])) : '';
    if ($idempotency_key === '') {
        $idempotency_key = emayler_mail_generate_idempotency_key('emayler-wp-connect');
    }

    $response = emayler_mail_api_request('POST', '/v1/domains', array('name' => $domain), $idempotency_key);

    if (!$response['ok']) {
        $response_data = is_array($response['data']) ? $response['data'] : array();
        $already_exists = ((int) $response['status'] === 409) || (isset($response_data['code']) && $response_data['code'] === 'domain_already_exists');
        if ($already_exists) {
            $lookup = emayler_mail_api_request('GET', '/v1/domains');
            if ($lookup['ok']) {
                foreach (emayler_mail_extract_list($lookup['data']) as $item) {
                    if (!is_array($item) || !isset($item['id'], $item['name']) || !is_string($item['name']) || strtolower($item['name']) !== $domain) {
                        continue;
                    }
                    $existing_id = (is_string($item['id']) || is_int($item['id'])) ? (string) $item['id'] : '';
                    if ($existing_id === '') {
                        continue;
                    }
                    update_option('emayler_mail_domain_id', $existing_id);
                    update_option('emayler_mail_domain_id_for', $domain);
                    /* translators: %s: domain name. */
                    emayler_mail_set_notice('success', sprintf(__('Domain %s is already connected in Emayler. The existing domain was found and its DNS records are shown below.', 'emayler-mail'), $domain));
                    wp_safe_redirect($redirect);
                    exit;
                }
            }
        }
        /* translators: %1$s: domain name, %2$s: error message. */
        emayler_mail_set_notice('error', sprintf(__('Connecting %1$s failed: %2$s', 'emayler-mail'), $domain, $response['error']));
        wp_safe_redirect($redirect);
        exit;
    }

    $data = is_array($response['data']) ? $response['data'] : array();
    if (isset($data['id']) && is_string($data['id']) && $data['id'] !== '') {
        update_option('emayler_mail_domain_id', $data['id']);
        update_option('emayler_mail_domain_id_for', $domain);
    }

    /* translators: %s: domain name. */
    emayler_mail_set_notice('success', sprintf(__('Domain %s is connected in Emayler. Publish the DNS records below at your DNS provider to finish setup.', 'emayler-mail'), $domain));
    wp_safe_redirect($redirect);
    exit;
}
add_action('admin_post_emayler_mail_connect', 'emayler_mail_connect_handler');

function emayler_mail_create_mailbox_handler() {
    emayler_mail_require_admin();
    check_admin_referer('emayler_mail_create_mailbox');

    $redirect = admin_url('admin.php?page=emayler-mail');
    $domain = emayler_mail_configured_domain();

    $raw_local = isset($_POST['emayler_mail_local_part']) ? sanitize_text_field(wp_unslash($_POST['emayler_mail_local_part'])) : '';
    if (strpos($raw_local, '@') !== false) {
        $local_parts = explode('@', $raw_local);
        $raw_local = $local_parts[0];
    }
    $local_part = strtolower(trim($raw_local, " \t\n\r\0\x0B."));

    if ($local_part === '') {
        emayler_mail_set_notice('error', __('Enter the local part of the mailbox address, the part before the @ sign.', 'emayler-mail'));
        wp_safe_redirect($redirect);
        exit;
    }
    if (!preg_match('/^[a-z0-9][a-z0-9._%+\-]*$/', $local_part)) {
        /* translators: %s: the local part entered by the user, the part before the @ sign. */
        emayler_mail_set_notice('error', sprintf(__('"%s" is not a valid local part. Use lowercase letters, numbers, dots, underscores, plus signs, or hyphens, and start with a letter or number.', 'emayler-mail'), $local_part));
        wp_safe_redirect($redirect);
        exit;
    }

    $resolution = emayler_mail_resolve_domain_id($domain);
    if ($resolution['error'] !== '') {
        /* translators: %s: error message. */
        emayler_mail_set_notice('error', sprintf(__('Could not confirm the connected domain in Emayler: %s', 'emayler-mail'), $resolution['error']));
        wp_safe_redirect($redirect);
        exit;
    }
    if ($resolution['id'] === '') {
        /* translators: %s: domain name. */
        emayler_mail_set_notice('error', sprintf(__('Domain %s is not connected in Emayler yet. Use Connect domain on this page first, then create the mailbox.', 'emayler-mail'), $domain));
        wp_safe_redirect($redirect);
        exit;
    }

    $address = $local_part . '@' . $domain;
    $idempotency_key = isset($_POST['emayler_mail_idempotency_key']) && is_string($_POST['emayler_mail_idempotency_key']) ? sanitize_text_field(wp_unslash($_POST['emayler_mail_idempotency_key'])) : '';
    if ($idempotency_key === '') {
        $idempotency_key = emayler_mail_generate_idempotency_key('emayler-wp-mailbox');
    }
    $created = emayler_mail_api_request(
        'POST',
        '/v1/mailboxes',
        array('domain_id' => $resolution['id'], 'local_part' => $local_part),
        $idempotency_key
    );

    if (!$created['ok']) {
        /* translators: %1$s: mailbox address, %2$s: error message. */
        emayler_mail_set_notice('error', sprintf(__('Creating mailbox %1$s failed: %2$s', 'emayler-mail'), $address, $created['error']));
        wp_safe_redirect($redirect);
        exit;
    }

    $created_data = is_array($created['data']) ? $created['data'] : array();
    $mailbox_id = isset($created_data['id']) && is_string($created_data['id']) ? $created_data['id'] : '';
    $created_address = isset($created_data['address']) && is_string($created_data['address']) && $created_data['address'] !== '' ? $created_data['address'] : $address;

    if ($mailbox_id === '') {
        /* translators: %s: mailbox address. */
        emayler_mail_set_notice('error', sprintf(__('Mailbox %s was created, but the Emayler API response did not include a mailbox ID, so no password was set. Set a password for this mailbox from the Emayler dashboard.', 'emayler-mail'), $created_address));
        wp_safe_redirect($redirect);
        exit;
    }

    $password_response = emayler_mail_api_request('POST', '/v1/mailboxes/' . rawurlencode($mailbox_id) . '/password', array('generate' => true));

    if (!$password_response['ok']) {
        /* translators: %1$s: mailbox address, %2$s: error message. */
        emayler_mail_set_notice('error', sprintf(__('Mailbox %1$s was created, but setting its password failed: %2$s Set a password for this mailbox from the Emayler dashboard instead of creating the mailbox again.', 'emayler-mail'), $created_address, $password_response['error']));
        wp_safe_redirect($redirect);
        exit;
    }

    $password_data = is_array($password_response['data']) ? $password_response['data'] : array();
    $generated_password = isset($password_data['password']) && is_string($password_data['password']) ? $password_data['password'] : '';

    if ($generated_password === '') {
        /* translators: %s: mailbox address. */
        emayler_mail_set_notice('error', sprintf(__('Mailbox %s was created, but the Emayler API did not return a generated password. Set a password for this mailbox from the Emayler dashboard.', 'emayler-mail'), $created_address));
        wp_safe_redirect($redirect);
        exit;
    }

    set_transient(emayler_mail_one_time_password_transient_key(), array(
        'address' => $created_address,
        'password' => $generated_password,
        'require_password_change' => !empty($password_data['require_password_change']),
    ), 60);
    wp_safe_redirect($redirect);
    exit;
}
add_action('admin_post_emayler_mail_create_mailbox', 'emayler_mail_create_mailbox_handler');

function emayler_mail_render_main_page($generated = array(), $inline_error = '') {
    emayler_mail_require_admin();

    $one_time_password_key = emayler_mail_one_time_password_transient_key();
    $stored_generated = get_transient($one_time_password_key);
    delete_transient($one_time_password_key);
    if (!is_array($generated) || $generated === array()) {
        $generated = is_array($stored_generated) ? $stored_generated : array();
    }

    $domain = emayler_mail_configured_domain();
    $resolution = $domain !== '' ? emayler_mail_resolve_domain_id($domain) : array('id' => '', 'error' => '');
    $domain_id = $resolution['id'];

    $dns_records = null;
    $dns_error = '';
    $domain_verified = null;
    if ($domain_id !== '') {
        $dns_response = emayler_mail_api_request('GET', '/v1/domains/' . rawurlencode($domain_id) . '/dns');
        if ($dns_response['ok'] && is_array($dns_response['data'])) {
            $dns_records = isset($dns_response['data']['records']) && is_array($dns_response['data']['records']) ? $dns_response['data']['records'] : array();
            if (isset($dns_response['data']['verified']) && is_bool($dns_response['data']['verified'])) {
                $domain_verified = $dns_response['data']['verified'];
            }
        } else {
            if ((int) $dns_response['status'] === 404) {
                emayler_mail_clear_cached_domain_id();
            }
            $dns_error = $dns_response['error'];
        }
    }

    $mailboxes = null;
    $mailboxes_error = '';
    $list_response = emayler_mail_api_request('GET', '/v1/mailboxes');
    if ($list_response['ok']) {
        $mailboxes = emayler_mail_extract_list($list_response['data']);
    } else {
        $mailboxes_error = $list_response['error'];
    }
    ?>
    <div class="wrap">
        <h1><?php echo esc_html__('Emayler Mail', 'emayler-mail'); ?></h1>
        <p><?php echo esc_html__('This plugin connects your domain to Emayler mailboxes. It does not send WordPress transactional mail (no SMTP).', 'emayler-mail'); ?> <a href="<?php echo esc_url(admin_url('options-general.php?page=emayler-mail-settings')); ?>"><?php echo esc_html__('Change connection settings', 'emayler-mail'); ?></a></p>
        <div class="notice notice-warning inline" style="margin-left: 0;">
            <p><strong><?php echo esc_html__('Sending stays off until Emayler approves your organisation. Connecting a domain or creating a mailbox does not enable sending.', 'emayler-mail'); ?></strong> <?php echo esc_html__('Inbound mail works once DNS is published and verified. Do not promise outbound sending until Emayler has approved the organisation for it.', 'emayler-mail'); ?></p>
        </div>

        <?php if (is_string($inline_error) && $inline_error !== '') : ?>
            <div class="notice notice-error inline" style="margin-left: 0;"><p><?php echo esc_html($inline_error); ?></p></div>
        <?php endif; ?>

        <?php if (!empty($generated['password'])) : ?>
            <div class="notice notice-warning inline" style="margin-left: 0;">
                <p><strong><?php echo esc_html__('Copy this password now', 'emayler-mail'); ?></strong></p>
                <p><?php
                /* translators: %s: mailbox address. */
                echo esc_html(sprintf(__('Mailbox %s was created. This generated password is shown only once. Copy it now and give it to the person who will use this mailbox.', 'emayler-mail'), isset($generated['address']) ? (string) $generated['address'] : '')); ?></p>
                <p><code style="font-size: 16px;"><?php echo esc_html((string) $generated['password']); ?></code></p>
                <p><?php echo esc_html__('This plugin does not store this password. The person signing in with it must choose their own password at first login, and mail clients refuse this password until that change is complete.', 'emayler-mail'); ?></p>
            </div>
        <?php endif; ?>

        <h2><?php echo esc_html__('1. Connect domain', 'emayler-mail'); ?></h2>
        <p><?php
        /* translators: %s: domain name to connect, or a message saying none is configured. */
        echo esc_html(sprintf(__('Domain to connect: %s', 'emayler-mail'), $domain !== '' ? $domain : __('none configured', 'emayler-mail'))); ?></p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('emayler_mail_connect'); ?>
            <input type="hidden" name="action" value="emayler_mail_connect" />
            <input type="hidden" name="emayler_mail_idempotency_key" value="<?php echo esc_attr(emayler_mail_generate_idempotency_key('emayler-wp-connect')); ?>" />
            <?php submit_button(esc_html__('Connect domain', 'emayler-mail')); ?>
        </form>

        <?php if ($resolution['error'] !== '') : ?>
            <div class="notice notice-error inline" style="margin-left: 0;"><p><?php
            /* translators: %s: error message. */
            echo esc_html(sprintf(__('Could not load the connected domain from Emayler: %s', 'emayler-mail'), $resolution['error'])); ?></p></div>
        <?php elseif ($domain_id === '') : ?>
            <p><?php echo esc_html__('This domain is not connected in Emayler yet. Use Connect domain above, then publish the DNS records below.', 'emayler-mail'); ?></p>
        <?php endif; ?>

        <?php if (is_array($dns_records)) : ?>
            <h2><?php echo esc_html__('DNS records to publish', 'emayler-mail'); ?></h2>
            <?php if ($domain_verified !== null) : ?>
                <p><?php echo esc_html($domain_verified ? __('Domain verified in Emayler.', 'emayler-mail') : __('Domain not verified yet. Publish the records below, then Emayler checks them in the background.', 'emayler-mail')); ?></p>
            <?php endif; ?>
            <div class="notice notice-warning inline" style="margin-left: 0;">
                <p><strong><?php echo esc_html__('Warning: changing MX affects all mail for the domain, do that deliberately. It redirects where mail for this domain is delivered, including mailboxes that are not in Emayler.', 'emayler-mail'); ?></strong></p>
            </div>
            <?php if (count($dns_records) === 0) : ?>
                <p><?php echo esc_html__('Emayler returned no DNS records for this domain yet.', 'emayler-mail'); ?></p>
            <?php else : ?>
                <table class="widefat striped" style="max-width: 960px;">
                    <thead>
                        <tr>
                            <th scope="col"><?php echo esc_html__('Type', 'emayler-mail'); ?></th>
                            <th scope="col"><?php echo esc_html__('Name', 'emayler-mail'); ?></th>
                            <th scope="col"><?php echo esc_html__('Expected value', 'emayler-mail'); ?></th>
                            <th scope="col"><?php echo esc_html__('Found now', 'emayler-mail'); ?></th>
                            <th scope="col"><?php echo esc_html__('Status', 'emayler-mail'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($dns_records as $record) : ?>
                        <?php if (!is_array($record)) { continue; } ?>
                        <tr>
                            <td><?php echo esc_html(isset($record['record_type']) ? (string) $record['record_type'] : ''); ?></td>
                            <td><?php echo esc_html(isset($record['name']) ? (string) $record['name'] : ''); ?></td>
                            <td><?php echo esc_html(isset($record['expected']) ? (string) $record['expected'] : ''); ?></td>
                            <td><?php echo esc_html(isset($record['observed']) && is_string($record['observed']) && $record['observed'] !== '' ? $record['observed'] : __('Not found yet', 'emayler-mail')); ?></td>
                            <td>
                                <?php if (!empty($record['ok'])) : ?>
                                    <?php echo esc_html__('OK', 'emayler-mail'); ?>
                                <?php elseif (isset($record['fix_message']) && is_string($record['fix_message']) && $record['fix_message'] !== '') : ?>
                                    <?php echo esc_html($record['fix_message']); ?>
                                <?php elseif (isset($record['error_code']) && is_string($record['error_code']) && $record['error_code'] !== '') : ?>
                                    <?php echo esc_html($record['error_code']); ?>
                                <?php else : ?>
                                    <?php echo esc_html(__('Not correct yet', 'emayler-mail')); ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        <?php elseif ($dns_error !== '') : ?>
            <div class="notice notice-error inline" style="margin-left: 0;"><p><?php
            /* translators: %s: error message. */
            echo esc_html(sprintf(__('Could not load DNS records from Emayler: %s', 'emayler-mail'), $dns_error)); ?></p></div>
        <?php endif; ?>

        <h2><?php echo esc_html__('2. Create mailbox', 'emayler-mail'); ?></h2>
        <?php if ($domain_id === '') : ?>
            <p><?php echo esc_html__('Connect the domain first using step 1. A mailbox can only be created on a connected domain.', 'emayler-mail'); ?></p>
        <?php endif; ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('emayler_mail_create_mailbox'); ?>
            <input type="hidden" name="action" value="emayler_mail_create_mailbox" />
            <input type="hidden" name="emayler_mail_idempotency_key" value="<?php echo esc_attr(emayler_mail_generate_idempotency_key('emayler-wp-mailbox')); ?>" />
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="emayler_mail_local_part"><?php echo esc_html__('Local part', 'emayler-mail'); ?></label></th>
                    <td>
                        <input type="text" class="regular-text" name="emayler_mail_local_part" id="emayler_mail_local_part" value="" autocomplete="off" />
                        <span>@<?php echo esc_html($domain); ?></span>
                        <p class="description"><?php echo esc_html__('A generated password will be requested from Emayler and shown once on this page after creation. Copy it then. The mailbox owner must change it at first login.', 'emayler-mail'); ?></p>
                    </td>
                </tr>
            </table>
            <?php submit_button(esc_html__('Create mailbox', 'emayler-mail')); ?>
        </form>

        <h2><?php echo esc_html__('Mailboxes for this domain', 'emayler-mail'); ?></h2>
        <?php if ($mailboxes_error !== '') : ?>
            <div class="notice notice-error inline" style="margin-left: 0;"><p><?php
            /* translators: %s: error message. */
            echo esc_html(sprintf(__('Could not load mailboxes from Emayler: %s', 'emayler-mail'), $mailboxes_error)); ?></p></div>
        <?php elseif (is_array($mailboxes)) : ?>
            <?php $shown = 0; ?>
            <table class="widefat striped" style="max-width: 720px;">
                <thead>
                    <tr>
                        <th scope="col"><?php echo esc_html__('Address', 'emayler-mail'); ?></th>
                        <th scope="col"><?php echo esc_html__('Created', 'emayler-mail'); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($mailboxes as $mailbox) : ?>
                    <?php
                    if (!is_array($mailbox)) { continue; }
                    $mailbox_address = isset($mailbox['address']) && is_string($mailbox['address']) ? $mailbox['address'] : '';
                    if ($mailbox_address === '') { continue; }
                    $at_pos = strrpos($mailbox_address, '@');
                    $mailbox_domain = $at_pos === false ? '' : strtolower(substr($mailbox_address, $at_pos + 1));
                    if ($mailbox_domain !== $domain) { continue; }
                    $shown++;
                    ?>
                    <tr>
                        <td><?php echo esc_html($mailbox_address); ?></td>
                        <td><?php echo esc_html(emayler_mail_format_date(isset($mailbox['created_at']) ? $mailbox['created_at'] : '')); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php if ($shown === 0) : ?>
                <p><?php echo esc_html__('No mailboxes exist for this domain yet.', 'emayler-mail'); ?></p>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php
}