# Emayler Mail for WordPress

A single-file WordPress plugin that connects your site domain to Emayler
mailboxes. From WordPress you can connect the domain in Emayler, see the DNS
records to publish at your DNS provider, create mailboxes with a generated
password, and list the mailboxes on the connected domain.

> **This plugin connects your domain to Emayler mailboxes. It does not send
> WordPress transactional mail (no SMTP). For transactional email use a
> dedicated SMTP/transactional setup.**

Status: version 0.1.0. This plugin has **not been run against a live
WordPress install**. It was written against the Emayler API specification
(`openapi.yaml`) with conservative PHP 7.4+ and standard WordPress APIs, and
has not been submitted to wordpress.org. Installing from GitHub is enough to
use it; a directory listing would need WordPress.org review.

## Install from GitHub (zip upload)

1. Download this repository, or zip the `emayler-mail` folder yourself. The
   zip must contain `emayler-mail/emayler-mail.php` at its root.
2. In WordPress go to **Plugins, Add New, Upload Plugin**, choose the zip,
   and install it.
3. Activate **Emayler Mail**.

With WP-CLI instead:

```bash
wp plugin install emayler-mail.zip --activate
```

Requirements: WordPress 6.0 or later, PHP 7.4 or later. Only site
administrators (`manage_options`) can see or use any part of the plugin.

## Setup flow

1. Create an Emayler account and organisation for the domain.
2. Create an organisation scoped API key (`emk_...`) with the **write**
   scope. The write scope is needed because connecting a domain, creating a
   mailbox, and generating a mailbox password are writes. A read-only key
   will fail with a clear error from the API.
3. In WordPress go to **Settings, Emayler Mail** and save:
   - API base URL (default `https://api.emayler.com`)
   - API key (stored in the site database, never shown in full again; leave
     the field blank to keep the saved key, paste a new one to replace it)
   - Domain to connect (defaults to the host of your site URL, editable)
4. Open **Emayler Mail** in the admin menu and choose **Connect domain**.
   This creates the domain in Emayler (`POST /v1/domains`) and shows the DNS
   records Emayler expects (`GET /v1/domains/{id}/dns`). If Emayler reports
   that the domain already exists (HTTP 409 or `domain_already_exists`), the
   plugin looks the domain up with `GET /v1/domains`, saves the existing
   domain ID, and continues with a success notice instead of failing.
5. Publish those records at your DNS provider. **Changing MX affects all
   mail for the domain, do that deliberately**: it redirects where mail for
   the whole domain is delivered, including addresses that are not Emayler
   mailboxes. Emayler checks the records in the background and the plugin
   shows what it last found for each record.
6. Under **Create mailbox**, enter a local part (for example `hello` for
   `hello@yourdomain.com`). The plugin creates the mailbox and asks Emayler
   to generate a password (`POST /v1/mailboxes/{id}/password` with
   `{"generate": true}`). The handler then redirects back to the Emayler
   Mail admin page (Post-Redirect-Get, so refreshing the page does not
   resubmit the create form). The password is held only in a short-lived
   (60 second) user-scoped transient, is shown **exactly once** on that
   admin page with a copy-it-now notice, and is deleted as soon as the page
   reads it. The plugin does not save it as a long-term setting. Give the
   address and password to the person who will use the mailbox.
7. Mailboxes for the connected domain are listed on the same page (address
   and creation date).

## Limitations

- **Not verified against a live WordPress install.** Version 0.1.0 was
  developed without a PHP or WordPress runtime available, so install it on a
  staging site first and treat first use as a trial.
- **Generated passwords force a change at first login.** Per Emayler API
  behaviour, a person signing in with an admin-issued generated password
  must choose their own password first, and mail clients refuse the
  generated password until that change is complete. Hand the password over
  with that instruction, or the mailbox will look broken to them.
- **Sending needs approval per Emayler organisation.** New organisations
  have sending disabled until Emayler approves them. Connecting a domain
  or creating a mailbox does not enable sending, and the Emayler Mail page
  in WordPress shows a notice saying this. Inbound mail works once DNS is
  published and verified; do not promise outbound sending from a new
  mailbox until the organisation is approved for it.
- **The plugin does not publish DNS for you.** It displays the records and
  their last observed status. Publishing MX, DKIM, DMARC, and related
  records at your DNS provider is a manual step, and the MX step affects
  all mail for the domain.
- **The API key lives in the WordPress database.** It is masked on the
  settings screen and never printed in full, but anyone with database
  access or a full site backup can read it. Use a key scoped to this
  organisation, rotate it if a backup pipeline leaks, and keep backups
  private.
- **One domain per site.** The plugin manages a single configured domain.
  For several domains on one organisation, connect and manage the extras
  in Emayler directly.
- **Cached domain ID is cleared when connection settings change.** Saving
  a new API key, API base URL, or domain clears the cached domain ID and
  the domain it was cached for, so the next page load looks the domain up
  again. The cache is also cleared if Emayler returns HTTP 404 for the DNS
  lookup of the cached domain.
- **Idempotency keys are per form submission.** The Connect domain and
  Create mailbox forms each carry a fresh hidden idempotency key, so a
  double click or retry of the same submission reuses one key and does
  not create a duplicate, while loading the page again for a genuinely
  new attempt (for example recreating a deleted domain or mailbox) uses
  a new key.
- **No mail reading, sending, or SMTP.** Mailboxes are created and listed
  here. Reading mail, sending person-to-person mail from a mailbox, and
  WordPress transactional mail all happen elsewhere (the Emayler web
  inbox, its API, or a dedicated SMTP/transactional setup).

## API endpoints used

All calls send the saved key as an `emk_` bearer token.

| Call | Purpose |
| --- | --- |
| `POST /v1/domains` with header `Idempotency-Key` and body `{"name": "..."}` | Connect the configured domain |
| `GET /v1/domains/{id}/dns` | DNS records to publish and their last observed status |
| `GET /v1/domains` | Find the domain ID when it is not stored yet, and recover the existing domain after a `domain_already_exists` (HTTP 409) response from `POST /v1/domains` |
| `POST /v1/mailboxes` with header `Idempotency-Key` and body `{"domain_id": "...", "local_part": "..."}` | Create a mailbox |
| `POST /v1/mailboxes/{id}/password` with body `{"generate": true}` | Generate the one-time password |
| `GET /v1/mailboxes` | List mailboxes, filtered to the connected domain |

Errors from the API (RFC 9457 problem details) are shown to the
administrator with the API detail and code, not a generic message.

## Files

- `emayler-mail/emayler-mail.php` - the whole plugin, one file.
- `emayler-mail/readme.txt` - WordPress.org readme format, for a future
  directory submission. None has been made.