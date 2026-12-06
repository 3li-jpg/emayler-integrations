<?php
/**
 * Emayler module for Blesta.
 *
 * Provisions one Emayler domain and one primary mailbox per Blesta service,
 * using an API key that belongs to the end customer's own Emayler
 * organization. The host bills the customer in Blesta; this module does not
 * collect payment.
 *
 * Optional partner mode sits alongside that per-customer emk_ flow. A
 * partner key (prefix emp_live_), stored as partner_api_key on the module
 * row or on the service, plus an Emayler organization id stored as
 * emayler_org_id (org_...) on the service, enables suspendService() and
 * unsuspendService() through the Partner Provisioning API. Create and
 * cancel still use the per-customer emk_ key exactly as before.
 *
 * Written against Blesta's documented module lifecycle (addService,
 * cancelService, suspendService, unsuspendService, and the ModuleFields
 * getters) and against the Emayler OpenAPI contract in openapi.yaml.
 * This file has not been run against a live Blesta install. There is no
 * PHP runtime or Blesta install on the development machine used to write
 * it, so treat the first live install as a test (see README.md).
 *
 * No em dashes are used in this file.
 */

class Emayler extends Module
{
    /**
     * @var array Error messages recorded by this module when the Blesta
     *            Input component is not available to receive them.
     */
    private $emaylerErrors = array();

    /**
     * Initializes the module.
     */
    public function __construct()
    {
        $this->emaylerErrors = array();

        // Load config.json only when one is shipped with the module. The
        // required getName() and getVersion() methods are defined in code
        // below, so this file also works without a config.json.
        $configFile = dirname(__FILE__) . DIRECTORY_SEPARATOR . 'config.json';
        if (file_exists($configFile) && method_exists($this, 'loadConfig')) {
            try {
                $this->loadConfig($configFile);
            } catch (Throwable $e) {
                // A missing or unreadable config must not break provisioning.
            }
        }

        // Load the Input component when Blesta's Loader is available, using
        // the same pattern as Blesta's own modules. Errors are still recorded
        // in $this->emaylerErrors as a fallback (see setEmaylerError()).
        if (class_exists('Loader') && method_exists('Loader', 'loadComponents')) {
            try {
                Loader::loadComponents($this, array('Input'));
            } catch (Throwable $e) {
                // Fall back to $this->setErrors() or the local error list.
            }
        }
    }

    /**
     * Returns the name of this module.
     *
     * @return string
     */
    public function getName()
    {
        return 'Emayler';
    }

    /**
     * Returns the version of this module.
     *
     * @return string
     */
    public function getVersion()
    {
        return '1.0.0';
    }

    /**
     * Returns information about the authors of this module.
     *
     * @return array Author entries with name and url keys
     */
    public function getAuthors()
    {
        return array(
            array('name' => 'Emayler', 'url' => 'https://emayler.com')
        );
    }

    /**
     * Returns the singular name used for a module row.
     *
     * @return string
     */
    public function moduleRowName()
    {
        return 'API Connection';
    }

    /**
     * Returns the plural name used for module rows.
     *
     * @return string
     */
    public function moduleRowNamePlural()
    {
        return 'API Connections';
    }

    /**
     * Returns the name used for a collection of module rows.
     *
     * @return string
     */
    public function moduleGroupName()
    {
        return 'API Connections';
    }

    /**
     * Returns the module row meta key that identifies a module row.
     *
     * @return string
     */
    public function moduleRowMetaKey()
    {
        return 'api_base_url';
    }

    /**
     * Validates service input before provisioning.
     *
     * Documented Blesta signature: validateService($package, array $vars = null).
     * Sets Input errors (or the setErrors fallback) when invalid.
     *
     * @param stdClass $package A stdClass object representing the selected package
     * @param array $vars An array of user supplied values for the service
     * @return bool True when the input is valid
     */
    public function validateService($package, array $vars = null)
    {
        $values = $this->normalizedValuesFromAssoc(is_array($vars) ? $vars : array());

        if ($values['domain'] === '') {
            $this->setEmaylerError(
                'Emayler Domain is required. Enter the customer domain to provision, for example example.com. ' .
                'The customer must control DNS for this domain.'
            );
        } elseif (!$this->isValidDomainName($values['domain'])) {
            $this->setEmaylerError(
                'Emayler Domain "' . $values['domain'] . '" is not a valid domain name. ' .
                'Enter a plain host name such as example.com, with no scheme, path, or spaces.'
            );
        }

        if (!$this->isValidLocalPart($values['local_part'])) {
            $this->setEmaylerError(
                'Primary Mailbox "' . $values['local_part'] . '" is not valid. ' .
                'Enter only the part before the @ sign, using letters, numbers, dots, underscores, hyphens, or plus signs.'
            );
        }

        if ($values['api_key'] === '') {
            $this->setEmaylerError(
                'Emayler API Key is required. Paste an unrevoked, write-scoped API key (emk_...) ' .
                'from this customer own Emayler organization. Do not use a key from another organization.'
            );
        }

        return !$this->hasInputErrors();
    }

    /**
     * Creates a service: one Emayler domain plus one primary mailbox.
     *
     * Documented Blesta create hook. Current Blesta documentation calls this
     * method addService(); the brief for this module also named the create
     * step postCreateService, so a compatibility alias is provided below.
     *
     * @param stdClass $package A stdClass object representing the selected package
     * @param array $vars An array of service field values from the order form
     * @param stdClass $parent_package Parent package when this is an addon service
     * @param stdClass $parent_service Parent service when already provisioned
     * @param string $status Intended status for the new service
     * @return array|null Service fields to store, or null on failure after
     *                    setting an actionable error. Never fake success.
     */
    public function addService($package, array $vars = null, $parent_package = null, $parent_service = null, $status = "pending")
    {
        $vars = is_array($vars) ? $vars : array();

        $this->validateService($package, $vars);
        if ($this->hasInputErrors()) {
            return null;
        }

        $values = $this->normalizedValuesFromAssoc($vars);

        // Blesta sets use_module to "true" when the module should provision
        // remotely (documented pattern). When it is explicitly not "true",
        // store the fields without calling the Emayler API.
        $provisionRemotely = true;
        if (array_key_exists('use_module', $vars)) {
            $rawUseModule = $vars['use_module'];
            $provisionRemotely = ($rawUseModule === true || $rawUseModule === 'true' || $rawUseModule === 1 || $rawUseModule === '1');
        }
        if (!$provisionRemotely) {
            return $this->serviceFieldsToStore($values, null, null, null);
        }

        $serviceHint = $this->valueFromAssoc($vars, array('service_id', 'id'), '');
        if ($serviceHint === '' && is_object($parent_service) && isset($parent_service->id)) {
            $serviceHint = (string) $parent_service->id;
        }
        if ($serviceHint === '' && is_object($package) && isset($package->id)) {
            // Package id alone is not unique per service; the provision
            // helper also mixes in domain and mailbox local part.
            $serviceHint = 'package-' . (string) $package->id;
        }

        return $this->provisionEmaylerService($vars, $serviceHint !== '' ? $serviceHint : null);
    }

    /**
     * Compatibility alias for the create step named postCreateService in the
     * module brief. Current Blesta documentation defines addService() as the
     * create hook, so Blesta itself calls addService(). This alias accepts
     * flexible arguments and forwards to the same provisioning helper, so
     * either calling style performs the same domain plus mailbox creation.
     *
     * @return array|null Service fields to store, or null on failure
     */
    public function postCreateService()
    {
        $args = func_get_args();
        $vars = array();
        $package = null;
        $hint = null;

        foreach ($args as $arg) {
            if (is_array($arg)) {
                $vars = array_merge($vars, $arg);
            } elseif (is_object($arg)) {
                if (isset($arg->fields)) {
                    $vars = array_merge($vars, $this->serviceFieldAssoc($arg));
                } elseif ($package === null) {
                    $package = $arg;
                }
            } elseif (is_scalar($arg) && $hint === null) {
                $hint = (string) $arg;
            }
        }

        if ($hint === null) {
            $hint = $this->valueFromAssoc($vars, array('service_id', 'id'), '');
            $hint = $hint !== '' ? $hint : null;
        }

        $this->validateService($package, $vars);
        if ($this->hasInputErrors()) {
            return null;
        }

        return $this->provisionEmaylerService($vars, $hint);
    }

    /**
     * Edits a service locally. Documented Blesta signature.
     *
     * Domain and primary mailbox changes are not applied to Emayler here:
     * renaming either one would need cancel plus recreate. Changing the
     * stored API key is supported and is stored encrypted by Blesta.
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param array $vars An array of updated service field values
     * @param stdClass $parent_package Parent package for addon services
     * @param stdClass $parent_service Parent service for addon services
     * @return array|null Updated service fields to store, or null on failure
     */
    public function editService($package, $service, array $vars = array(), $parent_package = null, $parent_service = null)
    {
        $existing = $this->serviceFieldAssoc($service);
        $values = $this->normalizedValuesFromAssoc($existing);

        $newDomain = $this->valueFromAssoc($vars, array('emayler_domain', 'domain', 'emayler_domain_name', 'domain_name'), '');
        if ($newDomain !== '') {
            $newDomain = $this->normalizeDomain($newDomain);
            if ($values['domain'] !== '' && $newDomain !== $values['domain']) {
                $this->setEmaylerError(
                    'Changing Emayler Domain from "' . $values['domain'] . '" to "' . $newDomain . '" is not supported by this module. ' .
                    'Cancel this service and create a new one for the new domain, then point DNS and mailboxes at the new domain in Emayler.'
                );
                return null;
            }
            $values['domain'] = $newDomain;
        }

        $newLocalPart = $this->valueFromAssoc($vars, array('emayler_primary_mailbox', 'primary_mailbox', 'emayler_local_part', 'local_part'), '');
        if ($newLocalPart !== '') {
            $newLocalPart = $this->normalizeLocalPart($newLocalPart);
            if ($values['local_part'] !== '' && $newLocalPart !== $values['local_part'] && $values['domain_id'] !== '') {
                $this->setEmaylerError(
                    'Changing Primary Mailbox local part is not applied remotely by this module. ' .
                    'Create or rename the mailbox in the customer Emayler organization, or cancel and recreate this service.'
                );
                return null;
            }
            $values['local_part'] = $newLocalPart;
        }

        // A blank API key field on the edit form means keep the stored key.
        $newApiKey = $this->valueFromAssoc($vars, array('emayler_api_key', 'api_key', 'emayler_key'), '');
        if ($newApiKey !== '') {
            $values['api_key'] = trim($newApiKey);
        }

        // Blank partner fields on the edit form also mean keep the stored
        // values. Both partner fields are optional in the emk_ flow.
        $newPartnerKey = $this->valueFromAssoc($vars, array('partner_api_key', 'emayler_partner_api_key', 'emayler_partner_key', 'partner_key'), '');
        if ($newPartnerKey !== '') {
            $values['partner_api_key'] = trim($newPartnerKey);
        }
        $newOrgId = $this->valueFromAssoc($vars, array('emayler_org_id', 'emayler_organization_id', 'organization_id', 'org_id'), '');
        if ($newOrgId !== '') {
            $values['emayler_org_id'] = trim($newOrgId);
        }

        if ($values['domain'] === '') {
            $this->setEmaylerError('Emayler Domain is required before this service can be saved. Enter a plain host name such as example.com.');
            return null;
        }
        if ($values['api_key'] === '') {
            $this->setEmaylerError(
                'Emayler API Key is required. Paste an unrevoked, write-scoped API key (emk_...) ' .
                'from this customer own Emayler organization.'
            );
            return null;
        }

        $domainId = $this->valueFromAssoc($existing, array('emayler_domain_id', 'domain_id'), '');
        $mailboxId = $this->valueFromAssoc($existing, array('emayler_mailbox_id', 'mailbox_id'), '');
        $mailboxAddress = $this->valueFromAssoc($existing, array('emayler_mailbox_address'), '');

        return $this->serviceFieldsToStore(
            $values,
            $domainId !== '' ? $domainId : null,
            $mailboxId !== '' ? $mailboxId : null,
            $mailboxAddress !== '' ? $mailboxAddress : null
        );
    }

    /**
     * Cancels a service: deletes mailboxes for the domain, then deletes the
     * domain. Idempotent: resources that are already gone count as success.
     *
     * Documented Blesta signature:
     * cancelService($package, $service, $parent_package = null, $parent_service = null)
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param stdClass $parent_package Parent package for addon services
     * @param stdClass $parent_service Parent service for addon services
     * @return null Null on success (Blesta keeps no replacement fields), or
     *              null after setting an error on failure
     */
    public function cancelService($package, $service, $parent_package = null, $parent_service = null)
    {
        $fields = $this->serviceFieldAssoc($service);
        $values = $this->normalizedValuesFromAssoc($fields);
        $apiKey = $values['api_key'];
        $domainName = $values['domain'];
        $domainId = $values['domain_id'];

        if ($apiKey === '') {
            $this->setEmaylerError(
                'Cannot cancel in Emayler: no API key is stored on this service. ' .
                'Add the write-scoped emk_ API key for the customer Emayler organization to the service, then cancel again. ' .
                'Nothing was deleted in Emayler.'
            );
            $this->logEmayler('cancelService', 'missing api key', 'output', false);
            return null;
        }

        if ($domainId === '' && $domainName === '') {
            $this->setEmaylerError(
                'Cannot cancel in Emayler: no domain is stored on this service. ' .
                'Set Emayler Domain on the service, then cancel again. Nothing was deleted in Emayler.'
            );
            $this->logEmayler('cancelService', 'missing domain', 'output', false);
            return null;
        }

        // Resolve the domain id from the name when it was not stored.
        if ($domainId === '') {
            $lookup = $this->findDomainByName($apiKey, $domainName);
            if (!$lookup['ok']) {
                $this->setEmaylerError($this->formatProblem($lookup['result'], 'List Emayler domains'));
                return null;
            }
            if ($lookup['domain'] === null) {
                // Already gone in this organization: cancellation is done.
                $this->logEmayler('cancelService', 'domain already absent: ' . $domainName, 'output', true);
                return null;
            }
            $domainId = isset($lookup['domain']['id']) ? (string) $lookup['domain']['id'] : '';
            if (isset($lookup['domain']['name'])) {
                $domainName = $this->normalizeDomain((string) $lookup['domain']['name']);
            }
        }

        if ($domainId === '') {
            $this->setEmaylerError(
                'Cannot cancel in Emayler: the domain record returned no domain id. ' .
                'Check the customer organization in Emayler, then cancel again. Nothing was deleted by this cancel attempt.'
            );
            return null;
        }

        if (!$this->deleteMailboxesForDomain($apiKey, $domainName, $domainId)) {
            return null;
        }

        $result = $this->deleteDomainById($apiKey, $domainId, $domainName);
        if ($this->isSuccessStatus($result['status']) || $result['status'] === 404) {
            $this->logEmayler('cancelService', 'domain deleted: ' . $domainName, 'output', true);
            return null;
        }

        // A 409 here usually means a mailbox still blocks deletion. List and
        // delete mailboxes once more, then retry the domain delete once.
        if ($result['status'] === 409) {
            if ($this->deleteMailboxesForDomain($apiKey, $domainName, $domainId)) {
                $retry = $this->deleteDomainById($apiKey, $domainId, $domainName);
                if ($this->isSuccessStatus($retry['status']) || $retry['status'] === 404) {
                    $this->logEmayler('cancelService', 'domain deleted on retry: ' . $domainName, 'output', true);
                    return null;
                }
                $result = $retry;
            } else {
                return null;
            }
        }

        $this->setEmaylerError($this->formatProblem($result, 'Delete Emayler domain'));
        return null;
    }

    /**
     * Suspends a service.
     *
     * Partner mode: when a partner key (emp_live_...) and an Emayler
     * organization id (emayler_org_id, org_...) are present, this calls
     * POST /v1/organizations/{org_id}/suspend with a blesta_suspend reason.
     * Suspend stops login, IMAP, SMTP, and sending while inbound mail
     * continues and all data is retained. Without both values it records
     * an honest error explaining the requirement and changes nothing,
     * exactly as the per-customer emk_ flow did before partner mode.
     *
     * Documented Blesta signature:
     * suspendService($package, $service, $parent_package = null, $parent_service = null)
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param stdClass $parent_package Parent package for addon services
     * @param stdClass $parent_service Parent service for addon services
     * @return null Null on success, or null after recording an error
     */
    public function suspendService($package, $service, $parent_package = null, $parent_service = null)
    {
        $credentials = $this->partnerCredentialsForService($service);
        $partnerKey = $credentials['partner_api_key'];
        $orgId = $credentials['emayler_org_id'];

        if (strpos($partnerKey, 'emp_live_') === 0 && $orgId !== '') {
            $result = $this->emaylerRequest(
                'POST',
                '/v1/organizations/' . rawurlencode($orgId) . '/suspend',
                $partnerKey,
                array('reason' => 'blesta_suspend')
            );
            if ($this->isSuccessStatus($result['status'])) {
                $this->logEmayler('suspendService', 'organization suspended: ' . $orgId, 'output', true);
                return null;
            }
            $this->setEmaylerError(
                $this->formatProblem($result, 'Suspend Emayler organization') .
                ' Check the partner API key (emp_live_...) has suspend scope and the Emayler Organization ID (org_...) on this service is the organization linked to that partner, then retry suspend.'
            );
            $this->logEmayler('suspendService', 'organization suspend failed: ' . $orgId, 'output', false);
            return null;
        }

        $this->setEmaylerError(
            'Suspend requires a partner key (emp_live_) and an Emayler Organization ID (org_...): ' .
            'set partner_api_key on the module row or on this service and emayler_org_id on this service, then retry suspend. ' .
            'Nothing was changed in Emayler, and Blesta suspension will not stop mail delivery in the per-customer emk_ flow. ' .
            'Keep the service active in Blesta, or cancel it if the customer should lose the domain and mailboxes.'
        );
        $this->logEmayler('suspendService', 'partner key and organization id required', 'output', false);
        return null;
    }

    /**
     * Unsuspends a service.
     *
     * Partner mode reversal of suspendService(): when a partner key
     * (emp_live_...) and an Emayler organization id (emayler_org_id,
     * org_...) are present, this calls
     * POST /v1/organizations/{org_id}/unsuspend. Without both values it
     * records an honest error explaining the requirement and changes
     * nothing in Emayler.
     *
     * Documented Blesta signature:
     * unsuspendService($package, $service, $parent_package = null, $parent_service = null)
     *
     * @param stdClass $package A stdClass object representing the current package
     * @param stdClass $service A stdClass object representing the current service
     * @param stdClass $parent_package Parent package for addon services
     * @param stdClass $parent_service Parent service for addon services
     * @return null Null on success, or null after recording an error
     */
    public function unsuspendService($package, $service, $parent_package = null, $parent_service = null)
    {
        $credentials = $this->partnerCredentialsForService($service);
        $partnerKey = $credentials['partner_api_key'];
        $orgId = $credentials['emayler_org_id'];

        if (strpos($partnerKey, 'emp_live_') === 0 && $orgId !== '') {
            $result = $this->emaylerRequest(
                'POST',
                '/v1/organizations/' . rawurlencode($orgId) . '/unsuspend',
                $partnerKey,
                null
            );
            if ($this->isSuccessStatus($result['status'])) {
                $this->logEmayler('unsuspendService', 'organization unsuspended: ' . $orgId, 'output', true);
                return null;
            }
            $this->setEmaylerError(
                $this->formatProblem($result, 'Unsuspend Emayler organization') .
                ' Check the partner API key (emp_live_...) has suspend scope and the Emayler Organization ID (org_...) on this service is the organization linked to that partner, then retry unsuspend.'
            );
            $this->logEmayler('unsuspendService', 'organization unsuspend failed: ' . $orgId, 'output', false);
            return null;
        }

        $this->setEmaylerError(
            'Unsuspend requires a partner key (emp_live_) and an Emayler Organization ID (org_...): ' .
            'set partner_api_key on the module row or on this service and emayler_org_id on this service, then retry unsuspend. ' .
            'Nothing was changed in Emayler. This module never suspends remotely in the per-customer emk_ flow, so if the domain and ' .
            'mailbox still exist in the customer Emayler organization no remote action is needed there. ' .
            'Clear the suspension in Blesta manually only after checking that in Emayler.'
        );
        $this->logEmayler('unsuspendService', 'partner key and organization id required', 'output', false);
        return null;
    }

    /**
     * Returns fields shown when adding or editing a package.
     * Documented Blesta signature: getPackageFields($vars = null).
     * No package options are required; the per-customer credential lives on
     * the service, not on the package.
     *
     * @param stdClass $vars Post fields when editing a package
     * @return ModuleFields|null
     */
    public function getPackageFields($vars = null)
    {
        if (!class_exists('ModuleFields')) {
            return null;
        }

        $fields = new ModuleFields();
        $fields->setHtml(
            '<p>No package options are required for Emayler. Each service carries ' .
            'the customer domain, the primary mailbox local part, and that customer ' .
            'own write-scoped Emayler API key.</p>'
        );
        return $fields;
    }

    /**
     * Returns service fields for an admin adding a service.
     * Documented Blesta signature: getAdminAddFields($package, $vars = null).
     *
     * @param stdClass $package A stdClass object representing the selected package
     * @param stdClass $vars Post fields used to repopulate the form
     * @return ModuleFields|null
     */
    public function getAdminAddFields($package, $vars = null)
    {
        return $this->buildServiceFields($package, $vars, true);
    }

    /**
     * Returns service fields for a client adding a service.
     * Documented Blesta signature: getClientAddFields($package, $vars = null).
     * The API key field is included so a customer can paste a key from their
     * own Emayler organization; hosts may remove this form in their order
     * flow and set the key as admins instead.
     *
     * @param stdClass $package A stdClass object representing the selected package
     * @param stdClass $vars Post fields used to repopulate the form
     * @return ModuleFields|null
     */
    public function getClientAddFields($package, $vars = null)
    {
        return $this->buildServiceFields($package, $vars, true);
    }

    /**
     * Returns service fields for an admin editing a service.
     * Documented Blesta signature: getAdminEditFields($package, $vars = null).
     * The API key field is left blank on a fresh edit form; a blank value
     * means keep the stored key (handled in editService()).
     *
     * @param stdClass $package A stdClass object representing the selected package
     * @param stdClass $vars Post fields used to repopulate the form
     * @return ModuleFields|null
     */
    public function getAdminEditFields($package, $vars = null)
    {
        return $this->buildServiceFields($package, $vars, true);
    }

    /**
     * Convenience alias returning the same ModuleFields as the documented
     * getAdminAddFields() builder. Current Blesta documentation does not
     * call a getServiceFields() hook; the documented getters are
     * getAdminAddFields, getClientAddFields, and getAdminEditFields. This
     * alias exists only so callers using the brief wording still find the
     * api_key service field builder.
     *
     * @param stdClass $package Selected package when available
     * @param stdClass $vars Post fields used to repopulate the form
     * @return ModuleFields|null
     */
    public function getServiceFields($package = null, $vars = null)
    {
        return $this->buildServiceFields($package, $vars, true);
    }

    /**
     * Returns HTML for the manage module screen.
     * Documented Blesta signature: manageModule($module, array &$vars).
     * Lists configured module rows (the api_base_url meta value for each
     * row) with Add and Edit links and a Delete POST form using Blesta
     * module management routes, so admins can configure the API Base URL
     * in Blesta Admin under Settings, Company, and Modules.
     *
     * @param stdClass $module The module being managed, with id and rows
     * @param array $vars Post data passed by reference
     * @return string Escaped HTML for the manage module screen
     */
    public function manageModule($module, array &$vars)
    {
        if (class_exists('Loader') && method_exists('Loader', 'loadHelpers')) {
            try {
                Loader::loadHelpers($this, array('Form'));
            } catch (Throwable $e) {
            }
        }

        $moduleId = '';
        if (is_object($module) && isset($module->id) && is_scalar($module->id)) {
            $moduleId = trim((string) $module->id);
        } elseif (is_array($module) && isset($module['id']) && is_scalar($module['id'])) {
            $moduleId = trim((string) $module['id']);
        } elseif (isset($vars['module_id']) && is_scalar($vars['module_id'])) {
            $moduleId = trim((string) $vars['module_id']);
        }

        $rows = array();
        if (is_object($module) && isset($module->rows)) {
            $rows = $module->rows;
        } elseif (is_array($module) && isset($module['rows'])) {
            $rows = $module['rows'];
        } elseif (isset($vars['rows'])) {
            $rows = $vars['rows'];
        }

        if ((is_object($rows) && (isset($rows->id) || isset($rows->meta))) ||
            (is_array($rows) && (isset($rows['id']) || isset($rows['meta'])))) {
            $rows = array($rows);
        }
        if (is_object($rows)) {
            $rows = (array) $rows;
        }
        if (!is_array($rows)) {
            $rows = array();
        }

        $baseUri = '';
        if (isset($this->base_uri) && is_string($this->base_uri)) {
            $baseUri = $this->base_uri;
        }

        $addUrl = $baseUri . 'settings/company/modules/addrow/' . rawurlencode($moduleId) . '/';
        $html = '<div class="emayler-module-manage">';
        $html .= '<h3>' . htmlspecialchars($this->moduleRowNamePlural(), ENT_QUOTES, 'UTF-8') . '</h3>';
        $html .= '<p><a href="' . htmlspecialchars($addUrl, ENT_QUOTES, 'UTF-8') . '">Add</a></p>';

        if (count($rows) === 0) {
            $html .= '<p>No API connections are configured yet. Use Add to configure the API Base URL for this module.</p>';
        } else {
            $html .= '<table class="table">';
            $html .= '<thead><tr><th>API Base URL</th><th>Actions</th></tr></thead>';
            $html .= '<tbody>';
            foreach ($rows as $row) {
                $rowId = '';
                if (is_object($row) && isset($row->id) && is_scalar($row->id)) {
                    $rowId = trim((string) $row->id);
                } elseif (is_array($row) && isset($row['id']) && is_scalar($row['id'])) {
                    $rowId = trim((string) $row['id']);
                }

                $meta = null;
                if (is_object($row) && isset($row->meta)) {
                    $meta = $row->meta;
                } elseif (is_array($row) && isset($row['meta'])) {
                    $meta = $row['meta'];
                }
                $apiBaseUrl = $this->candidateBaseUrl($meta);
                if ($apiBaseUrl === '') {
                    $apiBaseUrl = $this->candidateBaseUrl($row);
                }
                if ($apiBaseUrl === '' && (is_array($meta) || is_object($meta))) {
                    foreach ((array) $meta as $entry) {
                        $entryKey = '';
                        $entryValue = '';
                        if (is_object($entry) && isset($entry->key)) {
                            $entryKey = trim((string) $entry->key);
                            $entryValue = isset($entry->value) ? trim((string) $entry->value) : '';
                        } elseif (is_array($entry) && isset($entry['key'])) {
                            $entryKey = trim((string) $entry['key']);
                            $entryValue = isset($entry['value']) ? trim((string) $entry['value']) : '';
                        }
                        if ($entryKey === 'api_base_url' && $entryValue !== '') {
                            $apiBaseUrl = $entryValue;
                            break;
                        }
                    }
                }
                if ($apiBaseUrl === '') {
                    $apiBaseUrl = 'https://api.emayler.com';
                }

                $editUrl = $baseUri . 'settings/company/modules/editrow/' . rawurlencode($moduleId) . '/' . rawurlencode($rowId) . '/';
                $deleteUrl = $baseUri . 'settings/company/modules/deleterow/';
                if (isset($this->Form) && method_exists($this->Form, 'create') && method_exists($this->Form, 'fieldHidden') && method_exists($this->Form, 'end')) {
                    $deleteForm = $this->Form->create($deleteUrl, array('class' => 'inline'));
                    $deleteForm .= $this->Form->fieldHidden('id', $moduleId);
                    $deleteForm .= $this->Form->fieldHidden('row_id', $rowId);
                    if (method_exists($this->Form, 'fieldSubmit')) {
                        $deleteForm .= $this->Form->fieldSubmit('Delete');
                    } elseif (method_exists($this->Form, 'submit')) {
                        $deleteForm .= $this->Form->submit('Delete');
                    } else {
                        $deleteForm .= '<button type="submit">Delete</button>';
                    }
                    $deleteForm .= $this->Form->end();
                } else {
                    $deleteForm = '<form method="post" action="' . htmlspecialchars($deleteUrl, ENT_QUOTES, 'UTF-8') . '">';
                    $deleteForm .= '<input type="hidden" name="id" value="' . htmlspecialchars($moduleId, ENT_QUOTES, 'UTF-8') . '" />';
                    $deleteForm .= '<input type="hidden" name="row_id" value="' . htmlspecialchars($rowId, ENT_QUOTES, 'UTF-8') . '" />';
                    $deleteForm .= '<button type="submit">Delete</button>';
                    $deleteForm .= '</form>';
                }
                $html .= '<tr>';
                $html .= '<td>' . htmlspecialchars($apiBaseUrl, ENT_QUOTES, 'UTF-8') . '</td>';
                $html .= '<td>';
                $html .= '<a href="' . htmlspecialchars($editUrl, ENT_QUOTES, 'UTF-8') . '">Edit</a> ';
                $html .= $deleteForm;
                $html .= '</td>';
                $html .= '</tr>';
            }
            $html .= '</tbody>';
            $html .= '</table>';
        }

        $html .= '</div>';
        return $html;
    }

    /**
     * Returns HTML for the add module row form.
     * Documented Blesta signature: manageAddRow(array &$vars).
     * Plain inline HTML is returned so no view files are required.
     *
     * @param array $vars Post data used to repopulate the form
     * @return string
     */
    public function manageAddRow(array &$vars)
    {
        $value = $this->valueFromInput($vars, array('api_base_url'), 'https://api.emayler.com');
        if (trim((string) $value) === '') {
            $value = 'https://api.emayler.com';
        }
        $partnerKey = $this->valueFromInput(
            $vars,
            array('partner_api_key', 'emayler_partner_api_key', 'emayler_partner_key', 'partner_key'),
            ''
        );
        return $this->moduleRowFormHtml((string) $value, (string) $partnerKey);
    }

    /**
     * Returns HTML for the edit module row form.
     * Documented Blesta signature: manageEditRow($module_row, array &$vars).
     *
     * @param stdClass $module_row The module row being edited
     * @param array $vars Post data used to repopulate the form
     * @return string
     */
    public function manageEditRow($module_row, array &$vars)
    {
        $value = $this->valueFromInput($vars, array('api_base_url'), '');
        if (trim((string) $value) === '' && is_object($module_row) && isset($module_row->meta)) {
            $meta = $module_row->meta;
            if (is_object($meta) && isset($meta->api_base_url)) {
                $value = (string) $meta->api_base_url;
            } elseif (is_array($meta) && isset($meta['api_base_url'])) {
                $value = (string) $meta['api_base_url'];
            }
        }
        if (trim((string) $value) === '') {
            $value = 'https://api.emayler.com';
        }
        $partnerKey = $this->valueFromInput(
            $vars,
            array('partner_api_key', 'emayler_partner_api_key', 'emayler_partner_key', 'partner_key'),
            ''
        );
        if (trim((string) $partnerKey) === '') {
            $partnerKeys = array('partner_api_key', 'emayler_partner_api_key', 'emayler_partner_key', 'partner_key');
            if (is_object($module_row) && isset($module_row->meta)) {
                $partnerKey = $this->candidateSettingValue($module_row->meta, $partnerKeys);
            }
            if (trim((string) $partnerKey) === '' && (is_object($module_row) || is_array($module_row))) {
                $partnerKey = $this->candidateSettingValue($module_row, $partnerKeys);
            }
        }
        return $this->moduleRowFormHtml((string) $value, (string) $partnerKey);
    }

    /**
     * Adds a module row. Documented Blesta signature: addModuleRow(array &$vars).
     * Stores the api_base_url module setting (Blesta module row meta).
     *
     * @param array $vars Module row form values, passed by reference
     * @return array|null Meta fields to store, or null after setting an error
     */
    public function addModuleRow(array &$vars)
    {
        return $this->moduleRowMetaFromVars($vars);
    }

    /**
     * Edits a module row. Documented Blesta signature:
     * editModuleRow($module_row, array &$vars).
     *
     * @param stdClass $module_row The module row being edited
     * @param array $vars Module row form values, passed by reference
     * @return array|null Meta fields to store, or null after setting an error
     */
    public function editModuleRow($module_row, array &$vars)
    {
        return $this->moduleRowMetaFromVars($vars);
    }

    /**
     * Builds the service field form shared by the documented field getters.
     *
     * Field keys are prefixed with emayler_ to avoid collisions with Blesta
     * system fields (Blesta ModuleFields guidance). The stored API key uses
     * the canonical key emayler_api_key and is returned with encrypted = 1
     * from addService(); reading accepts api_key and other aliases too.
     *
     * @param stdClass $package Selected package when available
     * @param mixed $vars Post fields (array or stdClass) used to repopulate
     * @param bool $includeApiKey Whether to include the API key field
     * @return ModuleFields|null
     */
    private function buildServiceFields($package, $vars, $includeApiKey)
    {
        if (!class_exists('ModuleFields')) {
            return null;
        }

        if (class_exists('Loader') && method_exists('Loader', 'loadHelpers')) {
            try {
                Loader::loadHelpers($this, array('Html'));
            } catch (Throwable $e) {
                // Plain field values below do not depend on the Html helper.
            }
        }

        $fields = new ModuleFields();

        $domainValue = $this->valueFromInput($vars, array('emayler_domain', 'domain', 'emayler_domain_name', 'domain_name'), '');
        $domainLabel = $fields->label('Emayler Domain', 'emayler_domain');
        $domainLabel->attach(
            $fields->fieldText('emayler_domain', $domainValue, array('id' => 'emayler_domain'))
        );
        $domainLabel->attach(
            $fields->tooltip('The customer domain to provision, for example example.com. The customer must control DNS for it.')
        );
        $fields->setField($domainLabel);

        $localPartValue = $this->valueFromInput(
            $vars,
            array('emayler_primary_mailbox', 'primary_mailbox', 'emayler_local_part', 'local_part'),
            ''
        );
        if (trim((string) $localPartValue) === '') {
            $localPartValue = 'hello';
        }
        $localPartLabel = $fields->label('Primary Mailbox', 'emayler_primary_mailbox');
        $localPartLabel->attach(
            $fields->fieldText('emayler_primary_mailbox', $localPartValue, array('id' => 'emayler_primary_mailbox'))
        );
        $localPartLabel->attach(
            $fields->tooltip('Local part before the @ sign for the first mailbox. Leave as hello for hello at the customer domain.')
        );
        $fields->setField($localPartLabel);

        if ($includeApiKey) {
            $apiKeyValue = $this->valueFromInput($vars, array('emayler_api_key', 'api_key', 'emayler_key'), '');
            $apiKeyLabel = $fields->label('Emayler API Key', 'emayler_api_key');
            $apiKeyLabel->attach(
                $fields->fieldPassword(
                    'emayler_api_key',
                    array('id' => 'emayler_api_key', 'value' => $apiKeyValue)
                )
            );
            $apiKeyLabel->attach(
                $fields->tooltip(
                    'Paste an unrevoked, write-scoped API key (emk_...) from this customer own Emayler organization. ' .
                    'Never paste a key from a different organization. On the edit form, blank means keep the stored key.'
                )
            );
            $fields->setField($apiKeyLabel);
        }

        $partnerKeyValue = $this->valueFromInput(
            $vars,
            array('partner_api_key', 'emayler_partner_api_key', 'emayler_partner_key', 'partner_key'),
            ''
        );
        $partnerKeyLabel = $fields->label('Emayler Partner API Key', 'partner_api_key');
        $partnerKeyLabel->attach(
            $fields->fieldPassword(
                'partner_api_key',
                array('id' => 'partner_api_key', 'value' => $partnerKeyValue)
            )
        );
        $partnerKeyLabel->attach(
            $fields->tooltip(
                'Optional partner key (emp_live_...) used only for suspend and unsuspend. ' .
                'Leave blank to use the module row partner key, or leave empty in the per-customer emk_ flow. ' .
                'On the edit form, blank means keep the stored key.'
            )
        );
        $fields->setField($partnerKeyLabel);

        $orgIdValue = $this->valueFromInput(
            $vars,
            array('emayler_org_id', 'emayler_organization_id', 'organization_id', 'org_id'),
            ''
        );
        $orgIdLabel = $fields->label('Emayler Organization ID', 'emayler_org_id');
        $orgIdLabel->attach(
            $fields->fieldText('emayler_org_id', $orgIdValue, array('id' => 'emayler_org_id'))
        );
        $orgIdLabel->attach(
            $fields->tooltip(
                'Optional Emayler organization id (org_...) for this service. ' .
                'Required together with a partner key (emp_live_...) for suspend and unsuspend. ' .
                'Leave blank in the per-customer emk_ flow.'
            )
        );
        $fields->setField($orgIdLabel);

        return $fields;
    }

    /**
     * Performs the remote create: POST /v1/domains then POST /v1/mailboxes.
     *
     * Verified Emayler API shapes from openapi.yaml:
     * - POST /v1/domains body CreateDomainRequest: required name (string).
     *   The reserved auto_configure field is not sent.
     * - POST /v1/domains requires header Idempotency-Key.
     * - POST /v1/mailboxes body CreateMailboxRequest: domain_id plus
     *   local_part constructs the address, or a full address may be sent
     *   instead. This module sends domain_id plus local_part only.
     * - POST /v1/mailboxes requires header Idempotency-Key.
     * - Errors are RFC 9457 Problem objects: type, code, status, title,
     *   detail, and optional errors.
     *
     * @param array $vars Service field values (aliases accepted)
     * @param string|null $serviceHint Stable hint for idempotency keys
     * @return array|null Service fields to store, or null on failure
     */
    private function provisionEmaylerService($vars, $serviceHint = null)
    {
        $values = $this->normalizedValuesFromAssoc(is_array($vars) ? $vars : array());
        $domainName = $values['domain'];
        $localPart = $values['local_part'];
        $apiKey = $values['api_key'];

        if ($domainName === '' || !$this->isValidDomainName($domainName)) {
            $this->setEmaylerError(
                'Emayler Domain "' . $domainName . '" is not valid. Enter a plain host name such as example.com on the service, then try again. Nothing was created in Emayler.'
            );
            return null;
        }
        if (!$this->isValidLocalPart($localPart)) {
            $this->setEmaylerError(
                'Primary Mailbox "' . $localPart . '" is not valid. Use only the part before the @ sign, then try again. Nothing was created in Emayler.'
            );
            return null;
        }
        if ($apiKey === '') {
            $this->setEmaylerError(
                'Emayler API Key is required. Paste an unrevoked, write-scoped API key (emk_...) from this customer own Emayler organization, then try again. Nothing was created in Emayler.'
            );
            return null;
        }

        $hintText = ($serviceHint !== null && (string) $serviceHint !== '') ? (string) $serviceHint : 'domain';
        $idempotencyBase = 'blesta-emayler-' . substr(hash('sha256', $hintText . '|' . $domainName . '|' . $localPart), 0, 32);

        $this->logEmayler(
            'POST /v1/domains',
            'POST /v1/domains name=' . $domainName,
            'input',
            true
        );
        $domainResult = $this->emaylerRequest(
            'POST',
            '/v1/domains',
            $apiKey,
            array('name' => $domainName),
            $idempotencyBase . '-domain'
        );

        $domain = null;
        if ($this->isSuccessStatus($domainResult['status'])) {
            $domain = is_array($domainResult['json']) ? $domainResult['json'] : null;
        } elseif ($domainResult['status'] === 409) {
            // Retry after a partial failure can meet an existing domain.
            // The key is scoped to one organization, so listing that same
            // organization and matching the exact name is safe to reuse.
            $lookup = $this->findDomainByName($apiKey, $domainName);
            if ($lookup['ok'] && $lookup['domain'] !== null) {
                $domain = $lookup['domain'];
                $this->logEmayler('POST /v1/domains', 'domain already exists, reusing: ' . $domainName, 'output', true);
            }
        }

        if ($domain === null) {
            $this->setEmaylerError($this->formatProblem($domainResult, 'Create Emayler domain'));
            return null;
        }

        $domainId = isset($domain['id']) ? (string) $domain['id'] : '';
        if ($domainId === '') {
            $this->setEmaylerError(
                'Emayler create domain for "' . $domainName . '" returned no domain id, so the primary mailbox cannot be created safely. ' .
                'Check the customer organization in Emayler, then retry this service with the same values.'
            );
            return null;
        }

        $mailboxResult = $this->emaylerRequest(
            'POST',
            '/v1/mailboxes',
            $apiKey,
            array('domain_id' => $domainId, 'local_part' => $localPart),
            $idempotencyBase . '-mailbox'
        );

        $mailboxId = null;
        $mailboxAddress = null;
        if ($this->isSuccessStatus($mailboxResult['status']) && is_array($mailboxResult['json'])) {
            $mailboxId = isset($mailboxResult['json']['id']) ? (string) $mailboxResult['json']['id'] : null;
            $mailboxAddress = isset($mailboxResult['json']['address']) ? (string) $mailboxResult['json']['address'] : null;
        } elseif ($mailboxResult['status'] === 409) {
            $expectedAddress = $localPart . '@' . $domainName;
            $existing = $this->findMailboxByAddress($apiKey, $expectedAddress);
            if ($existing !== null) {
                $mailboxId = isset($existing['id']) ? (string) $existing['id'] : null;
                $mailboxAddress = isset($existing['address']) ? (string) $existing['address'] : $expectedAddress;
                $this->logEmayler('POST /v1/mailboxes', 'mailbox already exists, reusing: ' . $expectedAddress, 'output', true);
            }
        }

        if ($mailboxId === null || $mailboxId === '') {
            $this->setEmaylerError(
                $this->formatProblem($mailboxResult, 'Create primary Emayler mailbox') .
                ' The domain "' . $domainName . '" was already created or found in this Emayler organization. ' .
                'Retry provisioning with the same domain and Primary Mailbox values instead of inventing a new domain name.'
            );
            return null;
        }

        if ($mailboxAddress === null || $mailboxAddress === '') {
            $mailboxAddress = $localPart . '@' . $domainName;
        }

        return $this->serviceFieldsToStore($values, $domainId, $mailboxId, $mailboxAddress);
    }

    /**
     * Lists domains in the caller organization and finds one exact name.
     * Verified shape: GET /v1/domains returns DomainListResponse, a bare
     * array of objects with id, org_id, name, verified, dkim_selector,
     * verification_token, provided_by_emayler, and created_at.
     *
     * @param string $apiKey Write-scoped organization API key
     * @param string $domainName Normalized domain name to find
     * @return array ok (bool), domain (array|null), result (request array)
     */
    private function findDomainByName($apiKey, $domainName)
    {
        $result = $this->emaylerRequest('GET', '/v1/domains', $apiKey, null, null);
        if (!$this->isSuccessStatus($result['status'])) {
            return array('ok' => false, 'domain' => null, 'result' => $result);
        }

        foreach ($this->extractListItems($result['json']) as $item) {
            if (is_array($item) && isset($item['name']) && $this->normalizeDomain((string) $item['name']) === $domainName) {
                return array('ok' => true, 'domain' => $item, 'result' => $result);
            }
        }

        return array('ok' => true, 'domain' => null, 'result' => $result);
    }

    /**
     * Finds one mailbox by exact address in the caller organization.
     * Verified shape: GET /v1/mailboxes returns MailboxListResponse, a bare
     * array of objects with id, address, and created_at.
     *
     * @param string $apiKey Write-scoped organization API key
     * @param string $address Full mailbox address to find
     * @return array|null Mailbox item or null when absent or listing failed
     */
    private function findMailboxByAddress($apiKey, $address)
    {
        $result = $this->emaylerRequest('GET', '/v1/mailboxes', $apiKey, null, null);
        if (!$this->isSuccessStatus($result['status'])) {
            return null;
        }

        $needle = strtolower(trim($address));
        foreach ($this->extractListItems($result['json']) as $item) {
            if (is_array($item) && isset($item['address']) && strtolower(trim((string) $item['address'])) === $needle) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Deletes every mailbox that belongs to a domain. Mailboxes are matched
     * by domain_id when present, otherwise by the address suffix at the
     * domain (the verified list shape carries id, address, created_at and
     * may omit domain_id).
     *
     * @param string $apiKey Write-scoped organization API key
     * @param string $domainName Normalized domain name
     * @param string $domainId Emayler domain id (dom_...)
     * @return bool True when all matching mailboxes are gone
     */
    private function deleteMailboxesForDomain($apiKey, $domainName, $domainId)
    {
        $result = $this->emaylerRequest('GET', '/v1/mailboxes', $apiKey, null, null);
        if (!$this->isSuccessStatus($result['status'])) {
            $this->setEmaylerError($this->formatProblem($result, 'List Emayler mailboxes for cancellation'));
            return false;
        }

        $suffix = '@' . $domainName;
        foreach ($this->extractListItems($result['json']) as $item) {
            if (!is_array($item) || !isset($item['id'])) {
                continue;
            }

            $matchesDomainId = isset($item['domain_id']) && (string) $item['domain_id'] === (string) $domainId;
            $address = isset($item['address']) ? strtolower(trim((string) $item['address'])) : '';
            $matchesAddress = $domainName !== '' && substr($address, -strlen($suffix)) === $suffix;

            if (!$matchesDomainId && !$matchesAddress) {
                continue;
            }

            $mailboxId = (string) $item['id'];
            $deleteResult = $this->emaylerRequest('DELETE', '/v1/mailboxes/' . rawurlencode($mailboxId), $apiKey, null, null);
            if ($this->isSuccessStatus($deleteResult['status']) || $deleteResult['status'] === 404) {
                $this->logEmayler('DELETE /v1/mailboxes/{id}', 'mailbox deleted: ' . $mailboxId, 'output', true);
                continue;
            }

            $this->setEmaylerError(
                $this->formatProblem($deleteResult, 'Delete Emayler mailbox ' . $mailboxId) .
                ' Cancellation stopped before deleting the domain. Fix the mailbox problem in Emayler, then cancel again.'
            );
            return false;
        }

        return true;
    }

    /**
     * Deletes one domain with the required confirm query value.
     * Verified shape: DELETE /v1/domains/{id}?confirm=<domain name> returns
     * 204 on success. The confirm value must exactly equal the domain name.
     *
     * @param string $apiKey Write-scoped organization API key
     * @param string $domainId Emayler domain id (dom_...)
     * @param string $domainName Domain name sent as confirm
     * @return array Request result array from emaylerRequest()
     */
    private function deleteDomainById($apiKey, $domainId, $domainName)
    {
        $path = '/v1/domains/' . rawurlencode($domainId) . '?confirm=' . rawurlencode($domainName);
        return $this->emaylerRequest('DELETE', $path, $apiKey, null, null);
    }

    /**
     * Resolves the optional partner credentials for a service.
     *
     * Resolution order: stored service fields first (partner_api_key and
     * emayler_org_id, with their documented aliases accepted), then a
     * defensive read of scalar properties placed directly on the service
     * array or object, then an emp_live_ value stored as the service API
     * key, and finally partner_api_key from the module row settings. The
     * organization id only ever comes from the service. Nothing here logs
     * either value beyond the organization id already used in log lines.
     *
     * @param mixed $service Service stdClass, array, or null
     * @return array partner_api_key and emayler_org_id, possibly empty
     */
    private function partnerCredentialsForService($service)
    {
        $values = $this->normalizedValuesFromAssoc($this->serviceFieldAssoc($service));
        $partnerKey = isset($values['partner_api_key']) ? trim((string) $values['partner_api_key']) : '';
        $orgId = isset($values['emayler_org_id']) ? trim((string) $values['emayler_org_id']) : '';

        if ($partnerKey === '' || $orgId === '') {
            $direct = array();
            if (is_array($service)) {
                $direct = $service;
            } elseif (is_object($service)) {
                $direct = (array) $service;
            }
            $scalarDirect = array();
            foreach ($direct as $directKey => $directValue) {
                if (is_scalar($directValue) || $directValue === null) {
                    $scalarDirect[(string) $directKey] = $directValue;
                }
            }
            if (!empty($scalarDirect)) {
                $directValues = $this->normalizedValuesFromAssoc($scalarDirect);
                if ($partnerKey === '' && isset($directValues['partner_api_key'])) {
                    $partnerKey = trim((string) $directValues['partner_api_key']);
                }
                if ($orgId === '' && isset($directValues['emayler_org_id'])) {
                    $orgId = trim((string) $directValues['emayler_org_id']);
                }
                if ($partnerKey === '' && isset($directValues['api_key']) && strpos(trim((string) $directValues['api_key']), 'emp_live_') === 0) {
                    $partnerKey = trim((string) $directValues['api_key']);
                }
            }
        }

        if ($partnerKey === '' && isset($values['api_key']) && strpos(trim((string) $values['api_key']), 'emp_live_') === 0) {
            $partnerKey = trim((string) $values['api_key']);
        }

        if ($partnerKey === '') {
            $settings = $this->getModuleSettingsValues();
            if (isset($settings['partner_api_key'])) {
                $partnerKey = trim((string) $settings['partner_api_key']);
            }
        }

        return array(
            'partner_api_key' => $partnerKey,
            'emayler_org_id' => $orgId
        );
    }

    /**
     * Returns module settings merged over defaults.
     *
     * Blesta stores module row settings as row meta (see addModuleRow()),
     * so api_base_url is read defensively from $this->getModuleRow()->meta.
     * When a Blesta version exposes getModuleSettings(), it is also consulted
     * defensively inside a try block; unknown shapes are ignored. Callers
     * in this file use this helper so the default
     * https://api.emayler.com always applies when nothing is configured.
     *
     * @return array Settings with api_base_url
     */
    private function getModuleSettingsValues()
    {
        $settings = array(
            'api_base_url' => 'https://api.emayler.com',
            'partner_api_key' => ''
        );
        $partnerKeys = array('partner_api_key', 'emayler_partner_api_key', 'emayler_partner_key', 'partner_key');

        try {
            if (method_exists($this, 'getModuleRow')) {
                $row = $this->getModuleRow();
                if ($row && isset($row->meta)) {
                    $candidate = $this->candidateBaseUrl($row->meta);
                    if ($candidate !== '') {
                        $settings['api_base_url'] = $candidate;
                    }
                    $partnerCandidate = $this->candidateSettingValue($row->meta, $partnerKeys);
                    if ($partnerCandidate !== '') {
                        $settings['partner_api_key'] = $partnerCandidate;
                    }
                }
                if ($row) {
                    $partnerCandidate = $this->candidateSettingValue($row, $partnerKeys);
                    if ($partnerCandidate !== '') {
                        $settings['partner_api_key'] = $partnerCandidate;
                    }
                }
            }
        } catch (Throwable $e) {
            // Keep the default base URL.
        }

        try {
            if (method_exists($this, 'getModuleSettings')) {
                $maybeSettings = $this->getModuleSettings();
                $candidate = $this->candidateBaseUrl($maybeSettings);
                if ($candidate !== '') {
                    $settings['api_base_url'] = $candidate;
                }
                $partnerCandidate = $this->candidateSettingValue($maybeSettings, $partnerKeys);
                if ($partnerCandidate !== '') {
                    $settings['partner_api_key'] = $partnerCandidate;
                }
            }
        } catch (Throwable $e) {
            // Keep the row meta or default base URL.
        }

        $settings['api_base_url'] = rtrim(trim((string) $settings['api_base_url']), '/');
        if ($settings['api_base_url'] === '' || !preg_match('#^https?://#i', $settings['api_base_url'])) {
            $settings['api_base_url'] = 'https://api.emayler.com';
        }
        $settings['partner_api_key'] = trim((string) $settings['partner_api_key']);

        return $settings;
    }

    /**
     * Extracts an api_base_url candidate from row meta or settings shapes.
     *
     * @param mixed $data Object or array that may carry the setting
     * @return string Trimmed candidate or empty string
     */
    private function candidateBaseUrl($data)
    {
        $keys = array('api_base_url', 'base_url', 'api_url');

        if (is_object($data)) {
            foreach ($keys as $key) {
                if (isset($data->$key) && is_scalar($data->$key) && trim((string) $data->$key) !== '') {
                    return trim((string) $data->$key);
                }
            }
            $data = (array) $data;
        }

        if (is_array($data)) {
            foreach ($keys as $key) {
                if (isset($data[$key]) && is_scalar($data[$key]) && trim((string) $data[$key]) !== '') {
                    return trim((string) $data[$key]);
                }
            }
        }

        return '';
    }

    /**
     * Extracts a setting candidate from object properties, an associative
     * array, a list of key/value meta entries, or a nested meta value.
     *
     * @param mixed $data Object or array that may carry the setting
     * @param array $keys Accepted keys in priority order
     * @return string Trimmed candidate or empty string
     */
    private function candidateSettingValue($data, $keys)
    {
        if (is_object($data)) {
            foreach ($keys as $key) {
                if (isset($data->$key) && is_scalar($data->$key) && trim((string) $data->$key) !== '') {
                    return trim((string) $data->$key);
                }
            }
            $asArray = (array) $data;
            $nested = $this->candidateSettingValue($asArray, $keys);
            if ($nested !== '') {
                return $nested;
            }
            if (isset($asArray['meta'])) {
                return $this->candidateSettingValue($asArray['meta'], $keys);
            }
            return '';
        }

        if (is_array($data)) {
            foreach ($keys as $key) {
                if (isset($data[$key]) && is_scalar($data[$key]) && trim((string) $data[$key]) !== '') {
                    return trim((string) $data[$key]);
                }
            }
            foreach ($data as $entry) {
                $entryKey = '';
                $entryValue = '';
                if (is_object($entry) && isset($entry->key)) {
                    $entryKey = trim((string) $entry->key);
                    $entryValue = isset($entry->value) && is_scalar($entry->value) ? trim((string) $entry->value) : '';
                } elseif (is_array($entry) && isset($entry['key'])) {
                    $entryKey = trim((string) $entry['key']);
                    $entryValue = isset($entry['value']) && is_scalar($entry['value']) ? trim((string) $entry['value']) : '';
                }
                if ($entryKey !== '' && $entryValue !== '' && in_array($entryKey, $keys, true)) {
                    return $entryValue;
                }
            }
            if (isset($data['meta']) && (is_array($data['meta']) || is_object($data['meta']))) {
                return $this->candidateSettingValue($data['meta'], $keys);
            }
        }

        return '';
    }

    /**
     * Validates and builds module row meta from row form values.
     *
     * @param array $vars Module row form values
     * @return array|null Meta fields to store, or null after setting an error
     */
    private function moduleRowMetaFromVars($vars)
    {
        $value = $this->valueFromInput($vars, array('api_base_url'), '');
        $value = trim((string) $value);
        if ($value === '') {
            $value = 'https://api.emayler.com';
        }

        if (!preg_match('#^https?://#i', $value)) {
            $this->setEmaylerError(
                'API Base URL must start with https:// (or http:// for a local test server). ' .
                'Use https://api.emayler.com for production, then save the module row again.'
            );
            return null;
        }

        // Optional partner key. A blank field on the edit form keeps the
        // value already stored on the module row.
        $partnerKey = trim((string) $this->valueFromInput(
            $vars,
            array('partner_api_key', 'emayler_partner_api_key', 'emayler_partner_key', 'partner_key'),
            ''
        ));
        if ($partnerKey === '') {
            $existingSettings = $this->getModuleSettingsValues();
            if (isset($existingSettings['partner_api_key'])) {
                $partnerKey = trim((string) $existingSettings['partner_api_key']);
            }
        }

        $meta = array(
            array('key' => 'api_base_url', 'value' => rtrim($value, '/'), 'encrypted' => 0)
        );
        if ($partnerKey !== '') {
            $meta[] = array('key' => 'partner_api_key', 'value' => $partnerKey, 'encrypted' => 1);
        }

        return $meta;
    }

    /**
     * Returns the small inline HTML used by the module row forms.
     *
     * @param string $currentValue Current api_base_url value
     * @return string
     */
    private function moduleRowFormHtml($currentValue, $partnerKey = '')
    {
        $safe = htmlspecialchars($currentValue, ENT_QUOTES, 'UTF-8');
        $safePartnerKey = htmlspecialchars((string) $partnerKey, ENT_QUOTES, 'UTF-8');

        return '<div class="form-group">' .
            '<label for="emayler_api_base_url">API Base URL</label>' .
            '<input type="text" name="api_base_url" id="emayler_api_base_url" value="' . $safe . '" />' .
            '</div>' .
            '<p class="help-block">Leave as https://api.emayler.com unless Emayler gives this install a different API base URL.</p>' .
            '<div class="form-group">' .
            '<label for="emayler_partner_api_key">Emayler Partner API Key (optional)</label>' .
            '<input type="password" name="partner_api_key" id="emayler_partner_api_key" value="' . $safePartnerKey . '" />' .
            '</div>' .
            '<p class="help-block">Optional partner key (emp_live_...) used only for suspend and unsuspend together with an Emayler Organization ID on each service. Leave blank to keep the stored key, or leave empty if partner suspend is not used.</p>';
    }

    /**
     * Builds the service fields array Blesta stores for a service. The API
     * key entry is marked encrypted = 1 so Blesta encrypts it at rest.
     *
     * @param array $values Normalized domain, local_part, and api_key values
     * @param string|null $domainId Emayler domain id when known
     * @param string|null $mailboxId Emayler mailbox id when known
     * @param string|null $mailboxAddress Primary mailbox address when known
     * @return array
     */
    private function serviceFieldsToStore($values, $domainId = null, $mailboxId = null, $mailboxAddress = null)
    {
        $fields = array(
            array('key' => 'emayler_domain', 'value' => $values['domain'], 'encrypted' => 0),
            array('key' => 'emayler_primary_mailbox', 'value' => $values['local_part'], 'encrypted' => 0),
            array('key' => 'emayler_api_key', 'value' => $values['api_key'], 'encrypted' => 1)
        );

        if ($domainId !== null && (string) $domainId !== '') {
            $fields[] = array('key' => 'emayler_domain_id', 'value' => (string) $domainId, 'encrypted' => 0);
        }
        if ($mailboxId !== null && (string) $mailboxId !== '') {
            $fields[] = array('key' => 'emayler_mailbox_id', 'value' => (string) $mailboxId, 'encrypted' => 0);
        }
        if ($mailboxAddress !== null && (string) $mailboxAddress !== '') {
            $fields[] = array('key' => 'emayler_mailbox_address', 'value' => (string) $mailboxAddress, 'encrypted' => 0);
        }

        $partnerKeyValue = '';
        if (isset($values['partner_api_key'])) {
            $partnerKeyValue = trim((string) $values['partner_api_key']);
        } elseif (isset($values['partner_key'])) {
            $partnerKeyValue = trim((string) $values['partner_key']);
        }
        if ($partnerKeyValue !== '') {
            $fields[] = array('key' => 'partner_api_key', 'value' => $partnerKeyValue, 'encrypted' => 1);
        }

        $orgIdValue = '';
        if (isset($values['emayler_org_id'])) {
            $orgIdValue = trim((string) $values['emayler_org_id']);
        } elseif (isset($values['org_id'])) {
            $orgIdValue = trim((string) $values['org_id']);
        } elseif (isset($values['organization_id'])) {
            $orgIdValue = trim((string) $values['organization_id']);
        }
        if ($orgIdValue !== '') {
            $fields[] = array('key' => 'emayler_org_id', 'value' => $orgIdValue, 'encrypted' => 0);
        }

        return $fields;
    }

    /**
     * Converts a Blesta service object into a flat key/value array.
     * Uses the documented serviceFieldsToObject() helper when available,
     * then falls back to reading fields defensively (arrays of key/value
     * entries, objects, or a plain associative array).
     *
     * @param mixed $service Service stdClass, array, or null
     * @return array Flat associative array of stored service fields
     */
    private function serviceFieldAssoc($service)
    {
        $fields = null;
        if (is_object($service) && isset($service->fields)) {
            $fields = $service->fields;
        } elseif (is_array($service) && isset($service['fields'])) {
            $fields = $service['fields'];
        }

        if ($fields === null) {
            return array();
        }

        if (method_exists($this, 'serviceFieldsToObject')) {
            try {
                $converted = $this->serviceFieldsToObject($fields);
                if (is_object($converted)) {
                    $converted = (array) $converted;
                }
                if (is_array($converted) && !empty($converted)) {
                    $result = array();
                    foreach ($converted as $key => $value) {
                        if (is_scalar($value) || $value === null) {
                            $result[(string) $key] = $value;
                        }
                    }
                    if (!empty($result)) {
                        return $result;
                    }
                }
            } catch (Throwable $e) {
                // Fall through to defensive manual conversion.
            }
        }

        if (is_object($fields)) {
            $fields = (array) $fields;
        }

        $result = array();
        if (is_array($fields)) {
            foreach ($fields as $key => $value) {
                if (is_array($value) && isset($value['key'])) {
                    $result[(string) $value['key']] = isset($value['value']) ? $value['value'] : null;
                } elseif (is_object($value) && isset($value->key)) {
                    $result[(string) $value->key] = isset($value->value) ? $value->value : null;
                } elseif (is_scalar($value) || $value === null) {
                    $result[(string) $key] = $value;
                }
            }
        }

        return $result;
    }

    /**
     * Normalizes the three provisioning inputs from any accepted alias set.
     *
     * @param array $assoc Flat values from a form or stored service fields
     * @return array domain, local_part, api_key, domain_id
     */
    private function normalizedValuesFromAssoc($assoc)
    {
        $assoc = is_array($assoc) ? $assoc : array();

        $domain = $this->normalizeDomain(
            $this->valueFromAssoc($assoc, array('emayler_domain', 'domain', 'emayler_domain_name', 'domain_name'), '')
        );
        $localPart = $this->normalizeLocalPart(
            $this->valueFromAssoc(
                $assoc,
                array('emayler_primary_mailbox', 'primary_mailbox', 'emayler_local_part', 'local_part'),
                'hello'
            )
        );
        $apiKey = trim(
            (string) $this->valueFromAssoc($assoc, array('emayler_api_key', 'api_key', 'emayler_key'), '')
        );
        $partnerApiKey = trim(
            (string) $this->valueFromAssoc(
                $assoc,
                array('partner_api_key', 'emayler_partner_api_key', 'emayler_partner_key', 'partner_key'),
                ''
            )
        );
        $emaylerOrgId = trim(
            (string) $this->valueFromAssoc(
                $assoc,
                array('emayler_org_id', 'emayler_organization_id', 'organization_id', 'org_id'),
                ''
            )
        );
        $domainId = trim(
            (string) $this->valueFromAssoc($assoc, array('emayler_domain_id', 'domain_id'), '')
        );

        return array(
            'domain' => $domain,
            'local_part' => $localPart,
            'api_key' => $apiKey,
            'partner_api_key' => $partnerApiKey,
            'partner_key' => $partnerApiKey,
            'emayler_org_id' => $emaylerOrgId,
            'org_id' => $emaylerOrgId,
            'organization_id' => $emaylerOrgId,
            'domain_id' => $domainId
        );
    }

    /**
     * Reads the first non-empty scalar value for a key list from an array.
     *
     * @param array $assoc Flat associative values
     * @param array $keys Accepted keys in priority order
     * @param mixed $default Returned when no key has a non-empty value
     * @return mixed
     */
    private function valueFromAssoc($assoc, $keys, $default = null)
    {
        if (!is_array($assoc)) {
            return $default;
        }

        foreach ($keys as $key) {
            if (isset($assoc[$key]) && is_scalar($assoc[$key]) && trim((string) $assoc[$key]) !== '') {
                return $assoc[$key];
            }
        }

        return $default;
    }

    /**
     * Reads the first non-empty scalar value for a key list from form input
     * given as an array or as an stdClass (Blesta field getters receive an
     * stdClass of post fields).
     *
     * @param mixed $vars Form input as array or object
     * @param array $keys Accepted keys in priority order
     * @param mixed $default Returned when no key has a non-empty value
     * @return mixed
     */
    private function valueFromInput($vars, $keys, $default = null)
    {
        if (is_object($vars)) {
            $vars = (array) $vars;
        }
        if (!is_array($vars)) {
            return $default;
        }

        // ModuleFields post data can nest the value under meta[...] for row
        // and package forms; accept that shape for the setting keys too.
        if (isset($vars['meta']) && is_array($vars['meta'])) {
            $fromMeta = $this->valueFromAssoc($vars['meta'], $keys, null);
            if ($fromMeta !== null) {
                return $fromMeta;
            }
        }

        return $this->valueFromAssoc($vars, $keys, $default);
    }

    /**
     * Normalizes a domain name pasted into a form: drops any scheme or
     * path, drops a wildcard prefix and a trailing dot, lowercases.
     *
     * @param string $value Raw domain input
     * @return string
     */
    private function normalizeDomain($value)
    {
        $value = trim((string) $value);

        if (strpos($value, '://') !== false) {
            $host = parse_url($value, PHP_URL_HOST);
            $value = is_string($host) ? $host : $value;
        } elseif (strpos($value, '/') !== false) {
            $parts = explode('/', $value);
            $value = $parts[0];
        }

        if (strpos($value, '*.') === 0) {
            $value = substr($value, 2);
        }

        return strtolower(rtrim($value, '.'));
    }

    /**
     * Normalizes a primary mailbox value to a local part: drops anything
     * from an @ sign onward, trims stray @ signs, lowercases.
     *
     * @param string $value Raw local part or full address input
     * @return string
     */
    private function normalizeLocalPart($value)
    {
        $value = trim((string) $value);

        if (strpos($value, '@') !== false) {
            $parts = explode('@', $value);
            $value = $parts[0];
        }

        return strtolower(trim($value, " \t"));
    }

    /**
     * @param string $domain Normalized domain name
     * @return bool
     */
    private function isValidDomainName($domain)
    {
        return (bool) preg_match('/^[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)+$/', (string) $domain);
    }

    /**
     * @param string $localPart Normalized local part
     * @return bool
     */
    private function isValidLocalPart($localPart)
    {
        return (bool) preg_match('/^[a-z0-9._%+\-]+$/', (string) $localPart);
    }

    /**
     * @param int $status HTTP status code
     * @return bool
     */
    private function isSuccessStatus($status)
    {
        $status = (int) $status;
        return $status >= 200 && $status < 300;
    }

    /**
     * Extracts list items from a verified bare-array list response, while
     * tolerating data/mailboxes/domains/items wrappers defensively.
     *
     * @param mixed $json Decoded JSON body
     * @return array
     */
    private function extractListItems($json)
    {
        if (!is_array($json)) {
            return array();
        }

        $isList = true;
        foreach (array_keys($json) as $key) {
            if (!is_int($key)) {
                $isList = false;
                break;
            }
        }
        if ($isList) {
            return $json;
        }

        foreach (array('data', 'domains', 'mailboxes', 'items') as $key) {
            if (isset($json[$key]) && is_array($json[$key])) {
                return $json[$key];
            }
        }

        return array();
    }

    /**
     * Performs one Emayler API request and never logs the API key.
     * Curl is preferred; a stream context is the fallback when the curl
     * extension is unavailable.
     *
     * @param string $method HTTP method
     * @param string $path API path beginning with /v1/
     * @param string $apiKey Organization API key sent as a Bearer token
     * @param array|null $body JSON body fields, or null for no body
     * @param string|null $idempotencyKey Idempotency-Key header when given
     * @return array status (int), json (mixed), raw (string), error (string)
     */
    private function emaylerRequest($method, $path, $apiKey, $body = null, $idempotencyKey = null)
    {
        $settings = $this->getModuleSettingsValues();
        $url = rtrim($settings['api_base_url'], '/') . $path;
        $method = strtoupper($method);

        $headers = array(
            'Authorization: Bearer ' . $apiKey,
            'Accept: application/json'
        );

        $payload = null;
        if ($body !== null) {
            $payload = json_encode($body);
            if ($payload === false) {
                $payload = '{}';
            }
            $headers[] = 'Content-Type: application/json';
        }

        if ($idempotencyKey !== null && (string) $idempotencyKey !== '') {
            $headers[] = 'Idempotency-Key: ' . (string) $idempotencyKey;
        }

        $status = 0;
        $raw = '';
        $transportError = '';

        $this->logEmayler(strtolower($method) . ' ' . $path, $method . ' ' . $path, 'input', true);

        if (function_exists('curl_init')) {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_TIMEOUT, 20);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);

            if ($method === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
                if ($payload !== null) {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
                }
            } elseif ($method === 'GET') {
                curl_setopt($ch, CURLOPT_HTTPGET, true);
            } else {
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
                if ($payload !== null) {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
                }
            }

            $raw = curl_exec($ch);
            if ($raw === false) {
                $transportError = curl_error($ch);
                $raw = '';
            }
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
        } else {
            $contextOptions = array(
                'http' => array(
                    'method' => $method,
                    'header' => implode("\r\n", $headers) . "\r\n",
                    'timeout' => 20,
                    'ignore_errors' => true
                )
            );
            if ($payload !== null) {
                $contextOptions['http']['content'] = $payload;
            }

            $context = stream_context_create($contextOptions);
            $raw = @file_get_contents($url, false, $context);
            if ($raw === false) {
                $transportError = 'stream request failed';
                $raw = '';
            }

            if (isset($http_response_header) && is_array($http_response_header)) {
                foreach ($http_response_header as $headerLine) {
                    if (preg_match('#^HTTP/\S+\s+(\d+)#', $headerLine, $matches)) {
                        $status = (int) $matches[1];
                    }
                }
            }
        }

        $json = null;
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $json = $decoded;
            }
        }

        $this->logEmayler(
            strtolower($method) . ' ' . $path,
            'HTTP ' . $status,
            'output',
            $this->isSuccessStatus($status)
        );

        return array(
            'status' => $status,
            'json' => $json,
            'raw' => is_string($raw) ? $raw : '',
            'error' => $transportError
        );
    }

    /**
     * Formats an Emayler Problem response (or transport failure) as one
     * actionable message for the Blesta admin or client.
     * Verified Problem shape: type, code, status, title, detail, errors.
     *
     * @param array $result Result array from emaylerRequest()
     * @param string $action Human readable action that failed
     * @return string
     */
    private function formatProblem($result, $action)
    {
        $status = isset($result['status']) ? (int) $result['status'] : 0;

        if (!empty($result['error'])) {
            return 'Could not reach the Emayler API while trying to ' . strtolower($action) . ' (HTTP ' . $status . '): ' .
                (string) $result['error'] . '. Check the module row API Base URL (production default https://api.emayler.com) ' .
                'and outbound HTTPS from this Blesta server, then retry.';
        }

        $json = isset($result['json']) ? $result['json'] : null;
        if (is_array($json) && (isset($json['detail']) || isset($json['title']) || isset($json['code']))) {
            $code = isset($json['code']) ? (string) $json['code'] : '';
            $title = isset($json['title']) ? (string) $json['title'] : '';
            $detail = isset($json['detail']) ? (string) $json['detail'] : '';

            $message = $action . ' failed with HTTP ' . $status;
            if ($code !== '') {
                $message .= ' (code ' . $code . ')';
            }
            $message .= ': ';
            if ($detail !== '' && $detail !== $title) {
                $message .= $detail;
                if ($title !== '') {
                    $message .= ' (' . $title . ').';
                }
            } elseif ($detail !== '') {
                $message .= $detail . '.';
            } elseif ($title !== '') {
                $message .= $title . '.';
            } else {
                $message .= 'Emayler returned no detail.';
            }

            if ($status === 401 || $status === 403) {
                $message .= ' Check that the stored key is an unrevoked, write-scoped emk_ token for this customer own Emayler organization (or, for partner suspend and unsuspend, an emp_live_ partner key with suspend scope), not a key from another organization.';
            } elseif ($status === 404) {
                $message .= ' Check that the domain or mailbox still exists in that Emayler organization, or clear stale stored fields on the service.';
            } elseif ($status === 409) {
                $message .= ' The value may already exist in that Emayler organization, or the customer plan limit may block it. Check the domain, mailbox, and plan in Emayler.';
            } elseif ($status === 400 || $status === 422) {
                $message .= ' Check the Emayler Domain and Primary Mailbox values on this service and enter them again.';
            } elseif ($status >= 500) {
                $message .= ' This looks like a server side Emayler failure. Wait briefly and retry; create calls use Idempotency-Key values so a retry is safe.';
            } else {
                $message .= ' Check the Emayler Domain, Primary Mailbox, and stored API key on this service, then retry.';
            }

            return $message;
        }

        $raw = isset($result['raw']) ? trim((string) $result['raw']) : '';
        if ($raw !== '') {
            return $action . ' failed with HTTP ' . $status . ': ' . substr($raw, 0, 300) .
                ' Check the Emayler Domain, Primary Mailbox, and stored API key on this service, then retry.';
        }

        return $action . ' failed with HTTP ' . $status . ' and no response body. ' .
            'Check the module row API Base URL and the stored API key, then retry.';
    }

    /**
     * Records an error where Blesta will show it. Primary path is the
     * documented Blesta Input errors API ($this->Input->setErrors()). When
     * the Input component is unavailable, falls back to $this->setErrors()
     * when the host Blesta version provides it, and always keeps a local
     * copy in $this->emaylerErrors for hasInputErrors() checks.
     *
     * @param string $message Actionable error message
     */
    private function setEmaylerError($message)
    {
        $message = trim((string) $message);
        if ($message === '') {
            return;
        }

        $this->emaylerErrors[] = $message;
        $errors = array('emayler' => array('api' => $message));

        try {
            if (isset($this->Input) && is_object($this->Input) && method_exists($this->Input, 'setErrors')) {
                $this->Input->setErrors($errors);
                return;
            }
        } catch (Throwable $e) {
            // Fall through to the setErrors fallback below.
        }

        try {
            if (method_exists($this, 'setErrors')) {
                $this->setErrors($errors);
            }
        } catch (Throwable $e) {
            // The local copy in $this->emaylerErrors still records the failure.
        }
    }

    /**
     * Whether Blesta Input errors or locally recorded errors are present.
     *
     * @return bool
     */
    private function hasInputErrors()
    {
        try {
            if (isset($this->Input) && is_object($this->Input) && method_exists($this->Input, 'errors')) {
                if ($this->Input->errors()) {
                    return true;
                }
            }
        } catch (Throwable $e) {
            // Fall through to the local copy check.
        }

        return !empty($this->emaylerErrors);
    }

    /**
     * Logs through the Blesta Module logger when available, guarded so a
     * missing logger never breaks provisioning. Callers must never pass the
     * API key or a request body that contains secrets.
     *
     * Documented Blesta logger shape:
     * $this->log($url_or_command, $data, "input" or "output", $success).
     *
     * @param string $operation Operation name such as an API method and path
     * @param mixed $data Log data without secrets
     * @param string $type input or output
     * @param bool $success Whether the operation succeeded so far
     */
    private function logEmayler($operation, $data, $type, $success)
    {
        if (!method_exists($this, 'log')) {
            return;
        }

        try {
            $this->log('emayler|' . $operation, $data, $type, $success);
        } catch (Throwable $e) {
            // Logging must never break provisioning.
        }
    }
}
