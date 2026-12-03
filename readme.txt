=== Email Newsletters by Duelling Pixels ===
Contributors: duellingpixels
Tags: newsletter, email, maileroo, subscribers, contact form
Requires at least: 6.0
Requires PHP: 8.2
Stable tag: 2.10.25
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Send WordPress email through the Maileroo API, and write, send and measure email newsletters from the WordPress admin.

== Description ==

This plugin sends your site's email through the Maileroo API. It also lets you write, send and measure email newsletters from the WordPress admin.

What it does:

* Sends email from `wp_mail()` through Maileroo once an API key is saved. Without a key, or if a send through Maileroo fails, WordPress sends the email its usual way.
* WordPress system emails, such as password resets, go through Maileroo only while "Route WordPress system emails through Maileroo" is ticked. It is ticked by default. WooCommerce emails have their own setting, "Route WooCommerce emails through Maileroo", which is off until you tick it.
* Adds a private newsletter post type that uses the block editor, with email blocks for header, footer, columns, grid, container, button and menu. With WooCommerce active it adds product blocks.
* Sends to all users, all subscribers, active subscribers, WooCommerce customers, chosen tags, chosen segments or chosen individual subscribers.
* Sends newsletters only to subscribers whose status is active. An email address held in Subscribers as pending, lead, unsubscribed, bounced or complained is left out of every audience, including all users and WooCommerce customers. The test email to one address is not checked this way.
* Sends a test email, sends now, or sends at a set date and time. Newsletters go out in batches from a queue.
* Manages subscribers with tags, segments, bulk actions, CSV import and export, and an import of WordPress users.
* Adds a signup form (block and `[dpemail_signup_form]` shortcode). The block has a double opt-in setting, on by default. The shortcode always uses double opt-in. An address that had unsubscribed must confirm by email before it is active again.
* Adds a contact form (block and `[dpemail_contact_form]` shortcode) that stores submissions, emails a notification, and can send a fixed acknowledgement and email a weekly summary. The block can also post each submission to a webhook address. The shortcode cannot.
* Adds a lead magnet form block that emails a download link for a media library file.
* Adds an unsubscribe link and the List-Unsubscribe headers to every newsletter. Only a POST request changes a subscription.
* Has a setting, "Enable email open and click tracking", on by default. While it is on, Maileroo adds an open pixel to each email and rewrites links to count clicks. When it is off, emails carry no open pixel and no rewritten links. Opens and clicks share the one switch.
* Receives delivery, open, click, bounce, complaint and unsubscribe events from Maileroo at a signed webhook address.
* Shows an analytics dashboard, campaign reports and an email log. It can email a report after each campaign. That report is off until you tick its setting.
* Sends a daily health check email through Maileroo to the site admin address, and emails an alert if it fails. This is on by default, so the admin address gets a test email every day until you change the address or turn the check off.
* Optional: Cloudflare Turnstile on forms and registration, and email address checking through the Zeruh API.
* Optional: sends WooCommerce emails through Maileroo.
* With WooCommerce active, records what logged-in customers do in the shop: product views, add-to-cart actions, coupon use and time spent on a page, stored with the customer's email address, IP address and browser details. It works out buying patterns when an order is completed, and once a day calculates customer scores, such as predicted lifetime value and the chance a customer stops buying. This is on by default. Turn it off with "Record Customer Activity" under WooCommerce, Settings, Emails. Visitors who are not logged in are not recorded.

What it needs:

* WordPress 6.0 or later.
* PHP 8.2 or later, with the dom, libxml, iconv, openssl, json and curl extensions.
* A Maileroo account, with a sending API key and a webhook secret.
* Optional: Cloudflare Turnstile keys, a Zeruh API key, WooCommerce.

The libraries the plugin needs are included. There is no build step.

Limits:

* Maileroo is the only email service the plugin can send through.
* The plugin has no multisite support.
* The admin screens are in English. No translation files are included.
* The queue runs on Action Scheduler, which relies on WordPress cron. On a site with few visitors, sending can be slow unless a server cron job calls WordPress cron or the plugin's queue address.
* Each public form accepts 10 submission attempts per visitor IP address in 10 minutes by default. Change this with the `dpemail_form_rate_limit` filter.
* The forms read the visitor's IP address from `REMOTE_ADDR` only. Sites behind a trusted proxy can supply the address with the `dpemail_form_client_ip` filter.
* A page cache can serve a form printed by an older version of the plugin. Clear page caches after updating.
* Open tracking and click tracking are estimates.
* API keys are stored encrypted in the database. Unless `DPEMAIL_WP_ENCRYPTION_KEY` is defined in `wp-config.php`, the encryption key is stored in the same database.
* Deleting the plugin deletes its subscribers, newsletters, settings and saved keys. It also deletes contact form submissions, the email log, the send queue, reports, saved signup forms, scheduled tasks and the user permissions the plugin added. Files in the media library are left in place.
* A newsletter's recipient list is fixed when it is queued. Someone who unsubscribes after a scheduled newsletter is queued, and before it is sent, is still on that list.
* The plugin does not make your emails or forms meet any law. Check the rules that apply to you.

Provided as is. Report bugs as GitHub issues at https://github.com/duellingpixels/dp-email-newsletter-plugin/issues

== Installation ==

1. Download the plugin as a ZIP file from https://github.com/duellingpixels/dp-email-newsletter-plugin
2. In WordPress go to Plugins, Add New Plugin, Upload Plugin, and upload the ZIP file.
3. Activate the plugin. Activation creates the plugin's database tables.
4. Go to Newsletter, Settings, General. Enter your Maileroo API key and webhook secret, and save.
5. In your Maileroo account, add a webhook that points to the webhook address shown on that settings page.
6. On the Email Defaults tab, set the sender name and sender address.
7. Send a test email.
8. Add a signup form to a page, then write your first newsletter under Newsletter, Add Newsletter.

== External services ==

The plugin sends data to these services:

* Maileroo (smtp.maileroo.com). Every email the plugin sends goes to the Maileroo API, with the recipient address and the email content. Needed for sending.
* Cloudflare Turnstile (challenges.cloudflare.com). Only if you add Turnstile keys. The form loads Cloudflare's script, and the plugin sends the visitor's response token and IP address to Cloudflare to check it.
* Zeruh (api.zeruh.com by default). Only if you add a Zeruh API key and turn on email checking. The plugin sends the email address to be checked.
* A contact form webhook address. Only if you enter one on a contact form block. The shortcode has no webhook. The plugin posts the submission to that address.

== Licence ==

The plugin's own code is licensed under the GNU General Public License, version 2 or any later version.

The download also includes Action Scheduler, which is licensed under GPL-3.0-or-later. So a copy of the plugin that includes Action Scheduler is covered, as a whole, by version 3 of the GNU General Public License. The other included libraries use the MIT licence. See the LICENSE file for the full list and the licence text.

== Changelog ==

= 2.10.25 =
* First public release.
* Added a per-IP rate limit to the signup, contact and lead magnet forms.
* The contact form acknowledgement email no longer includes anything the visitor typed.
* The signup form now takes its settings from a signed copy of what the site owner saved. A visitor can no longer switch off confirmation or choose tags.
* An address that had unsubscribed must confirm by email before it is active again.
* The contact form accepts its custom field list only when it carries the site's signature.
* The forms read the visitor's IP address from `REMOTE_ADDR` only. Use the `dpemail_form_client_ip` filter behind a trusted proxy.
* Fixed Maileroo API addresses that were built without a slash.
* Deleting the plugin now also removes its saved keys, settings, transients and scheduled tasks.
* Newsletters now go only to subscribers whose status is active. "All Subscribers" no longer includes people who have not confirmed. An address held as pending, lead, unsubscribed, bounced or complained is left out of every audience, including all users and WooCommerce customers.
* The "Enable email open and click tracking" setting now works. It stays on unless you turn it off. Saving another settings tab no longer changes it.
* The WooCommerce "Track Email Opens" setting now controls the open pixel in WooCommerce emails.
* Added a WooCommerce setting, "Record Customer Activity", to turn off the recording of logged-in customers' shop activity and the daily customer scores. It is on by default.
* A missing bundled library now shows an admin notice. It no longer stops the site.
* Removed the network-only plugin header. The plugin does not support multisite.
