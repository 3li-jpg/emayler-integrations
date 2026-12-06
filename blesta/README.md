# Emayler for Blesta

A Blesta provisioning module that creates one Emayler domain and one primary
mailbox per Blesta service, using an API key from the end customer own
Emayler organization. An optional partner mode sits alongside that flow:
a partner key (`partner_api_key`, prefix `emp_live_`) on the module row
or on the service, together with `emayler_org_id` (`org_...`) on the
service, enables suspend and unsuspend through the Partner Provisioning
API. Create and cancel still use the per-customer `emk_` key.

The host bills the customer in Blesta. Emayler bills the host by manual
invoice at first under a wholesale arrangement agreed separately. This module
does not collect payment, does not create a billing relationship in Emayler,
and does not quote a wholesale price.

This track mirrors the WHMCS shape from the developer ecosystem plan
(section 7, Blesta row) and the embedded rules in section 10: one Emayler
organization per end customer, host bills customer, Emayler bills host by
invoice at first, sending approval per organization unchanged.

## Status: unverified draft

This module is written against Blesta documented module lifecycle methods
and the Emayler OpenAPI contract in `openapi.yaml`. It has not been run
against a live Blesta install. The machine used to write it has no PHP
runtime and no Blesta install, so there was no syntax run and no live test.

Treat the first install as a test on a sandbox Blesta. Use the test
checklist at the end of this file before selling from it.

Do not deploy or submit this module to a marketplace until that test passes.

## Files

- `emayler/emayler.php` - the whole module. One file by design for this draft.
- `README.md` - this file. It lives outside the module folder and is not
  copied into Blesta.

- `emayler/config.json` - Blesta module metadata: version `1.0.0`, name
  `Emayler`, description, authors, service `name_key` (`emayler_domain`),
  and module row settings (`row` `API Connection`, `rows`
  `API Connections`, `row_key` `api_base_url`). The module loads this
  file when present and also defines `getName()`, `getVersion()`,
  `getAuthors()`, `moduleRowName()`, `moduleRowNamePlural()`,
  `moduleGroupName()`, and `moduleRowMetaKey()` in code.

Before a marketplace submission, add language files and any polished row
or service views a reviewer expects, then retest.

## Install path

1. Copy the `emayler` folder from `integrations/blesta/emayler` into the
   Blesta install at:

   `components/modules/emayler/`

   The result must be `components/modules/emayler/emayler.php`.

2. In Blesta admin, go to Settings, then Company, then Modules.
3. Find Emayler in the Available list and add it.
4. Add a module row (see Module settings below). One row is enough for the
   production API base. Add more rows only if you run more than one API base.
5. Create a package that uses the Emayler module (see Company and package
   setup below).

No composer packages, no extra PHP extensions beyond curl (with a stream
fallback), and no changes to the Emayler server are required by this module.

## Module settings

Blesta stores module settings as module row meta. This module stores two
settings, one of them optional:

| Setting | Default | Meaning |
| --- | --- | --- |
| `api_base_url` | `https://api.emayler.com` | Base URL of the Emayler API. Requests are sent to `/v1/domains`, `/v1/mailboxes`, and related paths under this base. |
| `partner_api_key` | Empty (optional) | Partner key with prefix `emp_live_...`, stored encrypted on the module row when set. Used only for suspend and unsuspend when a service also carries `emayler_org_id`. Leave empty in the per-customer `emk_` flow. A service level `partner_api_key` field overrides the module row value for that service. |

The default applies even when the row field is blank. Change it only when
Emayler gives this install a different API base.

Admins configure that API Base URL from the manageModule screen: in Blesta
Admin under Settings, Company, and Modules, open Manage for Emayler.
`manageModule($module, array &$vars)` lists each configured row with its
`api_base_url` value and Add and Edit links to
`settings/company/modules/addrow/{module_id}/` and
`settings/company/modules/editrow/{module_id}/{row_id}/`. Delete uses a POST form to settings/company/modules/deleterow/ with id and row_id. Use Add or
Edit there to set or change the API Base URL.

The row form is minimal
inline HTML in `emayler.php`; it includes the optional partner key field
alongside the API Base URL. If your Blesta theme expects view files for
row forms, expect to adjust the `manageAddRow` and `manageEditRow`
methods during the live test.

In code, settings are read by merging defaults over the row meta (with a
defensive read of a `getModuleSettings` shaped value when the host Blesta
version exposes one). See `getModuleSettingsValues()` in `emayler.php`.

## Company and package setup

1. Activate the Emayler module for the company.
2. Add the module row described above. Name it something operators recognise,
   for example "Emayler API".
3. Create a package (for example "Business Email") using the Emayler module
   from that row or row group. Set terms and prices in Blesta as you would for
   any other paid package.
4. No package meta options are required. `getPackageFields()` only shows an
   explanatory note. Per-customer values live on the service, not the package.

Plan limits still apply inside the customer Emayler organization. A domain
or mailbox that does not fit the customer plan will be refused by the API and
the module will surface that problem instead of faking success.

## Service fields

Every service collects five fields: three for provisioning and two optional
partner fields. Field keys are prefixed with `emayler_` to avoid clashing
with Blesta system fields, except the documented `partner_api_key` key:

| Label | Stored key | Required | Notes |
| --- | --- | --- | --- |
| Emayler Domain | `emayler_domain` | Yes | Plain host name, for example `example.com`. The customer must control DNS for it. |
| Primary Mailbox | `emayler_primary_mailbox` | No | Local part before the @ sign. Default `hello`. |
| Emayler API Key | `emayler_api_key` | Yes | Password field. Stored with the Blesta encrypted flag. A write-scoped `emk_...` token from this customer own Emayler organization. On edit forms, blank means keep the stored key. |
| Emayler Partner API Key | `partner_api_key` | No | Password field. Stored with the Blesta encrypted flag when set. Optional `emp_live_...` partner key used only for suspend and unsuspend. Overrides the module row `partner_api_key` for this service. On edit forms, blank means keep the stored key. |
| Emayler Organization ID | `emayler_org_id` | No | Plain text `org_...` id of the organization linked to the partner. Required together with a partner key for suspend and unsuspend. Leave blank in the per-customer `emk_` flow. On edit forms, blank means keep the stored value. |

Reading is defensive: `api_key`, `primary_mailbox`, `local_part`, and
`domain` aliases are also accepted if a form or migration supplies them.
For the partner fields, `emayler_partner_api_key`, `emayler_partner_key`,
and `partner_key` are accepted for `partner_api_key`, and
`emayler_organization_id`, `organization_id`, and `org_id` are accepted
for `emayler_org_id`. An `emp_live_` value stored as the service API key
is also treated as a partner key for suspend and unsuspend. The partner
values are stored back on the service when present, so create and edit do
not drop them.

After a successful create the module also stores `emayler_domain_id`,
`emayler_mailbox_id`, and `emayler_mailbox_address` when the API returns
them, and preserves `partner_api_key` and `emayler_org_id` when they are
set. Cancel uses the stored domain id when present and falls back to finding
the domain by name in the API key organization.

Never reuse one API key across customers. A key can only act on its own
organization, so a key from the wrong customer will provision into the wrong
place or fail. Restrict which Blesta admins can view services that carry keys.

## End-customer flow today

This is the primary supported flow in this draft. There is no partner key
that creates organizations in this module, and no wholesale provisioning
API call for creation. The optional partner mode below adds only suspend
and unsuspend.

1. The end customer creates their own Emayler organization (their own signup,
   their own plan).
2. In that organization, the customer creates an API key with the `write`
   scope. The `write` scope permits every method; `read` permits GET
   requests only, which will fail create and delete calls. The plaintext
   token is shown once, so the customer copies it then.
3. The customer gives that token to the host, or pastes it into the service
   API key field when the host enables the client field. An admin can also
   set or rotate it on the service later; blank on edit means keep the
   stored key.
4. The host creates the Blesta service with the customer domain, the primary
   mailbox local part, and that key.
5. On activation the module calls:
   - `POST /v1/domains` with body `{name}` and an `Idempotency-Key`
     derived from the service hint, domain, and mailbox local part.
   - `POST /v1/mailboxes` with body `{domain_id, local_part}` and its own
     derived `Idempotency-Key`, using the domain id returned by the first
     call.
6. The domain is created in pending state. The customer (or the host on the
   customer behalf, with customer permission) publishes the DNS records given
   by `GET /v1/domains/{id}/dns` in that Emayler organization at their DNS
   provider. The module does not publish DNS records and does not change MX
   records by itself.
7. Mailbox password setup is not done by this module. The primary mailbox is
   created without a password set by Blesta. The organization owner completes
   sign-in setup in Emayler (invited user or mailbox login flow), then users
   sign in there.
8. Sending approval is per Emayler organization and is unchanged by this
   module. Creating a domain and mailbox does not approve sending. The
   customer organization must complete sending review in Emayler before
   outbound sending is allowed, exactly as for a direct signup.

Billing reminder: the host invoices the customer in Blesta. Any amount the
host owes Emayler for the wholesale arrangement is handled by manual invoice
outside Blesta until a wholesale billing path exists. Do not present Blesta
payment as payment to Emayler.

## Lifecycle behaviour

Current Blesta documentation defines the create hook as `addService()`, so
that is the primary create method. The brief also named `postCreateService`;
that name is kept as a compatibility alias in code that forwards to the same
provisioning helper. `preCreateService` and `createServiceFields` are not
implemented because their signatures are not in current Blesta module
documentation. `getServiceFields()` exists only as a shared field builder
alias; Blesta itself calls the documented getters below.

| Blesta method | Behaviour in this module |
| --- | --- |
| `addService($package, array $vars = null, $parent_package = null, $parent_service = null, $status = "pending")` | Creates the domain, then the primary mailbox, with the stored service API key. Respects the documented `use_module` flag (string `"true"` provisions remotely). Returns stored service fields, with the API key marked encrypted. |
| `postCreateService(...)` (alias) | Compatibility alias for the brief naming. Not a documented Blesta hook; forwards to the same create helper. |
| `validateService($package, array $vars = null)` | Checks domain format, primary mailbox format, and that an API key is present. Errors are actionable. |
| `editService($package, $service, array $vars = array(), ...)` | Local only. Rotating the stored API key works, and rotating `partner_api_key` or `emayler_org_id` works the same way (blank means keep the stored value). Changing the domain or an already-created primary mailbox local part is refused with instructions to cancel and recreate, or to change it in Emayler. |
| `cancelService($package, $service, $parent_package = null, $parent_service = null)` | Lists mailboxes, deletes those for the domain, then deletes the domain with `?confirm=<domain name>`. Already-gone domain or mailboxes count as success. |
| `suspendService($package, $service, ...)` | Partner mode: with `partner_api_key` (`emp_live_...`) and `emayler_org_id` (`org_...`) it calls `POST /v1/organizations/{org_id}/suspend` and succeeds on 2xx. Without both it sets an honest error explaining the requirement and changes nothing. |
| `unsuspendService($package, $service, ...)` | Partner mode: with both values it calls `POST /v1/organizations/{org_id}/unsuspend` and succeeds on 2xx. Without both it sets the same honest error and changes nothing in Emayler. |
| `getAdminAddFields($package, $vars = null)`, `getClientAddFields($package, $vars = null)`, `getAdminEditFields($package, $vars = null)` | Return `ModuleFields` with Emayler Domain, Primary Mailbox (default `hello`), Emayler API Key, the optional Emayler Partner API Key (`partner_api_key`), and the optional Emayler Organization ID (`emayler_org_id`). |
| `getPackageFields($vars = null)` | Returns a note only. No package meta is required. |
| `manageModule($module, array &$vars)` | Returns the admin manage screen listing configured rows and their `api_base_url` values, with Add and Edit links and a Delete POST form to settings/company/modules/deleterow/ with id and row_id. |
| `getAuthors()`, `moduleRowName()`, `moduleRowNamePlural()`, `moduleGroupName()`, `moduleRowMetaKey()` | Module metadata. `moduleRowMetaKey()` returns `api_base_url`; row names match `config.json` (`API Connection` and `API Connections`). |
| `manageAddRow(array &$vars)`, `manageEditRow($module_row, array &$vars)`, `addModuleRow(array &$vars)`, `editModuleRow($module_row, array &$vars)` | Module row form and storage for `api_base_url` and the optional `partner_api_key`. A blank partner key on the edit form keeps the stored module row value. |

### Create details and partial failure

- Domain body sends only `name`. The reserved `auto_configure` field from
  the schema is not sent.
- Mailbox body sends only `domain_id` and `local_part`. The alternative
  full `address` form is not used.
- If domain creation returns 409, the module lists domains in the key
  organization and reuses an exact name match. This makes a retry after a
  partial failure safe.
- If mailbox creation returns 409, the module looks for the exact mailbox
  address and reuses it.
- If mailbox creation fails for another reason after the domain exists, the
  error says so and tells the operator to retry with the same values. It does
  not claim success and does not invent a new domain name.
- Idempotency keys are derived, not random: `blesta-emayler-` plus a hash
  prefix of the service hint, domain, and local part, with `-domain` or
  `-mailbox` suffixes. The same retry therefore replays instead of
  duplicating where the server supports replay.

### Partner suspend and unsuspend details

- Configuration: set `partner_api_key` (an `emp_live_...` partner key with
  suspend scope) on the module row, on the service, or both. A service
  value wins over the module row value. Set `emayler_org_id` (`org_...`)
  on each service that should be suspendable. Both values are optional in
  the per-customer `emk_` flow and are not required to create or cancel.
- `suspendService()` calls `POST /v1/organizations/{org_id}/suspend` with
  body `{"reason": "blesta_suspend"}` when both values are present, and
  records no error on a 2xx response. On failure it records the API
  problem detail plus a check of the partner key scope and organization
  id, then retry.
- `unsuspendService()` calls `POST /v1/organizations/{org_id}/unsuspend`
  under the same conditions and succeeds on 2xx, with the same failure
  handling.
- Effect of suspend: it stops login/IMAP/SMTP/sending while keeping
  inbound mail and retaining all data. Inbound mail continues to arrive
  and is there again on unsuspend. Nothing is deleted by suspend or
  unsuspend.
- Without both values, suspend and unsuspend set an honest error
  explaining that they require a partner key (`emp_live_`) and an
  Emayler Organization ID (`org_...`), change nothing in Emayler, and
  do not fake success. In the per-customer `emk_` flow there is no
  suspend endpoint for a domain or mailbox, so keep the service active
  or cancel it if the customer should lose the domain and mailboxes.

### Cancel details

- Cancel needs the stored API key and a stored or resolvable domain. Without
  them it fails with instructions and deletes nothing.
- Mailboxes are matched by `domain_id` when the list carries it, otherwise
  by address suffix at the domain (the verified list item shape is `id`,
  `address`, `created_at`).
- Domain deletion sends `confirm` exactly equal to the domain name, as the
  API requires. A 409 (for example a mailbox still blocking deletion) triggers
  one re-list, delete, and retry pass, then surfaces the API problem.

### Errors and logging

- API errors are RFC 9457 Problem objects (`code`, `title`, `detail`,
  `status`, optional `errors`). The module puts the code, detail, and a
  specific next step into Blesta errors. Primary path is the documented
  `$this->Input->setErrors()`; a `$this->setErrors()` fallback is used only
  when the Input component is unavailable.
- The module never logs the API key. Blesta module logs (guarded by
  `method_exists` on the documented `log()` method) receive only the
  operation, path, domain or resource id, and HTTP status.
- Transport failures (curl or stream) also become actionable errors pointing
  at the module row API base and outbound HTTPS.

## Limitations

Read these before selling from this module:

- Unverified against a live Blesta install. Written against documented
  lifecycle methods and the current OpenAPI contract, with no local PHP run.
  A sandbox install test is required (checklist below).
- Suspend needs partner mode. With `partner_api_key` (`emp_live_...`) and
  `emayler_org_id` (`org_...`) configured, Blesta suspension calls the
  partner suspend endpoint: it stops login/IMAP/SMTP/sending, keeps inbound
  mail arriving, and retains all data. Without both values it shows an
  honest error, changes nothing in Emayler, and will not stop mail
  delivery, so do not rely on Blesta suspension for non-payment
  enforcement in the per-customer `emk_` flow. Cancelling deletes
  resources, so it is not a suspend substitute.
- DNS is pointed by the customer. The module creates the domain in pending
  state and does not publish MX, SPF, DKIM, or DMARC records at any provider.
  The customer follows the records from `GET /v1/domains/{id}/dns` (or the
  Emayler UI) and publishes them. Incomplete DNS means no verified domain and
  no working mail flow, whatever Blesta shows.
- Sending approval per organization. New organizations cannot send until
  approved in Emayler. Provisioning a mailbox in Blesta does not approve
  sending and does not bypass that gate.
- Wholesale billing by manual invoice. The host bills the customer in Blesta.
  Emayler bills the host by manual invoice at first. There is no automatic
  wholesale charge, credit check, or usage metering in this module, and no
  wholesale price is stated here. Agree the commercial terms before selling.
- One organization per customer, key per service. The customer must create
  their own organization and keep a valid write-scoped key on the service.
  If the customer revokes or rotates the key in Emayler without updating
  Blesta, later create and cancel calls fail with 401 or 403.
- No mailbox password set by this module. The primary mailbox is created
  without a Blesta-chosen password. Owner and user sign-in setup happens in
  Emayler.
- Edit limits. Domain changes and primary mailbox rename after creation are
  refused by `editService()` with cancel-and-recreate instructions. API key
  rotation on the service is supported.
- No client area management. There are no client tabs for DNS status, mailbox
  passwords, or sending review. Customers use the Emayler organization UI or
  API for those after provisioning.
- Packaging is a draft. Single PHP file plus `config.json`, plain English
  labels, minimal inline module row HTML and a minimal inline
  `manageModule` screen, no language files, no views folder, no logo, and
  no marketplace listing assets. Clean those up only after a live test, in
  a separate packaging pass.
- Cancel can be refused by the API. If the Emayler API refuses a mailbox or
  domain deletion (for example a 409 naming blocking mail), the module
  surfaces the Problem detail and stops. Resolve it in the customer Emayler
  organization, then cancel again. It does not force-delete around the API.

## Live test checklist (required before real use)

Run this on a throwaway Blesta install with a throwaway customer Emayler
organization on a plan that fits the test. Check each item before proceeding:

1. Copy `emayler` to `components/modules/emayler/`. Activate the module,
   add a row with the default API base, and create a test package.
2. Create a test Emayler organization, add a domain you control DNS for, and
   create a write-scoped API key. Keep the plaintext token from that one-time
   display.
3. Create a Blesta service with that domain, Primary Mailbox `hello`, and
   that key. Confirm in Emayler: one pending domain, one mailbox
   `hello@<domain>`, and no extra resources.
4. Confirm in Blesta: stored fields include the domain id and mailbox id, the
   API key shows only as a password field, and module logs contain operations
   and HTTP statuses but never the key.
5. Retry or re-run activation for the same service only if your Blesta flow
   offers a safe retry. Confirm no duplicate domain or mailbox is created.
6. Publish the DNS records from the Emayler organization and confirm the
   domain verifies there. Confirm Blesta alone does not mark DNS done.
7. Confirm sending is still unapproved until the organization completes
   Emayler sending review. Do not test around that gate.
8. Try suspend and unsuspend without partner fields. Confirm Blesta shows
   the error explaining that suspend requires a partner key (`emp_live_`)
   and an Emayler Organization ID (`org_...`), and Emayler is unchanged.
   Then, on a sandbox partner organization, set `partner_api_key` (module
   row or service) and `emayler_org_id` on the test service. Suspend again:
   confirm the `POST /v1/organizations/{org_id}/suspend` call with reason
   `blesta_suspend` succeeds, login and sending stop, inbound mail is
   still accepted, and no data is deleted. Unsuspend and confirm access
   returns. Also break the partner key once and confirm Blesta shows the
   problem detail instead of success.
9. Rotate the key in Emayler, update the key on the Blesta service through
   edit, and confirm a later cancel still works. Also confirm a blank key
   field on edit keeps the stored key.
10. Cancel the service. Confirm mailboxes for the test domain are deleted and
    the domain delete succeeds with the confirm value. Cancel again (or check
    the already-gone path) and confirm it does not error as a fresh failure.
11. Break one thing deliberately (wrong organization key, then a revoked key)
    and confirm the Blesta error names the HTTP status or Problem code and the
    next step, with no success message.
12. Only after all of the above: decide the commercial terms, write the
    customer-facing setup instructions (DNS, sending approval, password
    setup), and consider a marketplace submission as a separate step.

## API shapes verified in openapi.yaml

Checked against the current `openapi.yaml` in this repository before coding:

- `POST /v1/domains` - `CreateDomainRequest`: required `name`; optional
  reserved `auto_configure` (not sent by this module). Header
  `Idempotency-Key` required. Success 201 returns `Domain` (`id`,
  `org_id`, `name`, `status`, `dkim_selector`, `dns_records`,
  `created_at`, plus optional verification fields).
- `GET /v1/domains` - returns `DomainListResponse`: a bare array with
  `id`, `org_id`, `name`, `verified`, `dkim_selector`,
  `verification_token`, `provided_by_emayler`, `created_at`.
- `GET /v1/domains/{id}/dns` - returns the expected records with observed
  status. Mentioned for the customer DNS step; not called by this module.
- `DELETE /v1/domains/{id}?confirm=<name>` - `confirm` must exactly equal
  the domain name. Success 204. A 409 can name blocking mailboxes.
- `POST /v1/mailboxes` - `CreateMailboxRequest`: either `address`, or
  `domain_id` plus `local_part`; optional `display_name`,
  `assignee_email`, `assignee_first_name`, `assignee_last_name`, and a
  deprecated ignored `quota_gb`. This module sends only `domain_id` and
  `local_part`. Header `Idempotency-Key` required. Success 201 returns
  `CreateMailboxResponse` (`id`, `address`, `folders`, plus assignee
  fields).
- `GET /v1/mailboxes` - returns `MailboxListResponse`: a bare array with
  `id`, `address`, `created_at` per item.
- `DELETE /v1/mailboxes/{id}` - success 204.
- `POST /v1/mailboxes/{id}/password` - exists in the API, but this module
  does not call it (see Limitations).
- API keys: `POST /v1/api_keys` with `CreateApiKeyRequest` (`name`,
  `scopes`). `ApiKeyScopes` values are `read` (GET only) and `write`
  (every method). Tokens use the `emk_` prefix and are shown once.
- Errors: Problem objects with `type`, `code`, `status`, `title`,
  `detail`, and optional `errors`.
- Authentication: bearer token on all of the above. Domains and mailboxes
  are scoped to the key organization.
- Partner Provisioning API, called only when `partner_api_key` and
  `emayler_org_id` are both configured: `POST /v1/organizations/{org_id}/suspend`
  with body `{"reason": "blesta_suspend"}` and the `emp_live_` partner key
  as bearer token, and `POST /v1/organizations/{org_id}/unsuspend` with no
  body under the same conditions. Suspend stops login/IMAP/SMTP/sending
  while keeping inbound mail and retaining all data. Without both values
  neither endpoint is called.

## Support notes for operators

- A 401 or 403 almost always means the wrong, revoked, or read-only key.
  Fix the stored key on the service; do not retry with another customer key.
- A 401 or 403 on suspend or unsuspend in partner mode means the
  `partner_api_key` is wrong, revoked, lacks the suspend scope, or is not
  linked to the service `emayler_org_id`. Fix those two fields; do not
  fall back to a customer `emk_` key for suspend, because the per-customer
  flow has no suspend endpoint and the module will keep reporting the
  partner requirement honestly.
- A 409 on create with the same values usually means the resource already
  exists in that organization or the customer plan limit is hit. Check in
  Emayler before changing names.
- A domain stuck pending is a DNS problem in the customer provider, not a
  Blesta problem. Use the records and observed status from the Emayler
  organization.
- Sending still off after provisioning is expected until the customer
  organization is approved to send in Emayler.
