# Emayler WHMCS provisioning module

This folder contains an installable WHMCS provisioning module for Emayler custom-domain email. The module is named `emayler` and lives at `modules/provisioning/emayler/emayler.php` inside the zip described under Packaging.

This module has not been submitted to any marketplace by this repo content. A host can install the zip directly. A Marketplace listing is a separate submission step.

## How billing works in this shape

The host bills their end customer in WHMCS. Emayler bills the host, by invoice at first. No wholesale price is quoted in the module or in this README. Quote wholesale only after a cost check, and set the retail price in WHMCS on the host side.

## The end-customer flow that works today

The per-customer flow below is unchanged: one WHMCS service maps to one customer-owned Emayler organization, and Create Account, Terminate Account, and Change Password still use that customer write-scoped `emk_` key. An optional partner mode sits alongside it for Test Connection and for suspend and unsuspend only. Partner mode uses an `emp_live_` partner key plus the service custom field `Emayler Organization ID` (`org_...`). This module does not create organizations with a partner key; multi-organization creation is not part of this module.

1. The end customer creates their own Emayler organization at <https://app.emayler.com>.
2. The customer creates a write-scoped API key (prefix `emk_`) in the Emayler dashboard settings for API keys. Provisioning actions need a write-scoped key. A read-only key will be rejected by create, delete, and password calls.
3. The customer gives that key to the host.
4. The host pastes the key into the WHMCS service custom field named exactly `Emayler API Key` (see install steps below).
5. The host runs the WHMCS Create Account action for the service. The module then provisions the service domain and mailboxes in the customer organization that owns the key.

Do not put one host key on every service. That would provision every customer into the wrong organization. The module-level `Emayler API Key` setting is a fallback for the product level Test Connection button only in practice. Leave it empty in the normal per-customer flow. A service custom field always wins over that setting, but a service with no custom field would fall back to the module setting if an admin fills it in, so leave it empty unless you understand that risk.

Partner mode, used only where noted below: set the module setting `Emayler Partner Key` (position 5, `configoption5`) to an `emp_live_...` partner key, or put the partner key in the server password when the product uses a server, and paste the linked organization id into the service custom field named exactly `Emayler Organization ID`. Test Connection with an `emp_live_` key calls `GET /v1/partners/me`. Suspend Account and Unsuspend Account with an `emp_live_` partner key and an `org_...` organization id call the partner suspend endpoints. Without both values, suspend and unsuspend return an error explaining the requirement and change nothing. Create, Terminate, and Change Password still use the per-customer `emk_` key.

## Module metadata

`emayler_MetaData()` returns `array('DisplayName' => 'Emayler', 'APIVersion' => '1.1', 'RequiresServer' => false)`. WHMCS uses this metadata when listing and loading the provisioning module. `RequiresServer` is false because this module works from product and service settings and per-service custom fields, with no WHMCS server configured for it.

## Requirements

- WHMCS with a product you can assign this provisioning module to.
- PHP 7.4 or newer on the WHMCS server. The module uses plain conservative PHP.
- The PHP curl extension is recommended. Without curl the module falls back to `file_get_contents` with a stream context.
- Outbound HTTPS access from the WHMCS server to the Emayler API.
- One write-scoped `emk_` API key per end-customer Emayler organization, stored per service as described above.
- Optional, for partner Test Connection and suspend only: one `emp_live_` partner key at product level, plus an `org_...` Emayler Organization ID stored per service.

## Install steps

1. Upload the `emayler` folder to your WHMCS installation so the file exists at `modules/provisioning/emayler/emayler.php` in the WHMCS root. Either upload the unzipped `modules` folder from this repo path, or upload the zip from Packaging and extract it in the WHMCS root.
2. Create a product for Emayler email in WHMCS (Setup, Products and Services, Products and Services, Create a New Product). On the Module Settings tab for the product, choose the Emayler provisioning module. If your WHMCS setup uses server settings for the product type, create or select those server settings as your WHMCS configuration requires, then assign the module as above.
3. Set the module settings on the product:
   - `API Base URL`: leave the default `https://api.emayler.com` unless Emayler gives you a different API base URL.
   - `Primary Mailbox`: local part for the primary mailbox. Default `hello`, which creates `hello@yourdomain.com`.
   - `Mailbox Count`: number of mailboxes to create. Default `1`. See Mailbox Count below.
   - `Emayler API Key`: leave empty in the normal per-customer flow. See the warning in the flow section above.
   - `Emayler Partner Key`: optional. Leave empty unless you use partner Test Connection (`GET /v1/partners/me`) or partner suspend and unsuspend. When set, use an `emp_live_...` partner key with the suspend scope for suspend actions.
4. Add a per-service custom field to the product: on the product Custom Fields tab in WHMCS, add a field named exactly `Emayler API Key`. A password box type is fine if your WHMCS version offers it. Make sure the field is available to the service so an admin can paste the customer key onto each service. Whether it is required at order time is your choice. If you make it required at checkout, the customer must supply the key during checkout. If you do not, paste the key onto the service in the WHMCS admin area after the customer provides it, before you run Create Account. For partner suspend and unsuspend, also add a per-service custom field named exactly `Emayler Organization ID` and paste the linked `org_...` id onto each service that should be suspendable with a partner key. An optional service custom field named `Emayler Partner Key` also works when a service needs its own partner key instead of the product level setting.
5. Optional configurable options: if you want the customer or admin to choose mailbox settings per order, create WHMCS configurable options named exactly `Primary Mailbox` and `Mailbox Count` and attach them to the product or product group. When present, values from `$params['configoptions']` under those exact names win over the module settings above. When absent, the module settings and then the code defaults (`hello` and `1`) apply.
6. Use Test Connection from the product module settings if your WHMCS version shows it there. Note the limitation below: at product level there is no per-service custom field value yet, so Test Connection needs a key from the source list in Settings resolution. With an `emk_` key it calls `GET /v1/settings`; with an `emp_live_` key in the Emayler Partner Key module setting (or the server password) it calls `GET /v1/partners/me`. After a service has its custom field filled in, the service actions (Create, Terminate, Change Password) use that per-service key, and Suspend Account and Unsuspend Account use the partner key and Emayler Organization ID when both are present.

## Settings resolution

The module resolves settings from WHMCS params in this order:

- API Base URL: configurable option `API Base URL`, then module setting position 1 (`configoption1`), then an `http` server hostname if set, then the default `https://api.emayler.com`.
- Emayler API Key: service custom field `Emayler API Key` (including a custom field value starting with `emk_` if WHMCS passes custom fields by numeric id), then configurable option `Emayler API Key`, then module setting position 4 (`configoption4`), then the server password if it starts with `emk_`. No key is ever logged.
- Emayler Partner Key (optional, for Test Connection and suspend only): service custom field `Emayler Partner Key` (including a custom field value starting with `emp_live_` if WHMCS passes custom fields by numeric id), then configurable option `Emayler Partner Key`, then module setting position 5 (`configoption5`), then an `emp_live_` value already resolved as the Emayler API Key above, then the server password if it starts with `emp_live_`. No partner key is ever logged.
- Emayler Organization ID (optional, for suspend only): service custom field `Emayler Organization ID` (`org_...`, including an `org_` custom field value matched by field name when WHMCS passes custom fields by numeric id), then configurable option `Emayler Organization ID` or `Organization ID`.
- Primary Mailbox: configurable option `Primary Mailbox`, then configurable option `Primary Mailbox Local Part`, then custom field `Primary Mailbox`, then module setting position 2 (`configoption2`), then `hello`. The value is sanitized to a lowercase local part and any `@domain` suffix is stripped.
- Mailbox Count: configurable option `Mailbox Count`, then custom field `Mailbox Count`, then module setting position 3 (`configoption3`), then `1`. The module clamps the count to between 1 and 50 as a sanity cap. The Emayler organization plan limits still apply inside the API, and API errors are returned to WHMCS verbatim in problem-detail form.

## What each action does

### Test Connection

Two modes, chosen by the resolved key. In the per-customer mode it calls `GET /v1/settings` with the resolved `emk_` API key. `GET /v1/settings` is the canonical org key check for an `emk_` organization API key, so that mode relies on that call alone and does not fall back to a session user endpoint.

In partner mode, when the configured key starts with `emp_live_` (the Emayler Partner Key module setting, a service custom field named Emayler Partner Key, the server password, or an `emp_live_` value in an API key slot), it calls `GET /v1/partners/me` instead of `GET /v1/settings` with the partner key as the bearer token.

Either way WHMCS requires TestConnection to return an array, never a plain string: it returns `array('success' => true, 'error' => '')` on a 2xx response, and `array('success' => false, 'error' => $message)` when the key is missing or the call fails. On failure the error message carries the API problem detail (HTTP status, code, title, and detail) plus a line telling you to check the API Base URL and that the key is a valid `emk_` key for the correct organization with read access, or a valid `emp_live_` partner key in partner mode.

### Create Account

Using the per-service API key:

1. `POST /v1/domains` with body `{"name": "<service domain>"}` and a stable `Idempotency-Key`.
2. If that call fails, it looks the domain up with `GET /v1/domains` and continues if the domain already exists in this organization. This makes WHMCS retries safe even if an earlier attempt already created the domain.
3. `GET /v1/domains/{id}/dns` to fetch the expected DNS records. A failure here is logged but does not stop mailbox creation, because the customer can still view records in the dashboard and in the client area.
4. `POST /v1/mailboxes` with body `{"domain_id": "<id>", "local_part": "<local>"}` and a stable per-mailbox `Idempotency-Key`, once for the primary mailbox and once per extra mailbox up to Mailbox Count. If a create call fails but the mailbox address already exists in this organization, that mailbox is treated as done and provisioning continues. Otherwise the API problem detail is returned to WHMCS.

Idempotency keys are derived from the WHMCS service id (falling back to the domain) plus the action and target, for example a domain key and one key per mailbox address. Retrying the same WHMCS action reuses the same keys, so a retry does not create duplicates.

Create Account does not set a mailbox password. The `CreateMailboxRequest` API shape has no password field, and the password endpoint can return `403 mailbox_login_not_enabled` for organizations outside the mailbox-login rollout. The customer sets or receives the mailbox password in Emayler, or the host uses the WHMCS Change Password action below when WHMCS calls it.

Create Account does not enable sending. Sending approval is per Emayler organization and stays off until Emayler approves the organization.

### Mailbox Count

Mailbox 1 is the Primary Mailbox local part. Extra mailboxes are numbered from the primary local part. For example, with Primary Mailbox `hello` and Mailbox Count `3`, the module creates `hello@domain`, `hello2@domain`, and `hello3@domain`. It does not derive extra local parts from the WHMCS username. If the organization plan allows fewer mailboxes than the count, the API error for the extra mailbox is returned to WHMCS and earlier mailboxes stay created. Fix the count or the plan, then retry. Retrying is safe (see idempotency above).

### Suspend Account and Unsuspend Account

Partner mode: when an `emp_live_` partner key and an Emayler Organization ID (`org_...`) service custom field are both present, Suspend Account calls `POST /v1/organizations/{org_id}/suspend` with body `{"reason": "whmcs_suspend"}` and Unsuspend Account calls `POST /v1/organizations/{org_id}/unsuspend`. Both return `success` on a 2xx response and return the API problem detail on error. The partner key may come from the Emayler Partner Key module setting, a service custom field named Emayler Partner Key, the server password when it starts with `emp_live_`, or an `emp_live_` value in an API key slot.

Suspend stops login/IMAP/SMTP/sending while keeping inbound mail and retaining all data. Inbound mail continues to be accepted and stored unreadable while suspended, nothing is deleted, and unsuspend restores access.

Without both values, neither function calls the API. Both return a clear error explaining that suspend (or unsuspend) requires a partner key (`emp_live_`) and an Emayler Organization ID (`org_...`), how to configure them, and that nothing was changed in Emayler. They do not return fake success and they do not delete anything. In the per-customer `emk_` flow there is no suspend endpoint for a domain or mailbox, so leave the WHMCS service unsuspended, or terminate it only if the customer wants deletion.

### Terminate Account

Using the per-service API key:

1. Finds the domain by name with `GET /v1/domains`. If the domain is already gone, Terminate returns `success` (idempotent terminate).
2. Lists mailboxes with `GET /v1/mailboxes` and deletes each mailbox that belongs to this domain with `DELETE /v1/mailboxes/{id}`. Belonging is checked by `domain_id` when the API returns it, otherwise by an `@<domain>` address suffix. A mailbox that is already gone (404) does not block termination.
3. Deletes the domain with `DELETE /v1/domains/{id}?confirm=<domain name>`, where the confirm value is the exact domain name returned by the API.

If listing or deleting a mailbox fails, Terminate stops before deleting the domain and returns the API problem detail, because the Emayler API refuses domain deletion while mailboxes holding messages remain. Terminate is destructive for the provisioned domain and mailboxes. Export or back up customer mail in Emayler before terminating a service that the customer still needs.

### Change Password

Finds the primary mailbox by address (`<Primary Mailbox>@<service domain>`) via `GET /v1/mailboxes`, then calls `POST /v1/mailboxes/{id}/password` with `{"password": "<new WHMCS password>"}`. The password is never written to the module log; only its length is logged.

The Emayler API requires a password of at least 10 characters (maximum 128). The module checks the minimum length before calling the API and returns an actionable message if the WHMCS password is too short. All other API errors are surfaced verbatim in problem-detail form. In particular, organizations outside the mailbox-login rollout get `403 mailbox_login_not_enabled` from this endpoint, and the module returns that detail to WHMCS unchanged.

Change Password only changes the primary mailbox. It does not change numbered extra mailboxes, and it does not change the customer WHMCS login password.

### Client Area

Returns HTML for the WHMCS client area showing:

- The service domain.
- The primary mailbox address.
- The DNS records fetched from `GET /v1/domains/{id}/dns` (type, name, value to publish, observed value, and status or fix message). Both the DNS status shape (`record_type`, `expected`, `observed`) and the domain shape (`type`, `value`, `observed_value`) are handled.
- A link to <https://app.emayler.com>.

If the domain cannot be found or the DNS fetch fails, it shows a short fallback line telling the customer to open the Emayler dashboard to view and publish the records. All dynamic output is escaped with `htmlspecialchars`. The API key is never shown.

## API calls used

Verified against `openapi.yaml` in this repo. API keys are org-scoped bearer tokens with the `emk_` prefix and read or write scopes as described in the Emayler dashboard. Sends and creates need a write-scoped key.

- `POST /v1/domains`, header `Idempotency-Key` required, body `CreateDomainRequest` with required field `name`. The optional `auto_configure` field is reserved and ignored by the API, so the module does not send it. Success returns a `Domain` with `id`, `name`, and `dns_records`.
- `GET /v1/domains` returns a plain array (`DomainListResponse`) of domains with `id` and `name`.
- `GET /v1/domains/{id}/dns` returns `DomainDnsStatus` with `domain`, `verified`, and `records` (`record_type`, `name`, `expected`, `observed`, `ok`, `fix_message`).
- `DELETE /v1/domains/{id}` with required query parameter `confirm` equal to the domain name. Returns 204 on success. Returns 409 when mailboxes still hold messages, which is why Terminate deletes mailboxes first.
- `POST /v1/mailboxes`, header `Idempotency-Key` required, body `CreateMailboxRequest`. The module sends `domain_id` plus `local_part`. The alternative full `address` field is not used.
- `GET /v1/mailboxes` returns a plain array (`MailboxListResponse`) with `id`, `address`, and `created_at`. Note that this list shape does not include `domain_id`, so Terminate falls back to the address suffix when `domain_id` is absent.
- `DELETE /v1/mailboxes/{id}` returns 204 on success.
- `POST /v1/mailboxes/{id}/password` with body field `password` (minimum length 10, maximum 128).
- `GET /v1/settings` returns organization `Settings`, including the read-only `send_enabled` approval flag. Used by Test Connection as the canonical org key check for an `emk_` API key.
- `GET /v1/partners/me` identifies the partner for an `emp_live_` partner key. Used by Test Connection in partner mode instead of `GET /v1/settings`.
- `POST /v1/organizations/{org_id}/suspend` with body `{"reason": "whmcs_suspend"}`, called by Suspend Account only when an `emp_live_` partner key and an `org_...` Emayler Organization ID are present. Suspend stops login/IMAP/SMTP/sending while keeping inbound mail and retaining all data.
- `POST /v1/organizations/{org_id}/unsuspend`, called by Unsuspend Account under the same conditions. It reverses a partner suspend.
- Errors are RFC 9457 problem details with `code`, `status`, `title`, `detail`, and an optional `errors` extension. The module returns that detail text to WHMCS instead of a generic error.

No other endpoints are called. In particular there is no organization creation call and no DNS publishing call in this module.

## Known limitations

- Suspend and Unsuspend need partner mode. With an `emp_live_` partner key and an `org_...` Emayler Organization ID they call the partner suspend endpoints. Without both, both return a descriptive error explaining the requirement and change nothing, so do not rely on WHMCS suspension to pause Emayler mail in the per-customer `emk_` flow.
- Partner mode is narrow in this module. It covers only the `GET /v1/partners/me` Test Connection check and suspend and unsuspend. The module still cannot create Emayler organizations, cannot list organizations, and cannot provision several end customers from one host key. One service custom field `emk_` key per end-customer organization remains the working model for Create, Terminate, and Change Password.
- Plan and billing are host-side wholesale by invoice at first. The host bills their customer in WHMCS, Emayler bills the host, and no wholesale price is quoted in the module. The module contains no pricing.
- DNS must still be pointed by the customer. The module fetches and displays the expected records. It does not publish records at the customer DNS provider, and automatic DNS setup (`auto_configure`) is reserved and not available in the API today.
- Sending stays off until Emayler approves the organization. Creating a domain and mailbox is not permission to send, and the module never tries to set the approval flag.
- Plan limits are enforced by the API. A second domain or extra mailboxes beyond the organization plan will fail with the API problem detail returned verbatim. Check the plan in the Emayler dashboard for that organization, fix Mailbox Count or the WHMCS product, then retry.
- Change Password depends on the mailbox-login rollout for that organization. If the API returns `mailbox_login_not_enabled`, the password was not changed. The customer can still manage mailbox access in the Emayler dashboard.
- Terminate deletes mailboxes before the domain, as the API requires. It does not export mail first. Export customer mail in Emayler before terminating a service whose mail must be kept.
- Test Connection at product level has no per-service custom field to read. Test from a configured service, or temporarily use the module-level fallback setting for a test organization you control and clear it afterwards. For a partner check at product level, set the Emayler Partner Key module setting (or the server password) to an `emp_live_` key so Test Connection calls `GET /v1/partners/me`.
- Mailbox Count has a module sanity cap of 50. Plan limits in the API are the real limit below that cap.
- Domain verification is asynchronous. A newly created domain starts pending verification, and DNS status in the client area reflects the last background check, not a live lookup by this module.

## Packaging

From the `integrations/whmcs` folder in this repo, zip the `modules` folder so the archive root contains `modules/provisioning/emayler/emayler.php`:

```sh
cd integrations/whmcs
zip -r emayler-whmcs.zip modules
```

Then in WHMCS, upload and extract that zip in the WHMCS root, or extract it locally and upload the `modules/provisioning/emayler` folder so the same path exists. Confirm the final path in WHMCS is `modules/provisioning/emayler/emayler.php`, then follow the install steps above.

This README describes how to package the zip. It does not submit anything to a marketplace.