<?php
/**
 * Emayler WHMCS provisioning module.
 *
 * File location in WHMCS: modules/provisioning/emayler/emayler.php
 *
 * Provisioning model used today:
 * - One WHMCS service maps to one customer-owned Emayler organization.
 * - The service custom field named "Emayler API Key" holds a write-scoped
 *   API key (prefix emk_) created by that customer in their own Emayler
 *   organization. That per-customer emk_ flow is unchanged and still creates
 *   domains and mailboxes, terminates, and changes the primary password.
 * - Optional partner mode (prefix emp_live_) sits alongside that flow. A
 *   partner key is used only for the Test Connection call to
 *   GET /v1/partners/me and for organization suspend and unsuspend when the
 *   service also carries an Emayler Organization ID custom field (org_...).
 *   Partner mode does not create organizations in this module.
 * - Create adds the service domain and the primary mailbox (plus numbered
 *   mailboxes up to Mailbox Count). It does not enable sending.
 * - Sending stays off until Emayler approves the organization.
 *
 * WHMCS module settings (in function order, stored as configoption1 to 5):
 * 1. API Base URL
 * 2. Primary Mailbox
 * 3. Mailbox Count
 * 4. Emayler API Key (fallback only. See README. Leave empty in the normal
 *    per-customer flow so a service cannot silently use the wrong org key.)
 * 5. Emayler Partner Key (optional, prefix emp_live_. Used only for the
 *    GET /v1/partners/me Test Connection call and for suspend and unsuspend
 *    with an Emayler Organization ID custom field. Leave empty unless
 *    partner mode is configured.)
 *
 * Configurable options named "Primary Mailbox" and "Mailbox Count", when a
 * product defines them, take precedence over the module settings above.
 */

function emayler_MetaData()
{
    return array('DisplayName' => 'Emayler', 'APIVersion' => '1.1', 'RequiresServer' => false);
}

function emayler_ConfigOptions()
{
    return array(
        'API Base URL' => array(
            'FriendlyName' => 'API Base URL',
            'Type' => 'text',
            'Size' => '40',
            'Description' => 'Base URL of the Emayler API. Default: https://api.emayler.com',
            'DefaultValue' => 'https://api.emayler.com',
        ),
        'Primary Mailbox' => array(
            'FriendlyName' => 'Primary Mailbox',
            'Type' => 'text',
            'Size' => '25',
            'Description' => 'Local part for the primary mailbox, for example hello for hello@yourdomain.com. Default: hello',
            'DefaultValue' => 'hello',
        ),
        'Mailbox Count' => array(
            'FriendlyName' => 'Mailbox Count',
            'Type' => 'text',
            'Size' => '5',
            'Description' => 'Number of mailboxes to create. The primary mailbox is number 1. Extra mailboxes are numbered, for example hello2 and hello3. Default: 1',
            'DefaultValue' => '1',
        ),
        'Emayler API Key' => array(
            'FriendlyName' => 'Emayler API Key',
            'Type' => 'password',
            'Size' => '40',
            'Description' => 'Fallback only. Leave empty in the normal per-customer flow and put each customer key in the service custom field named Emayler API Key. A service custom field always wins over this setting. This setting exists so the product level Test Connection button has a key to test with.',
            'DefaultValue' => '',
        ),
        'Emayler Partner Key' => array(
            'FriendlyName' => 'Emayler Partner Key',
            'Type' => 'password',
            'Size' => '40',
            'Description' => 'Optional partner key (emp_live_...). Used only for Test Connection via GET /v1/partners/me and for Suspend Account and Unsuspend Account together with the Emayler Organization ID service custom field. Leave empty in the normal per-customer emk_ flow. A service custom field named Emayler Partner Key, the server password when it starts with emp_live_, or an emp_live_ value in the Emayler API Key setting also works.',
            'DefaultValue' => '',
        ),
    );
}

function emayler_TrimString($value)
{
    if (!is_scalar($value)) {
        return '';
    }
    if (is_bool($value)) {
        return $value ? '1' : '';
    }
    return trim((string) $value);
}

function emayler_Escape($value)
{
    if (is_array($value) || is_object($value)) {
        return '';
    }
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function emayler_SanitizeLocalPart($value, $fallback)
{
    $value = emayler_TrimString($value);
    $atPos = strpos($value, '@');
    if ($atPos !== false) {
        $value = substr($value, 0, $atPos);
    }
    $value = strtolower(trim($value));
    $clean = preg_replace('/[^a-z0-9._-]+/', '', $value);
    if (!is_string($clean)) {
        $clean = '';
    }
    $clean = trim($clean, '.');
    if ($clean !== '') {
        return $clean;
    }
    $fallback = emayler_TrimString($fallback);
    $atPos = strpos($fallback, '@');
    if ($atPos !== false) {
        $fallback = substr($fallback, 0, $atPos);
    }
    $fallback = strtolower(trim($fallback));
    $cleanFallback = preg_replace('/[^a-z0-9._-]+/', '', $fallback);
    if (!is_string($cleanFallback)) {
        $cleanFallback = '';
    }
    $cleanFallback = trim($cleanFallback, '.');
    if ($cleanFallback !== '') {
        return $cleanFallback;
    }
    return 'hello';
}

function emayler_GetConfigurableOption($params, $name)
{
    if (!isset($params['configoptions']) || !is_array($params['configoptions'])) {
        return '';
    }
    $options = $params['configoptions'];
    if (array_key_exists($name, $options)) {
        return emayler_TrimString($options[$name]);
    }
    foreach ($options as $key => $value) {
        if (is_string($key) && strcasecmp(trim($key), $name) === 0) {
            return emayler_TrimString($value);
        }
    }
    return '';
}

function emayler_GetCustomField($params, $name)
{
    if (!isset($params['customfields']) || !is_array($params['customfields'])) {
        return '';
    }
    $fields = $params['customfields'];
    foreach ($fields as $key => $value) {
        if (is_string($key) && strcasecmp(trim($key), $name) === 0) {
            return emayler_TrimString($value);
        }
    }
    if (stripos($name, 'partner') !== false) {
        foreach ($fields as $value) {
            $candidate = emayler_TrimString($value);
            if (strpos($candidate, 'emp_live_') === 0) {
                return $candidate;
            }
        }
    }
    if (stripos($name, 'organization') !== false || stripos($name, 'org_id') !== false) {
        foreach ($fields as $value) {
            $candidate = emayler_TrimString($value);
            if (strpos($candidate, 'org_') === 0) {
                return $candidate;
            }
        }
    }
    if (stripos($name, 'api key') !== false) {
        foreach ($fields as $value) {
            $candidate = emayler_TrimString($value);
            if (strpos($candidate, 'emk_') === 0) {
                return $candidate;
            }
        }
    }
    return '';
}

function emayler_LoadSettings($params)
{
    if (!is_array($params)) {
        $params = array();
    }

    $baseUrl = 'https://api.emayler.com';
    $fromConfigurable = emayler_GetConfigurableOption($params, 'API Base URL');
    if ($fromConfigurable !== '') {
        $baseUrl = $fromConfigurable;
    } elseif (isset($params['configoption1'])) {
        $candidate = emayler_TrimString($params['configoption1']);
        if ($candidate !== '') {
            $baseUrl = $candidate;
        }
    }
    if ($baseUrl === 'https://api.emayler.com' && isset($params['serverhostname'])) {
        $candidate = emayler_TrimString($params['serverhostname']);
        if (strpos($candidate, 'http') === 0) {
            $baseUrl = $candidate;
        }
    }
    $baseUrl = rtrim(trim($baseUrl), '/');
    if ($baseUrl === '') {
        $baseUrl = 'https://api.emayler.com';
    }

    $apiKey = emayler_GetCustomField($params, 'Emayler API Key');
    if ($apiKey === '') {
        $apiKey = emayler_GetConfigurableOption($params, 'Emayler API Key');
    }
    if ($apiKey === '' && isset($params['configoption4'])) {
        $apiKey = emayler_TrimString($params['configoption4']);
    }
    if ($apiKey === '' && isset($params['serverpassword'])) {
        $candidate = emayler_TrimString($params['serverpassword']);
        if (strpos($candidate, 'emk_') === 0) {
            $apiKey = $candidate;
        }
    }

    $partnerKey = emayler_GetCustomField($params, 'Emayler Partner Key');
    if ($partnerKey === '') {
        $partnerKey = emayler_GetConfigurableOption($params, 'Emayler Partner Key');
    }
    if ($partnerKey === '' && isset($params['configoption5'])) {
        $partnerKey = emayler_TrimString($params['configoption5']);
    }
    if ($partnerKey === '' && strpos($apiKey, 'emp_live_') === 0) {
        $partnerKey = $apiKey;
    }
    if ($partnerKey === '' && isset($params['serverpassword'])) {
        $candidate = emayler_TrimString($params['serverpassword']);
        if (strpos($candidate, 'emp_live_') === 0) {
            $partnerKey = $candidate;
        }
    }
    if ($partnerKey === '' && isset($params['partner_key'])) {
        $partnerKey = emayler_TrimString($params['partner_key']);
    }
    if ($partnerKey === '' && isset($params['partner_api_key'])) {
        $partnerKey = emayler_TrimString($params['partner_api_key']);
    }

    $organizationId = emayler_GetCustomField($params, 'Emayler Organization ID');
    if ($organizationId === '') {
        $organizationId = emayler_GetCustomField($params, 'Emayler Org ID');
    }
    if ($organizationId === '') {
        $organizationId = emayler_GetConfigurableOption($params, 'Emayler Organization ID');
    }
    if ($organizationId === '') {
        $organizationId = emayler_GetConfigurableOption($params, 'Organization ID');
    }
    if ($organizationId === '' && isset($params['org_id'])) {
        $organizationId = emayler_TrimString($params['org_id']);
    }
    if ($organizationId === '' && isset($params['organization_id'])) {
        $organizationId = emayler_TrimString($params['organization_id']);
    }
    if ($organizationId === '' && isset($params['emayler_org_id'])) {
        $organizationId = emayler_TrimString($params['emayler_org_id']);
    }
    if ($organizationId === '' && isset($params['organizationId'])) {
        $organizationId = emayler_TrimString($params['organizationId']);
    }

    $primaryMailbox = emayler_GetConfigurableOption($params, 'Primary Mailbox');
    if ($primaryMailbox === '') {
        $primaryMailbox = emayler_GetConfigurableOption($params, 'Primary Mailbox Local Part');
    }
    if ($primaryMailbox === '') {
        $primaryMailbox = emayler_GetCustomField($params, 'Primary Mailbox');
    }
    if ($primaryMailbox === '' && isset($params['configoption2'])) {
        $primaryMailbox = emayler_TrimString($params['configoption2']);
    }
    if ($primaryMailbox === '') {
        $primaryMailbox = 'hello';
    }
    $primaryMailbox = emayler_SanitizeLocalPart($primaryMailbox, 'hello');

    $mailboxCountRaw = emayler_GetConfigurableOption($params, 'Mailbox Count');
    if ($mailboxCountRaw === '') {
        $mailboxCountRaw = emayler_GetCustomField($params, 'Mailbox Count');
    }
    if ($mailboxCountRaw === '' && isset($params['configoption3'])) {
        $mailboxCountRaw = emayler_TrimString($params['configoption3']);
    }
    if ($mailboxCountRaw === '') {
        $mailboxCountRaw = '1';
    }
    $mailboxCount = intval($mailboxCountRaw);
    if ($mailboxCount < 1) {
        $mailboxCount = 1;
    }
    if ($mailboxCount > 50) {
        $mailboxCount = 50;
    }

    $domain = '';
    if (isset($params['domain'])) {
        $domain = rtrim(strtolower(emayler_TrimString($params['domain'])), '.');
    }

    $serviceId = '';
    if (isset($params['serviceid'])) {
        $serviceId = emayler_TrimString($params['serviceid']);
    }
    if ($serviceId === '' && isset($params['serviceId'])) {
        $serviceId = emayler_TrimString($params['serviceId']);
    }
    if ($serviceId === '' && isset($params['pid'])) {
        $serviceId = emayler_TrimString($params['pid']);
    }

    return array(
        'base_url' => $baseUrl,
        'api_key' => $apiKey,
        'partner_key' => $partnerKey,
        'partner_api_key' => $partnerKey,
        'organization_id' => $organizationId,
        'org_id' => $organizationId,
        'emayler_org_id' => $organizationId,
        'primary_mailbox' => $primaryMailbox,
        'mailbox_count' => $mailboxCount,
        'domain' => $domain,
        'service_id' => $serviceId,
    );
}

function emayler_MissingApiKeyMessage()
{
    return 'No Emayler API Key was found for this service. Paste a write-scoped API key (emk_...) for the customer Emayler organization into the service custom field named Emayler API Key, then retry. A read-only key cannot provision domains or mailboxes.';
}

function emayler_IsPartnerKey($value)
{
    return strpos(emayler_TrimString($value), 'emp_live_') === 0;
}

function emayler_PartnerKeyFromSettings($settings)
{
    if (is_array($settings)) {
        if (isset($settings['partner_key']) && emayler_IsPartnerKey($settings['partner_key'])) {
            return emayler_TrimString($settings['partner_key']);
        }
        if (isset($settings['partner_api_key']) && emayler_IsPartnerKey($settings['partner_api_key'])) {
            return emayler_TrimString($settings['partner_api_key']);
        }
        if (isset($settings['api_key']) && emayler_IsPartnerKey($settings['api_key'])) {
            return emayler_TrimString($settings['api_key']);
        }
    }
    return '';
}

function emayler_OrganizationIdFromSettings($settings)
{
    if (is_array($settings)) {
        foreach (array('organization_id', 'org_id', 'emayler_org_id') as $key) {
            if (isset($settings[$key])) {
                $candidate = emayler_TrimString($settings[$key]);
                if ($candidate !== '') {
                    return $candidate;
                }
            }
        }
    }
    return '';
}

function emayler_PartnerSettings($settings)
{
    $partnerSettings = is_array($settings) ? $settings : array();
    $partnerSettings['api_key'] = emayler_PartnerKeyFromSettings($settings);
    return $partnerSettings;
}

function emayler_IdempotencyKey($settings, $action, $extra)
{
    $serviceId = '';
    if (isset($settings['service_id'])) {
        $serviceId = emayler_TrimString($settings['service_id']);
    }
    if ($serviceId === '' && isset($settings['domain'])) {
        $serviceId = emayler_TrimString($settings['domain']);
    }
    if ($serviceId === '') {
        $serviceId = 'unknown';
    }
    $raw = $serviceId . '|' . $action . '|' . $extra;
    $cleanService = preg_replace('/[^A-Za-z0-9_-]+/', '-', $serviceId);
    if (!is_string($cleanService) || $cleanService === '') {
        $cleanService = 'service';
    }
    $cleanAction = preg_replace('/[^A-Za-z0-9_-]+/', '-', $action);
    if (!is_string($cleanAction) || $cleanAction === '') {
        $cleanAction = 'action';
    }
    return 'whmcs-' . $cleanService . '-' . $cleanAction . '-' . substr(sha1($raw), 0, 20);
}

function emayler_HttpRequest($method, $url, $apiKey, $body, $extraHeaders)
{
    $bodyJson = null;
    if (is_array($body)) {
        $encoded = json_encode($body);
        if ($encoded !== false) {
            $bodyJson = $encoded;
        }
    }

    $headers = array(
        'Authorization: Bearer ' . $apiKey,
        'Accept: application/json',
    );
    if ($bodyJson !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    if (is_array($extraHeaders)) {
        foreach ($extraHeaders as $header) {
            $header = emayler_TrimString($header);
            if ($header !== '') {
                $headers[] = $header;
            }
        }
    }

    $status = 0;
    $responseBody = '';
    $error = '';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_USERAGENT, 'WHMCS-Emayler-Provisioning');
        if ($bodyJson !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $bodyJson);
        }
        $response = curl_exec($ch);
        if ($response === false) {
            $error = curl_error($ch);
            curl_close($ch);
            $message = 'Could not reach the Emayler API. Check the API Base URL in the module settings and that this WHMCS server can reach the API.';
            if (trim($error) !== '') {
                $message .= ' Curl error: ' . trim($error);
            }
            return array(
                'ok' => false,
                'status' => 0,
                'body' => '',
                'data' => null,
                'error' => $message,
            );
        }
        $status = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
        curl_close($ch);
        $responseBody = (string) $response;
    } else {
        $context = stream_context_create(array(
            'http' => array(
                'method' => $method,
                'header' => implode("\r\n", $headers) . "\r\n",
                'content' => ($bodyJson === null ? '' : $bodyJson),
                'ignore_errors' => true,
                'timeout' => 30,
            ),
        ));
        $response = @file_get_contents($url, false, $context);
        if (isset($http_response_header) && is_array($http_response_header) && count($http_response_header) > 0) {
            $parts = explode(' ', $http_response_header[0]);
            if (isset($parts[1])) {
                $status = intval($parts[1]);
            }
        }
        if ($response === false) {
            $message = 'Could not reach the Emayler API. Check the API Base URL in the module settings and that this WHMCS server can reach the API. Installing the PHP curl extension is recommended.';
            return array(
                'ok' => false,
                'status' => $status,
                'body' => '',
                'data' => null,
                'error' => $message,
            );
        }
        $responseBody = (string) $response;
    }

    $decoded = null;
    if (trim($responseBody) !== '') {
        $decoded = json_decode($responseBody, true);
    }

    return array(
        'ok' => ($status >= 200 && $status < 300),
        'status' => $status,
        'body' => $responseBody,
        'data' => $decoded,
        'error' => $error,
    );
}

function emayler_ApiCall($settings, $method, $path, $body, $idempotencyKey)
{
    $baseUrl = 'https://api.emayler.com';
    $apiKey = '';
    if (isset($settings['base_url'])) {
        $baseUrl = emayler_TrimString($settings['base_url']);
    }
    if (isset($settings['api_key'])) {
        $apiKey = emayler_TrimString($settings['api_key']);
    }
    $extraHeaders = array();
    $key = emayler_TrimString($idempotencyKey);
    if ($key !== '') {
        $extraHeaders[] = 'Idempotency-Key: ' . $key;
    }
    return emayler_HttpRequest($method, $baseUrl . $path, $apiKey, $body, $extraHeaders);
}

function emayler_IsSuccessResult($result)
{
    if (!is_array($result) || !isset($result['status'])) {
        return false;
    }
    $status = intval($result['status']);
    return ($status >= 200 && $status < 300);
}

function emayler_ProblemDetail($result, $context)
{
    $status = 0;
    $transportError = '';
    $bodyText = '';
    $data = null;
    if (is_array($result)) {
        if (isset($result['status'])) {
            $status = intval($result['status']);
        }
        if (isset($result['error'])) {
            $transportError = emayler_TrimString($result['error']);
        }
        if (isset($result['body'])) {
            $bodyText = emayler_TrimString($result['body']);
        }
        if (array_key_exists('data', $result)) {
            $data = $result['data'];
        }
    }

    $message = $context;
    if ($status > 0) {
        $message .= ' (HTTP ' . $status . ')';
    }

    if ($transportError !== '') {
        return $message . ': ' . $transportError;
    }

    if (is_array($data)) {
        $parts = array();
        if (isset($data['code'])) {
            $code = emayler_TrimString($data['code']);
            if ($code !== '') {
                $parts[] = '[' . $code . ']';
            }
        }
        $title = '';
        $detail = '';
        if (isset($data['title'])) {
            $title = emayler_TrimString($data['title']);
        }
        if (isset($data['detail'])) {
            $detail = emayler_TrimString($data['detail']);
        }
        if ($title !== '' && $detail !== '' && $title !== $detail) {
            $parts[] = $title . ': ' . $detail;
        } elseif ($detail !== '') {
            $parts[] = $detail;
        } elseif ($title !== '') {
            $parts[] = $title;
        }
        if (isset($data['errors']) && is_array($data['errors']) && count($data['errors']) > 0) {
            $encodedErrors = json_encode($data['errors']);
            if ($encodedErrors !== false) {
                $parts[] = $encodedErrors;
            }
        }
        if (count($parts) > 0) {
            return $message . ': ' . implode(' ', $parts);
        }
    }

    if ($bodyText !== '') {
        return $message . ': ' . substr($bodyText, 0, 300);
    }

    return $message . ': no details were returned. Check the API Base URL and the API key for this service, then retry.';
}

function emayler_ExtractList($data)
{
    if (!is_array($data)) {
        return array();
    }
    if (isset($data['domains']) && is_array($data['domains'])) {
        return $data['domains'];
    }
    if (isset($data['mailboxes']) && is_array($data['mailboxes'])) {
        return $data['mailboxes'];
    }
    if (isset($data['items']) && is_array($data['items'])) {
        return $data['items'];
    }
    if (isset($data['data']) && is_array($data['data'])) {
        return $data['data'];
    }
    if (count($data) === 0) {
        return array();
    }
    if (isset($data[0])) {
        return $data;
    }
    return array();
}

function emayler_ListMailboxes($settings)
{
    $result = emayler_ApiCall($settings, 'GET', '/v1/mailboxes', null, null);
    $mailboxes = array();
    if (emayler_IsSuccessResult($result) && isset($result['data'])) {
        $mailboxes = emayler_ExtractList($result['data']);
    }
    return array(
        'mailboxes' => $mailboxes,
        'result' => $result,
    );
}

function emayler_FindDomainByName($settings, $domainName)
{
    $result = emayler_ApiCall($settings, 'GET', '/v1/domains', null, null);
    $found = null;
    if (emayler_IsSuccessResult($result) && isset($result['data'])) {
        $domains = emayler_ExtractList($result['data']);
        foreach ($domains as $domain) {
            if (is_array($domain) && isset($domain['name'])) {
                if (strcasecmp(emayler_TrimString($domain['name']), $domainName) === 0) {
                    $found = $domain;
                    break;
                }
            }
        }
    }
    return array(
        'domain' => $found,
        'result' => $result,
    );
}

function emayler_FindMailboxByAddress($settings, $address)
{
    $listed = emayler_ListMailboxes($settings);
    $found = null;
    if (emayler_IsSuccessResult($listed['result'])) {
        foreach ($listed['mailboxes'] as $mailbox) {
            if (is_array($mailbox) && isset($mailbox['address'])) {
                if (strcasecmp(emayler_TrimString($mailbox['address']), $address) === 0) {
                    $found = $mailbox;
                    break;
                }
            }
        }
    }
    return array(
        'mailbox' => $found,
        'result' => $listed['result'],
    );
}

function emayler_TestConnection($params)
{
    $settings = emayler_LoadSettings($params);
    $partnerKey = emayler_PartnerKeyFromSettings($settings);

    if ($settings['api_key'] === '' && $partnerKey === '') {
        $message = emayler_MissingApiKeyMessage() . ' For the product level Test Connection button, set the Emayler API Key module setting to a test key for an organization you control, set the Emayler Partner Key module setting to an emp_live_ partner key, or test from a service that has the custom field filled in.';
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'TestConnection', array('base_url' => $settings['base_url'], 'api_key_present' => false), $message, '');
        }
        return array('success' => false, 'error' => $message);
    }

    if ($partnerKey !== '') {
        $partnerSettings = emayler_PartnerSettings($settings);
        $result = emayler_ApiCall($partnerSettings, 'GET', '/v1/partners/me', null, null);
        if (emayler_IsSuccessResult($result)) {
            if (function_exists('logModuleCall')) {
                logModuleCall('emayler', 'TestConnection', array('url' => $settings['base_url'] . '/v1/partners/me'), 'success', 'success');
            }
            return array('success' => true, 'error' => '');
        }

        $message = emayler_ProblemDetail($result, 'Emayler TestConnection GET /v1/partners/me failed');
        $message .= ' Check the API Base URL is https://api.emayler.com and that the key is a valid emp_live_ partner key.';
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'TestConnection', array('base_url' => $settings['base_url'], 'partners_me_status' => (isset($result['status']) ? intval($result['status']) : 0)), $message, '');
        }
        return array('success' => false, 'error' => $message);
    }

    $result = emayler_ApiCall($settings, 'GET', '/v1/settings', null, null);
    if (emayler_IsSuccessResult($result)) {
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'TestConnection', array('url' => $settings['base_url'] . '/v1/settings'), 'success', 'success');
        }
        return array('success' => true, 'error' => '');
    }

    $message = emayler_ProblemDetail($result, 'Emayler TestConnection GET /v1/settings failed');
    $message .= ' Check the API Base URL is https://api.emayler.com and that the key is a valid emk_ key for the correct organization with read access.';
    if (function_exists('logModuleCall')) {
        logModuleCall('emayler', 'TestConnection', array('base_url' => $settings['base_url'], 'settings_status' => (isset($result['status']) ? intval($result['status']) : 0)), $message, '');
    }
    return array('success' => false, 'error' => $message);
}

function emayler_CreateAccount($params)
{
    $settings = emayler_LoadSettings($params);
    $domain = $settings['domain'];

    if ($domain === '') {
        $message = 'No service domain was passed by WHMCS. Enter the domain for this service in WHMCS, then retry Create Account.';
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'CreateAccount', array('service_id' => $settings['service_id']), $message, '');
        }
        return $message;
    }

    if ($settings['api_key'] === '') {
        $message = emayler_MissingApiKeyMessage();
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'CreateAccount', array('domain' => $domain, 'service_id' => $settings['service_id'], 'api_key_present' => false), $message, '');
        }
        return $message;
    }

    $domainKey = emayler_IdempotencyKey($settings, 'create-domain', $domain);
    $createResult = emayler_ApiCall($settings, 'POST', '/v1/domains', array('name' => $domain), $domainKey);

    $domainId = '';
    $domainData = null;
    $foundResult = null;
    if (emayler_IsSuccessResult($createResult)) {
        if (isset($createResult['data']) && is_array($createResult['data'])) {
            $domainData = $createResult['data'];
            if (isset($domainData['id'])) {
                $domainId = emayler_TrimString($domainData['id']);
            }
        }
    } else {
        $found = emayler_FindDomainByName($settings, $domain);
        $foundResult = $found['result'];
        if (is_array($found['domain'])) {
            $domainData = $found['domain'];
            if (isset($domainData['id'])) {
                $domainId = emayler_TrimString($domainData['id']);
            }
        }
    }

    if ($domainId === '' && $domainData !== null) {
        $found = emayler_FindDomainByName($settings, $domain);
        $foundResult = $found['result'];
        if (is_array($found['domain'])) {
            $domainData = $found['domain'];
            if (isset($domainData['id'])) {
                $domainId = emayler_TrimString($domainData['id']);
            }
        }
    }

    if ($domainId === '') {
        if (emayler_IsSuccessResult($createResult)) {
            $message = 'Emayler answered the create domain request for ' . $domain . ' but returned no domain id. Check the organization for this service API key in the Emayler dashboard, then retry. Retrying is safe because the same Idempotency-Key is reused.';
        } else {
            $message = emayler_ProblemDetail($createResult, 'Emayler create domain failed for ' . $domain);
            $message .= ' The domain was not found in the organization for this API key. Check the key belongs to the organization that should own ' . $domain . ', check the domain spelling in WHMCS, and check the organization plan allows another domain.';
            if (is_array($foundResult) && !emayler_IsSuccessResult($foundResult)) {
                $message .= ' Listing domains also failed: ' . emayler_ProblemDetail($foundResult, 'GET /v1/domains');
            }
        }
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'CreateAccount', array('domain' => $domain, 'service_id' => $settings['service_id'], 'idempotency_key' => $domainKey), $message, '');
        }
        return $message;
    }

    $dnsResult = emayler_ApiCall($settings, 'GET', '/v1/domains/' . rawurlencode($domainId) . '/dns', null, null);
    $dnsStatus = 'HTTP ' . (isset($dnsResult['status']) ? intval($dnsResult['status']) : 0);
    if (emayler_IsSuccessResult($dnsResult)) {
        $dnsStatus = 'ok';
    }

    $localParts = array($settings['primary_mailbox']);
    for ($i = 2; $i <= $settings['mailbox_count']; $i++) {
        $localParts[] = $settings['primary_mailbox'] . $i;
    }

    foreach ($localParts as $localPart) {
        $address = $localPart . '@' . $domain;
        $mailboxKey = emayler_IdempotencyKey($settings, 'create-mailbox', $address);
        $mailboxResult = emayler_ApiCall($settings, 'POST', '/v1/mailboxes', array('domain_id' => $domainId, 'local_part' => $localPart), $mailboxKey);
        if (emayler_IsSuccessResult($mailboxResult)) {
            continue;
        }
        $foundMailbox = emayler_FindMailboxByAddress($settings, $address);
        if (is_array($foundMailbox['mailbox'])) {
            continue;
        }
        $message = emayler_ProblemDetail($mailboxResult, 'Emayler create mailbox ' . $address . ' failed');
        $message .= ' Domain ' . $domain . ' (' . $domainId . ') was created or found first. Retry Create Account after fixing the error above. Retrying is safe because the same Idempotency-Key values are reused, and an already created mailbox is treated as done.';
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'CreateAccount', array('domain' => $domain, 'domain_id' => $domainId, 'local_part' => $localPart, 'dns_status' => $dnsStatus, 'idempotency_key' => $mailboxKey), $message, '');
        }
        return $message;
    }

    if (function_exists('logModuleCall')) {
        logModuleCall('emayler', 'CreateAccount', array('domain' => $domain, 'domain_id' => $domainId, 'mailboxes' => $localParts, 'dns_status' => $dnsStatus), 'success', 'success');
    }
    return 'success';
}

function emayler_SuspendAccount($params)
{
    $settings = emayler_LoadSettings($params);
    $partnerKey = emayler_PartnerKeyFromSettings($settings);
    $organizationId = emayler_OrganizationIdFromSettings($settings);

    if ($partnerKey !== '' && $organizationId !== '') {
        $partnerSettings = emayler_PartnerSettings($settings);
        $result = emayler_ApiCall($partnerSettings, 'POST', '/v1/organizations/' . rawurlencode($organizationId) . '/suspend', array('reason' => 'whmcs_suspend'), null);
        if (emayler_IsSuccessResult($result)) {
            if (function_exists('logModuleCall')) {
                logModuleCall('emayler', 'SuspendAccount', array('domain' => $settings['domain'], 'service_id' => $settings['service_id'], 'organization_id' => $organizationId), 'success', 'success');
            }
            return 'success';
        }
        $message = emayler_ProblemDetail($result, 'Emayler suspend organization ' . $organizationId . ' failed');
        $message .= ' Check the Emayler Partner Key (emp_live_...) has suspend scope and the Emayler Organization ID custom field (org_...) for this service is correct, then retry Suspend Account.';
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'SuspendAccount', array('domain' => $settings['domain'], 'service_id' => $settings['service_id'], 'organization_id' => $organizationId), $message, '');
        }
        return $message;
    }

    $message = 'Suspend requires a partner key (emp_live_) and an Emayler Organization ID (org_...). Configure the Emayler Partner Key module setting, a service custom field named Emayler Partner Key, or the server password when it starts with emp_live_, and paste the organization id into the service custom field named Emayler Organization ID, then retry Suspend Account. Nothing was changed in Emayler. In the per-customer emk_ flow there is no suspend endpoint for a domain or mailbox, so leave the WHMCS service unsuspended, or terminate it only if the customer wants the domain and mailboxes deleted.';
    if (function_exists('logModuleCall')) {
        logModuleCall('emayler', 'SuspendAccount', array('domain' => $settings['domain'], 'service_id' => $settings['service_id']), $message, '');
    }
    return $message;
}

function emayler_UnsuspendAccount($params)
{
    $settings = emayler_LoadSettings($params);
    $partnerKey = emayler_PartnerKeyFromSettings($settings);
    $organizationId = emayler_OrganizationIdFromSettings($settings);

    if ($partnerKey !== '' && $organizationId !== '') {
        $partnerSettings = emayler_PartnerSettings($settings);
        $result = emayler_ApiCall($partnerSettings, 'POST', '/v1/organizations/' . rawurlencode($organizationId) . '/unsuspend', null, null);
        if (emayler_IsSuccessResult($result)) {
            if (function_exists('logModuleCall')) {
                logModuleCall('emayler', 'UnsuspendAccount', array('domain' => $settings['domain'], 'service_id' => $settings['service_id'], 'organization_id' => $organizationId), 'success', 'success');
            }
            return 'success';
        }
        $message = emayler_ProblemDetail($result, 'Emayler unsuspend organization ' . $organizationId . ' failed');
        $message .= ' Check the Emayler Partner Key (emp_live_...) has suspend scope and the Emayler Organization ID custom field (org_...) for this service is correct, then retry Unsuspend Account.';
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'UnsuspendAccount', array('domain' => $settings['domain'], 'service_id' => $settings['service_id'], 'organization_id' => $organizationId), $message, '');
        }
        return $message;
    }

    $message = 'Unsuspend requires a partner key (emp_live_) and an Emayler Organization ID (org_...). Configure the Emayler Partner Key module setting, a service custom field named Emayler Partner Key, or the server password when it starts with emp_live_, and paste the organization id into the service custom field named Emayler Organization ID, then retry Unsuspend Account. Nothing was changed in Emayler. This module never suspends Emayler mail in the per-customer emk_ flow, so no Emayler state needs reversing there. If mail was stopped by another means, restore it in the Emayler dashboard, then unsuspend the WHMCS service.';
    if (function_exists('logModuleCall')) {
        logModuleCall('emayler', 'UnsuspendAccount', array('domain' => $settings['domain'], 'service_id' => $settings['service_id']), $message, '');
    }
    return $message;
}

function emayler_TerminateAccount($params)
{
    $settings = emayler_LoadSettings($params);
    $domain = $settings['domain'];

    if ($domain === '') {
        $message = 'No service domain was passed by WHMCS. Enter the domain for this service in WHMCS, then retry Terminate Account. Nothing was deleted.';
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'TerminateAccount', array('service_id' => $settings['service_id']), $message, '');
        }
        return $message;
    }

    if ($settings['api_key'] === '') {
        $message = emayler_MissingApiKeyMessage() . ' Terminate stopped before deleting anything. Fill in the custom field, then retry Terminate Account.';
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'TerminateAccount', array('domain' => $domain, 'service_id' => $settings['service_id'], 'api_key_present' => false), $message, '');
        }
        return $message;
    }

    $found = emayler_FindDomainByName($settings, $domain);
    if (!emayler_IsSuccessResult($found['result'])) {
        $message = emayler_ProblemDetail($found['result'], 'Emayler list domains failed while terminating ' . $domain);
        $message .= ' Terminate stopped before deleting anything. Check the API Base URL and that the key belongs to the organization that owns ' . $domain . ', then retry Terminate Account.';
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'TerminateAccount', array('domain' => $domain, 'service_id' => $settings['service_id']), $message, '');
        }
        return $message;
    }

    if (!is_array($found['domain'])) {
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'TerminateAccount', array('domain' => $domain, 'service_id' => $settings['service_id']), 'success', 'success');
        }
        return 'success';
    }

    $domainData = $found['domain'];
    $confirmName = $domain;
    if (isset($domainData['name'])) {
        $candidate = emayler_TrimString($domainData['name']);
        if ($candidate !== '') {
            $confirmName = $candidate;
        }
    }
    $domainId = '';
    if (isset($domainData['id'])) {
        $domainId = emayler_TrimString($domainData['id']);
    }
    if ($domainId === '') {
        $message = 'Emayler found domain ' . $confirmName . ' for this service but returned no domain id. Nothing was deleted. Check the organization for this service API key in the Emayler dashboard, then retry Terminate Account.';
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'TerminateAccount', array('domain' => $domain, 'service_id' => $settings['service_id']), $message, '');
        }
        return $message;
    }

    $listed = emayler_ListMailboxes($settings);
    if (!emayler_IsSuccessResult($listed['result'])) {
        $message = emayler_ProblemDetail($listed['result'], 'Emayler list mailboxes failed while terminating ' . $confirmName);
        $message .= ' Terminate stopped before deleting anything, because the Emayler API requires mailboxes to be deleted before the domain. Check the API key, then retry Terminate Account.';
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'TerminateAccount', array('domain' => $confirmName, 'domain_id' => $domainId, 'service_id' => $settings['service_id']), $message, '');
        }
        return $message;
    }

    $errors = array();
    $deletedMailboxes = array();
    foreach ($listed['mailboxes'] as $mailbox) {
        if (!is_array($mailbox) || !isset($mailbox['id'])) {
            continue;
        }
        $mailboxId = emayler_TrimString($mailbox['id']);
        if ($mailboxId === '') {
            continue;
        }
        $address = '';
        if (isset($mailbox['address'])) {
            $address = emayler_TrimString($mailbox['address']);
        }
        $belongs = false;
        if (isset($mailbox['domain_id']) && emayler_TrimString($mailbox['domain_id']) !== '') {
            if (emayler_TrimString($mailbox['domain_id']) === $domainId) {
                $belongs = true;
            }
        } else {
            $suffix = '@' . strtolower($confirmName);
            if ($address !== '' && strlen($address) >= strlen($suffix) && strcasecmp(substr($address, -strlen($suffix)), $suffix) === 0) {
                $belongs = true;
            }
        }
        if (!$belongs) {
            continue;
        }
        $deleteResult = emayler_ApiCall($settings, 'DELETE', '/v1/mailboxes/' . rawurlencode($mailboxId), null, null);
        if (emayler_IsSuccessResult($deleteResult)) {
            $deletedMailboxes[] = $address;
            continue;
        }
        if (isset($deleteResult['status']) && intval($deleteResult['status']) === 404) {
            $deletedMailboxes[] = $address;
            continue;
        }
        $label = $address !== '' ? $address : $mailboxId;
        $errors[] = emayler_ProblemDetail($deleteResult, 'Emayler delete mailbox ' . $label . ' failed');
    }

    if (count($errors) > 0) {
        $message = implode(' ', $errors);
        $message .= ' Terminate stopped before deleting domain ' . $confirmName . '. Fix the mailbox error above, then retry Terminate Account.';
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'TerminateAccount', array('domain' => $confirmName, 'domain_id' => $domainId, 'service_id' => $settings['service_id'], 'deleted_mailboxes' => $deletedMailboxes), $message, '');
        }
        return $message;
    }

    $deleteDomainResult = emayler_ApiCall($settings, 'DELETE', '/v1/domains/' . rawurlencode($domainId) . '?confirm=' . rawurlencode($confirmName), null, null);
    if (emayler_IsSuccessResult($deleteDomainResult)) {
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'TerminateAccount', array('domain' => $confirmName, 'domain_id' => $domainId, 'service_id' => $settings['service_id'], 'deleted_mailboxes' => $deletedMailboxes), 'success', 'success');
        }
        return 'success';
    }
    if (isset($deleteDomainResult['status']) && intval($deleteDomainResult['status']) === 404) {
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'TerminateAccount', array('domain' => $confirmName, 'domain_id' => $domainId, 'service_id' => $settings['service_id'], 'deleted_mailboxes' => $deletedMailboxes), 'success', 'success');
        }
        return 'success';
    }

    $message = emayler_ProblemDetail($deleteDomainResult, 'Emayler delete domain ' . $confirmName . ' failed');
    $message .= ' Mailboxes for ' . $confirmName . ' were deleted first. Retry Terminate Account after fixing the error above. If the API says mailboxes still hold messages, export or clear those mailboxes in the Emayler dashboard, then retry.';
    if (function_exists('logModuleCall')) {
        logModuleCall('emayler', 'TerminateAccount', array('domain' => $confirmName, 'domain_id' => $domainId, 'service_id' => $settings['service_id'], 'deleted_mailboxes' => $deletedMailboxes), $message, '');
    }
    return $message;
}

function emayler_ChangePassword($params)
{
    $settings = emayler_LoadSettings($params);
    $domain = $settings['domain'];

    if ($domain === '') {
        $message = 'No service domain was passed by WHMCS. Enter the domain for this service in WHMCS, then retry Change Password.';
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'ChangePassword', array('service_id' => $settings['service_id']), $message, '');
        }
        return $message;
    }

    if ($settings['api_key'] === '') {
        $message = emayler_MissingApiKeyMessage();
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'ChangePassword', array('domain' => $domain, 'service_id' => $settings['service_id'], 'api_key_present' => false), $message, '');
        }
        return $message;
    }

    $newPassword = '';
    if (isset($params['password']) && is_scalar($params['password']) && !is_bool($params['password'])) {
        $newPassword = (string) $params['password'];
    }
    if ($newPassword === '') {
        $message = 'WHMCS did not pass a new password to Change Password. Set a new service password in WHMCS, then retry Change Password.';
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'ChangePassword', array('domain' => $domain, 'service_id' => $settings['service_id']), $message, '');
        }
        return $message;
    }
    if (strlen($newPassword) < 10) {
        $message = 'The new mailbox password must be at least 10 characters. WHMCS passed ' . strlen($newPassword) . ' characters. Set a longer password in WHMCS, then retry Change Password.';
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'ChangePassword', array('domain' => $domain, 'service_id' => $settings['service_id'], 'password_length' => strlen($newPassword)), $message, '');
        }
        return $message;
    }

    $address = $settings['primary_mailbox'] . '@' . $domain;
    $foundMailbox = emayler_FindMailboxByAddress($settings, $address);
    if (!emayler_IsSuccessResult($foundMailbox['result'])) {
        $message = emayler_ProblemDetail($foundMailbox['result'], 'Emayler list mailboxes failed while finding ' . $address);
        $message .= ' Check the API key belongs to the organization that owns ' . $domain . ', then retry Change Password.';
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'ChangePassword', array('domain' => $domain, 'mailbox' => $address, 'password_length' => strlen($newPassword)), $message, '');
        }
        return $message;
    }
    if (!is_array($foundMailbox['mailbox'])) {
        $message = 'Mailbox ' . $address . ' was not found in the Emayler organization for this service API key. Run Create Account first so the mailbox is created, and check the Primary Mailbox setting matches the local part you expect.';
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'ChangePassword', array('domain' => $domain, 'mailbox' => $address, 'password_length' => strlen($newPassword)), $message, '');
        }
        return $message;
    }

    $mailboxData = $foundMailbox['mailbox'];
    $mailboxId = '';
    if (isset($mailboxData['id'])) {
        $mailboxId = emayler_TrimString($mailboxData['id']);
    }
    if ($mailboxId === '') {
        $message = 'Emayler found mailbox ' . $address . ' but returned no mailbox id. Nothing was changed. Check the organization for this service API key in the Emayler dashboard, then retry Change Password.';
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'ChangePassword', array('domain' => $domain, 'mailbox' => $address, 'password_length' => strlen($newPassword)), $message, '');
        }
        return $message;
    }

    $result = emayler_ApiCall($settings, 'POST', '/v1/mailboxes/' . rawurlencode($mailboxId) . '/password', array('password' => $newPassword), null);
    if (emayler_IsSuccessResult($result)) {
        if (function_exists('logModuleCall')) {
            logModuleCall('emayler', 'ChangePassword', array('domain' => $domain, 'mailbox' => $address, 'mailbox_id' => $mailboxId, 'password_length' => strlen($newPassword)), 'success', 'success');
        }
        return 'success';
    }

    $message = emayler_ProblemDetail($result, 'Emayler set mailbox password for ' . $address . ' failed');
    if (function_exists('logModuleCall')) {
        logModuleCall('emayler', 'ChangePassword', array('domain' => $domain, 'mailbox' => $address, 'mailbox_id' => $mailboxId, 'password_length' => strlen($newPassword)), $message, '');
    }
    return $message;
}

function emayler_ClientArea($params)
{
    $settings = emayler_LoadSettings($params);
    $domain = $settings['domain'];
    $domainDisplay = $domain !== '' ? $domain : 'Not set in WHMCS for this service';
    $primaryAddress = $domain !== '' ? $settings['primary_mailbox'] . '@' . $domain : $settings['primary_mailbox'];

    $dnsRows = '';
    $dnsNote = '';
    $domainId = '';

    if ($settings['api_key'] === '') {
        $dnsNote = "<p>DNS records are not available yet. Add the Emayler API Key custom field for this service, then reload this page.</p>";
    } elseif ($domain === '') {
        $dnsNote = "<p>DNS records are not available yet. No service domain is set in WHMCS for this service.</p>";
    } else {
        $found = emayler_FindDomainByName($settings, $domain);
        if (!emayler_IsSuccessResult($found['result'])) {
            $dnsNote = "<p>DNS records could not be loaded right now. Open the Emayler dashboard to view and publish the records for this domain.</p>";
        } elseif (!is_array($found['domain'])) {
            $dnsNote = "<p>DNS records are not available yet. This domain was not found in the Emayler organization for the service API key. Check the Emayler API Key custom field, then open the Emayler dashboard.</p>";
        } else {
            $domainData = $found['domain'];
            if (isset($domainData['id'])) {
                $domainId = emayler_TrimString($domainData['id']);
            }
            if ($domainId === '') {
                $dnsNote = "<p>DNS records could not be loaded right now. Open the Emayler dashboard to view and publish the records for this domain.</p>";
            } else {
                $dnsResult = emayler_ApiCall($settings, 'GET', '/v1/domains/' . rawurlencode($domainId) . '/dns', null, null);
                if (!emayler_IsSuccessResult($dnsResult)) {
                    $dnsNote = "<p>DNS records could not be loaded right now. Open the Emayler dashboard to view and publish the records for this domain.</p>";
                } else {
                    $records = array();
                    if (isset($dnsResult['data']) && is_array($dnsResult['data'])) {
                        if (isset($dnsResult['data']['records']) && is_array($dnsResult['data']['records'])) {
                            $records = $dnsResult['data']['records'];
                        } elseif (isset($dnsResult['data']['dns_records']) && is_array($dnsResult['data']['dns_records'])) {
                            $records = $dnsResult['data']['dns_records'];
                        }
                    }
                    if (count($records) === 0) {
                        $dnsNote = "<p>DNS records are not available yet for this domain. Open the Emayler dashboard to view and publish the records for this domain.</p>";
                    } else {
                        foreach ($records as $record) {
                            if (!is_array($record)) {
                                continue;
                            }
                            $recordType = '';
                            if (isset($record['record_type'])) {
                                $recordType = emayler_TrimString($record['record_type']);
                            } elseif (isset($record['type'])) {
                                $recordType = emayler_TrimString($record['type']);
                            }
                            $recordName = '';
                            if (isset($record['name'])) {
                                $recordName = emayler_TrimString($record['name']);
                            }
                            $expected = '';
                            if (isset($record['expected'])) {
                                $expected = emayler_TrimString($record['expected']);
                            } elseif (isset($record['value'])) {
                                $expected = emayler_TrimString($record['value']);
                            }
                            $observed = '';
                            if (isset($record['observed'])) {
                                $observed = emayler_TrimString($record['observed']);
                            } elseif (isset($record['observed_value'])) {
                                $observed = emayler_TrimString($record['observed_value']);
                            }
                            $priority = '';
                            if (isset($record['priority']) && $record['priority'] !== null) {
                                $priority = ' ' . emayler_TrimString($record['priority']);
                            }
                            $isOk = false;
                            if (isset($record['ok'])) {
                                $isOk = !empty($record['ok']);
                            }
                            $statusText = 'Not yet correct';
                            if ($isOk) {
                                $statusText = 'OK';
                            } elseif (isset($record['fix_message']) && emayler_TrimString($record['fix_message']) !== '') {
                                $statusText = emayler_TrimString($record['fix_message']);
                            }
                            $dnsRows .= '<tr>';
                            $dnsRows .= '<td>' . emayler_Escape($recordType) . '</td>';
                            $dnsRows .= '<td>' . emayler_Escape($recordName) . '</td>';
                            $dnsRows .= '<td>' . emayler_Escape($expected . $priority) . '</td>';
                            $dnsRows .= '<td>' . emayler_Escape($observed) . '</td>';
                            $dnsRows .= '<td>' . emayler_Escape($statusText) . '</td>';
                            $dnsRows .= '</tr>';
                        }
                        if ($dnsRows === '') {
                            $dnsNote = "<p>DNS records are not available yet for this domain. Open the Emayler dashboard to view and publish the records for this domain.</p>";
                        }
                    }
                }
            }
        }
    }

    $html = '<div class="emayler-client-area">';
    $html .= '<p><strong>Domain:</strong> ' . emayler_Escape($domainDisplay) . '</p>';
    $html .= '<p><strong>Primary mailbox:</strong> ' . emayler_Escape($primaryAddress) . '</p>';
    if ($dnsRows !== '') {
        $html .= '<table class="table table-striped">';
        $html .= '<thead><tr><th>Type</th><th>Name</th><th>Value to publish</th><th>Observed</th><th>Status</th></tr></thead>';
        $html .= '<tbody>' . $dnsRows . '</tbody>';
        $html .= '</table>';
    } else {
        $html .= $dnsNote;
    }
    $html .= '<p>Publish the DNS records at your DNS provider. Pointing DNS is done by the customer at their DNS provider and is not done by this module.</p>';
    $html .= '<p>Sending stays off until Emayler approves the organization. Creating a mailbox does not enable sending.</p>';
    $html .= '<p><a href="https://app.emayler.com" target="_blank" rel="noopener">Open the Emayler dashboard</a></p>';
    $html .= '</div>';

    if (function_exists('logModuleCall')) {
        logModuleCall('emayler', 'ClientArea', array('domain' => $domain, 'primary_mailbox' => $primaryAddress, 'domain_id' => $domainId), ($dnsRows !== '' ? 'DNS records shown' : 'DNS records unavailable'), '');
    }
    return $html;
}