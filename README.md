# Email Newsletters by Duelling Pixels

A WordPress plugin that sends your site's email through the Maileroo API, and lets you write, send and measure email newsletters from the WordPress admin.

Version 2.10.25.

## What it does

- **Sends WordPress email through Maileroo.** Once a Maileroo API key is saved, email that WordPress sends with `wp_mail()` goes out through the Maileroo API. WordPress system emails, such as password resets and new user notices, go through Maileroo only while the setting "Route WordPress system emails through Maileroo" is ticked. It is ticked by default. WooCommerce emails have their own setting, "Route WooCommerce emails through Maileroo", which is off until you tick it. Both are on the Email Defaults tab. If no key is saved, or a send through Maileroo fails, WordPress sends the email its usual way.
- **Newsletters in the block editor.** Newsletters are a private post type. The plugin adds email blocks: header, footer, columns, grid, container, button and menu. With WooCommerce active it also adds product showcase, product grid, product feature and sale banner blocks.
- **Audiences.** Send to all users, all subscribers, active subscribers, WooCommerce customers, chosen tags, chosen segments or chosen individual subscribers. Only subscribers whose status is active receive newsletters, so "All Subscribers (active only)" and "Active Subscribers" are the same list. An email address held in Subscribers with any other status (pending, lead, unsubscribed, bounced or complained) is left out of every audience, including all users and WooCommerce customers. The test email to one address is not checked this way.
- **Test, schedule and queue.** Send a test email, send now, or pick a date and time. Newsletters go out in batches from a queue. The batch size and send rate are settings.
- **Subscribers.** A subscribers screen with tags, segments and bulk actions. Import and export subscribers as CSV, and import WordPress users.
- **Three public forms.**
  - Signup form: a block and the `[dpemail_signup_form]` shortcode. The block has a double opt-in setting, on by default. The shortcode always uses double opt-in. An address that had unsubscribed must confirm by email before it is active again.
  - Contact form: a block and the `[dpemail_contact_form]` shortcode. It stores each submission, emails a notification, and can send a fixed acknowledgement email and email a weekly summary. The block can also post each submission to a webhook address. The shortcode cannot.
  - Lead magnet form: a block that emails the visitor a download link for a file from the media library. The link can expire, and the form can ask for confirmation first.
- **Unsubscribe.** Every newsletter carries an unsubscribe link and the `List-Unsubscribe` and `List-Unsubscribe-Post` headers. Opening the link shows a confirmation page. Only a POST request changes the subscription.
- **Tracking and reports.** Maileroo adds an open pixel to each email and rewrites links to count clicks. The setting "Enable email open and click tracking" on the Email Defaults tab controls this. It is on by default. When it is off, emails are sent with no open pixel and no rewritten links. Opens and clicks share the one switch. The plugin receives delivery, open, click, bounce, complaint and unsubscribe events from Maileroo at a signed webhook address. Includes an analytics dashboard, campaign reports and an email log. It can email a report after each campaign. That report is off until you tick "Email a campaign report after each newsletter is sent".
- **Daily health check.** Once a day the plugin sends a test email through Maileroo to the site admin address, and emails an alert if the test fails. This is on by default, so the admin address gets a test email every day until you change the address or turn the check off.
- **Optional extras.** Cloudflare Turnstile on the forms and on registration. Email address checking through the Zeruh API.
- **WooCommerce (optional).** Can send WooCommerce emails through Maileroo. With WooCommerce active, the plugin also records what logged-in customers do in the shop: product views, add-to-cart actions, coupon use and time spent on a page, stored with the customer's email address, IP address and browser details. It works out buying patterns when an order is completed, and once a day it calculates customer scores, such as predicted lifetime value and the chance a customer stops buying. This is on by default. Turn it off with "Record Customer Activity" under WooCommerce, Settings, Emails. Visitors who are not logged in are not recorded.

## What it needs

- WordPress 6.0 or later.
- PHP 8.2 or later, with the `dom`, `libxml`, `iconv`, `openssl`, `json` and `curl` extensions.
- A Maileroo account, with a sending API key and a webhook secret. Without a key the plugin does not send newsletters.
- Optional: Cloudflare Turnstile site key and secret key.
- Optional: a Zeruh API key.
- Optional: WooCommerce.

The libraries the plugin needs are included in the `vendor` folder. There is no build step.

## Install

1. Download this repository as a ZIP file, or download a release ZIP.
2. In WordPress go to Plugins, Add New Plugin, Upload Plugin, and upload the ZIP file.
3. Activate the plugin. Activation creates the plugin's database tables.

## Set up, in outline

1. Go to Newsletter, Settings, General. Enter your Maileroo API key and webhook secret, and save.
2. In your Maileroo account, add a webhook that points to the webhook address shown on that settings page.
3. On the Email Defaults tab, set the sender name and sender address. Use an address on a domain you have verified with Maileroo.
4. Send a test email.
5. Optional: on the Advanced tab, add Turnstile keys and a Zeruh API key.
6. Add a signup form to a page with the block or the shortcode.
7. Write a newsletter under Newsletter, Add Newsletter. Choose an audience, send yourself a test, then send or schedule it.

## Limits

- Maileroo is the only email service the plugin can send through.
- The plugin has no multisite support. Use it on single sites.
- The admin screens are in English. No translation files are included.
- The queue runs on Action Scheduler, which relies on WordPress cron. On a site with few visitors, sending can be slow unless a real server cron job calls WordPress cron or the plugin's queue address.
- Each public form accepts 10 submission attempts per visitor IP address in 10 minutes by default. Change this with the `dpemail_form_rate_limit` filter. On a site behind a proxy that hides visitor addresses, all visitors can share one limit. Use the `dpemail_form_client_ip` filter to supply the right address.
- Open tracking and click tracking are estimates. Mail apps and security scanners load images and follow links on their own. The plugin filters out some of this traffic, not all of it.
- API keys are stored encrypted in the database. Unless you define `DPEMAIL_WP_ENCRYPTION_KEY` in `wp-config.php`, the encryption key is stored in the same database.
- The forms read the visitor's IP address from `REMOTE_ADDR` only. They do not trust forwarded-for headers.
- A page cache can serve a form printed by an older version of the plugin. Clear page caches after updating, or the signup form asks visitors to refresh.
- Deleting the plugin from the Plugins screen deletes its subscribers, newsletters, settings and saved keys. It also deletes contact form submissions, the email log, the send queue, reports, saved signup forms, scheduled tasks and the user permissions the plugin added. Files in the media library are left in place.
- A newsletter's recipient list is fixed when it is queued. Someone who unsubscribes after a scheduled newsletter is queued, and before it is sent, is still on that list.
- The plugin does not make your emails or forms meet any law. Check the rules that apply to you.

## Filters for developers

- `dpemail_form_rate_limit`: change the per-IP limit for the public forms. Receives an array with `limit` and `window` (seconds), the form name (`contact`, `signup` or `lead_magnet`) and the IP address. A limit of 0 turns the limit off.
- `dpemail_form_client_ip`: supply the visitor's IP address for the public forms, for sites behind a proxy they trust. Receives the address from `REMOTE_ADDR` and the form name.
- `dpemail_queue_batch_size`: change how many emails the queue sends in one batch.
- `dpemail_email_data`: change the email data before it goes to Maileroo.

## Licence

The plugin's own code is licensed under the GNU General Public License, version 2 or any later version (GPL-2.0-or-later).

The download also includes Action Scheduler, which is licensed under GPL-3.0-or-later. So a copy of the plugin that includes Action Scheduler is covered, as a whole, by version 3 of the GNU General Public License. The other included libraries use the MIT licence. See the `LICENSE` file for the full list and the licence text.

## Bugs

Provided as is. Report bugs as GitHub issues at https://github.com/duellingpixels/dp-email-newsletter-plugin/issues

## Changelog

### 2.10.25

- First public release.
- Added a per-IP rate limit to the signup, contact and lead magnet forms.
- The contact form acknowledgement email no longer includes anything the visitor typed.
- The signup form now takes its settings from a signed copy of what the site owner saved. A visitor can no longer switch off confirmation or choose tags.
- An address that had unsubscribed must confirm by email before it is active again.
- The contact form accepts its custom field list only when it carries the site's signature.
- The forms read the visitor's IP address from `REMOTE_ADDR` only. Use the `dpemail_form_client_ip` filter behind a trusted proxy.
- Fixed Maileroo API addresses that were built without a slash.
- Deleting the plugin now also removes its saved keys, settings, transients and scheduled tasks.
- Newsletters now go only to subscribers whose status is active. "All Subscribers" no longer includes people who have not confirmed. An address held as pending, lead, unsubscribed, bounced or complained is left out of every audience, including all users and WooCommerce customers.
- The "Enable email open and click tracking" setting now works. It stays on unless you turn it off. Saving another settings tab no longer changes it.
- The WooCommerce "Track Email Opens" setting now controls the open pixel in WooCommerce emails.
- Added a WooCommerce setting, "Record Customer Activity", to turn off the recording of logged-in customers' shop activity and the daily customer scores. It is on by default.
- A missing bundled library now shows an admin notice. It no longer stops the site.
- Removed the network-only plugin header. The plugin does not support multisite.
