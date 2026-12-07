=== Emayler Mail ===
Contributors: emayler
Tags: email, mailboxes, custom domain
Requires at least: 6.0
Tested up to: 7.1
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect your site domain to Emayler mailboxes from WordPress. Not an SMTP plugin for transactional mail.

== Description ==

Emayler Mail connects your WordPress site domain to Emayler mailboxes. From the WordPress admin you can connect the domain in Emayler, see the DNS records to publish at your DNS provider, create mailboxes, and list the mailboxes on the domain.

This plugin connects your domain to Emayler mailboxes. It does not send WordPress transactional mail (no SMTP). For transactional email use a dedicated SMTP/transactional setup.

Setup needs three things: an Emayler account, an organisation scoped API key (emk_...) with the write scope saved under Settings, Emayler Mail, and access to publish DNS records for the domain.

Sending stays off until Emayler approves your organisation. Connecting a domain or creating a mailbox does not enable sending. The Emayler Mail page in WordPress shows a notice saying this as well.

== Installation ==

1. Download the plugin zip from the Emayler GitHub repository, or zip the `emayler-mail` folder yourself so the zip contains `emayler-mail/emayler-mail.php`.
2. In WordPress, go to Plugins, Add New, Upload Plugin, choose the zip, and install it.
3. Activate the plugin, then go to Settings, Emayler Mail and save the API base URL, API key, and domain to connect.
4. Go to Emayler Mail in the admin menu, choose Connect domain, and publish the DNS records shown there at your DNS provider. If the domain is already connected in Emayler, the plugin finds the existing domain and continues instead of failing.

See the integrations/wordpress/README.md in the repository for the full setup flow and limitations.

== FAQ ==

= Does this plugin send WordPress transactional mail, like password resets or order emails? =

No. This plugin connects your domain to Emayler mailboxes. It does not send WordPress transactional mail (no SMTP). For transactional email use a dedicated SMTP/transactional setup.

= What API key do I need? =

An organisation scoped Emayler API key (emk_...) with the write scope. The write scope is needed because connecting a domain and creating a mailbox are writes. The key is stored in this site database, is never shown in full on the settings screen, and is used only for requests from this plugin to the Emayler API.

= What happens to my mail when I change the MX record? =

Changing MX affects all mail for the domain, do that deliberately. Continue only when you are ready for mail for the whole domain to be delivered to Emayler instead of wherever it goes now.

= Is the generated mailbox password saved anywhere? =

No. When you create a mailbox, the plugin asks Emayler to generate a password, redirects back to the Emayler Mail page (so refreshing the page does not resubmit the form), and shows it once there. Copy it then and give it to the person who will use the mailbox. The password is held only in a short-lived (60 second) user-scoped transient and is deleted as soon as that page reads it, so the plugin does not save it long term. That person must choose their own password at their first login, and mail clients refuse the generated password until that change is complete.

= Can the plugin publish DNS records for me? =

No. It displays the records Emayler expects and what was found for each one. You publish them at your DNS provider.

= Does creating a mailbox enable sending right away? =

Sending stays off until Emayler approves your organisation. Connecting a domain or creating a mailbox does not enable sending. Inbound mail to the mailbox works once DNS is published and verified, but do not assume outbound sending works until the organisation is approved for it. The Emayler Mail page in WordPress shows a notice saying the same.

= Has this plugin been tested against a live WordPress install? =

Not yet. Version 0.1.0 was written against the published Emayler API specification and has not been run against a live WordPress install. Test it on a staging site first.

== Changelog ==

= 0.1.0 =

Initial release. Connect a domain in Emayler from WordPress, display the DNS records to publish, create mailboxes with a generated password shown once, and list mailboxes for the connected domain. If the domain already exists in Emayler, the plugin finds and reuses it instead of failing.