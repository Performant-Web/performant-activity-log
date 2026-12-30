=== Performant Activity Log ===
Contributors: performantweb
Tags: activity log, audit log, user activity, security, history
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Who changed what, and when: a fast WordPress activity log that never slows your site, never takes it down, and never floods your inbox.

== Description ==

Performant Activity Log answers "who changed this, and when?" after something breaks, for a client handover, or for an audit. It is built to stay out of your way: events are held in memory while a page loads and written once, in a single query, when the request ends, so a page where nothing is logged runs no extra query. The log table is always bounded by a retention period and a row cap. There are no nags, no notices outside its own screen and no email unless you turn on the weekly summary, and retention and search are free.

= What it records =

* Logins, logouts, failed logins (counted together per user and IP address, so an attack does not flood the log) and password resets.
* Posts, pages and custom post types: created, edited, published, trashed and deleted, with a before/after diff of the title, content, status and slug.
* Media uploads, edits and deletions.
* Comment moderation: approved, unapproved, marked as spam, trashed, edited and deleted.
* Terms (categories, tags and other taxonomies with an admin screen, WooCommerce's product categories and tags among them) created, edited and deleted; edits include the old and new name, slug, description and parent. Assigning terms to a post is part of that post's own event; term counts are not recorded.
* Users created, deleted, given a new role, and profile changes.
* Plugins and themes installed, activated, updated and deleted, and WordPress core updates.
* Settings changes, with the old and new values and secrets masked.
* WooCommerce products, orders and settings, when WooCommerce is active.
* Site Health status changes found by WordPress's weekly check (a test going from good to critical, say).
* Multisite network actions: sites, users added to and removed from sites, and super admins.

The Statistics tab shows events per day (stacked by type), events by type, the 10 most active users and failed logins per day for the last 7, 30 or 90 days, as charts drawn on the server with a table of the same figures under each; no script needed.

Each event says who did it (a user, or WP-CLI, Cron or System), what changed, when, the IP address and a short browser summary. Browse them on one screen, newest first, with search, filters and a diff view; read them with `wp performant-log list`; or add your own with `perflog_record()`.

= What it never does =

* Log passwords, tokens, API keys, nonces or secret settings: they are masked before anything is stored, and the list is public (see the FAQ).
* Send email, unless you turn on the weekly summary: then one email a week, through your site's own mail.
* Show notices outside Tools → Activity Log, or add an admin-bar item.
* Send anything off your site. There is no telemetry.

= Free, with no limits on =

* Retention: 60 days or 10,000 events by default, whichever comes first, and up to 10 years or a million events.
* Search and filters.
* Export the current view as CSV or JSON.
* WooCommerce events.

When asking for help, paste your diagnostics (Tools → Activity Log → Support).

== Installation ==

1. In your WordPress admin, go to Plugins → Add New Plugin and search for "Performant Activity Log".
2. Click Install Now, then Activate.
3. The log is under Tools → Activity Log. Its Settings tab sets how long events are kept.
4. On multisite, network-activate it in Network Admin → Plugins: there is one log for the whole network.

== Privacy ==

The log holds personal data about the people who use your site. This is what it keeps, and what you can change:

* **Who:** each event stores the user who made the change: their user ID and display name. Changes made by WP-CLI, Cron or the System have no user.
* **What and when:** what changed, and when, in UTC.
* **IP address:** stored in full by default. Under Tools → Activity Log → Settings → "IP addresses", you can instead anonymise it to its network (/24 for IPv4, /64 for IPv6) or not store it at all. This applies to new events.
* **Browser:** a short summary, such as "Firefox on Windows". The full browser string is never stored.
* **Secrets:** passwords, tokens, API keys, nonces and secret settings are masked before anything is stored.
* **Failed logins:** a failed login for a name that matches no user stores no trace of that name.
* **How long:** 60 days or 10,000 events by default, whichever comes first. Change "Keep events for" and "Keep at most" under Tools → Activity Log → Settings.
* **Who can see it:** administrators (users with the `manage_options` capability). Each user can see their own most recent events under "My activity" on their profile.
* **Export and erase:** Tools → Export Personal Data includes the user's activity log entries. Tools → Erase Personal Data anonymises them: the IP address, browser and name are removed, and the entries are kept.
* **Weekly summary:** off by default. Turned on, it goes once a week only to the address set under Tools → Activity Log → Settings (the admin email by default), through your site's own mail. It holds counts, user display names and plugin and theme names, but no IP addresses and no event details.
* **Nothing leaves your site:** there are no outside connections and no telemetry. The only email is the weekly summary, when you turn it on.

The Policy Guide under Settings → Privacy suggests a paragraph for your privacy policy.

== Frequently Asked Questions ==

= What is never logged? =

Passwords, tokens, API keys, nonces and other secrets. Before an event is stored, every value is checked and secrets are replaced with `[masked]`:

* Any field whose name contains, in any letter case: `password`, `passwd`, `pwd`, `secret`, `token`, `key`, `nonce`, `salt`, `credential`, `authorization`, `cookie` or `session`. The whole value is masked, even when it is a list of settings.
* WordPress's known sensitive names: `user_pass`, `user_activation_key`, `mailserver_login`, `mailserver_pass`, `recovery_keys`, `_application_passwords` and `session_tokens`.
* Any value shaped like a credential, whatever its field: private keys (`-----BEGIN … PRIVATE KEY-----`), JSON Web Tokens, and keys starting `sk_live_`, `sk_test_`, `rk_live_`, `ghp_`, `github_pat_`, `xoxb-`, `xoxp-` or `AKIA`.
* In settings, any value shaped like a key (a JSON Web Token, or a long hexadecimal or base64 string) is masked whatever the setting's name. Developers can add shapes with the `perflog_sensitive_value_patterns` filter.
* Values inside JSON text are checked the same way. Serialized PHP values are never opened: the log records only their size.

Developers can extend both lists with the `perflog_sensitive_patterns` filter (parts of a name) and the `perflog_sensitive_options` filter (exact names).

= Who can see the log? =

Administrators: anyone with the `manage_options` capability. The `perflog_view_capability` filter changes the capability. The log is under Tools → Activity Log; the plugin adds no admin-bar item and shows no notices on other screens.

= Does logging slow my site down? =

No. Events are held in memory during the request and written once, in a single query, when the request ends. A page where nothing is logged runs no extra query. At most 100 events are kept per request; if more happen, one entry says how many were not recorded.

= What is ignored? =

Changes to transients, the `cron`, `rewrite_rules` and `recently_activated` options, Action Scheduler's options (including `as_has_wp_comment_logs`), WooCommerce's own background bookkeeping (settings starting `woocommerce_admin_`, `wc_admin_`, `wc_remote_inbox_` or `woocommerce_tracker_`, and `woocommerce_marketplace_suggestions`), settings whose names end in `_lock`, `_last_run`, `_version` or `_db_version`, and this plugin's own settings: they change all the time and say nothing about who did what. Widget settings (`sidebars_widgets` and `widget_*`) are not logged as settings either: the widget events described under "What is recorded?" record them.

Settings changes are recorded when someone who is logged in saves or does something (a form on the admin screens, the block editor, the Customizer, a link such as Activate on Appearance → Themes), in WP-CLI, and while a plugin is being activated. Settings that change while someone merely opens a page, during a visit by someone who is not logged in, or during a scheduled (cron) task with no user, are a plugin's own bookkeeping and are not recorded. To skip other settings, add their names to Ignored settings on Tools → Activity Log → Settings, one per line; `*` matches any characters, as in `my_plugin_cache_*`. The built-in list above always applies and is shown under the field. To record only some settings, list them under Only record these settings, in the same format; empty means every setting that is not ignored, and an ignored name is never recorded. Developers can use the `perflog_ignore` filter to drop any other event, or to keep one either list would skip.

= What is recorded? =

Logins, logouts, failed logins, password reset requests and resets are recorded. Failed logins for the same user from the same IP address within 10 minutes are one entry with a count, so a brute-force attack does not flood the log; a name that matches no user is never stored, since people sometimes type their password into that field.

Failed emails are recorded too, collapsed per error code and source within 10 minutes into one entry with a count; no address, subject or message is stored.

Posts, pages and custom post types with an admin screen: created, edited, published, moved to the trash and deleted. For changed fields, edits and publishes include the old and new title, content, status and slug; values over 64 KB keep their first 64 KB with SHA-256 fingerprints of the full values. Revisions, autosaves and auto-drafts are not recorded. A post password is noted as changed, never stored.

Site Editor changes: templates, template parts, global styles, patterns and fonts, created, edited (with a diff, secrets in styles masked), deleted or reset to the theme's version.

Navigation menus: created, renamed and deleted, their items added, removed or changed (one entry per menu per save, with the titles of up to 20 items; a reorder alone is not recorded) and the theme locations they are assigned to.

Widgets added to a sidebar, removed, moved to another sidebar and changed (with the old and new settings; keys that look like secrets are masked).

Media uploads and deletions, and edits to an attachment's title, caption, description or alt text, with old and new values for the changed fields. Image edits made in the media editor are not recorded.

Comment moderation: comments approved, unapproved, marked as spam or not spam, trashed, restored, edited and deleted, with the post each comment is on. New comments and replies are not recorded; comment text and the author's name, email, website and IP address are never stored.

Users created, deleted, given a new role, and profile changes (which fields changed; the display name's old and new values). A changed email address or password is noted without either value.

Plugins and themes installed, activated, updated and deleted; plugins can also be deactivated. Updates include the old and new version. Failed installs, updates and deletions are not recorded.

WordPress core updates, with the old and new version. Failed updates are not recorded.

Translation updates: each language pack that updated for a plugin, theme or WordPress, with its locale and version, one entry per pack and locale. A failed pack is not recorded.

Settings changes: the setting's name and its old and new values, with secrets masked (a setting whose name looks secret, such as `mailserver_pass`, has both values masked). A value larger than 64 KB is kept as its size and a fingerprint (SHA-256).

WooCommerce products, when WooCommerce is active: created, edited, published, moved to and restored from the trash, and deleted, with the old and new name, descriptions, status, slug, SKU, prices, stock and catalog visibility; stock changes (the old and new quantity and whether an order, a product edit, Quick Edit, Bulk Edit, an import, the REST API or WP-CLI made them) are recorded separately. WooCommerce orders, on the order tables (HPOS) or the posts storage: status changes with the old and new status, orders created in the admin, over the REST API or with WP-CLI (a customer's checkout shows as its first status change instead), edits with the names of the changed fields (items, totals, address fields, payment method), refunds with the amount and currency, and orders moved to and restored from the trash or deleted; the customer's name, email, phone and address are never stored. WooCommerce settings saved on WooCommerce → Settings, including payment gateways, with the tab and the old and new values, secrets such as gateway keys masked.

Privacy requests (Tools → Export Personal Data and Erase Personal Data): each export or erasure request created, confirmed, completed or failed, by its request number. The requester's email address is never stored, nor their name or the request's data; a confirmation through the emailed link shows as System, with no IP address or browser.

On multisite: sites created, deleted, archived, marked as spam and deactivated (and the reverse), users added to and removed from a site (with their role), and super admin granted and revoked; Network Admin actions appear in the main site's log.

= What does the log store about people? Can I anonymise IP addresses? =

Each event stores who made the change (user ID and display name), what changed, when, the IP address it came from, and a short browser summary such as "Firefox on Windows" (never the full user agent). Tools → Activity Log → Settings → "IP addresses" chooses how addresses are stored: in full (the default, since telling who did what is the point of a log), anonymised to the network (the last part of an IPv4 address is set to 0, as in `203.0.113.0`, and an IPv6 address keeps its first half, as in `2001:db8:1:2::`), or not at all. The choice applies to new events; events already in the log keep their addresses until they are removed. With addresses anonymised, failed logins from the same network are counted together; with none stored, per user. Events from WP-CLI and cron, and a privacy request confirmed through its emailed link, have no address. The plugin suggests a paragraph for your privacy policy in Settings → Privacy → Policy Guide. Nothing is ever sent off your site.

= Can my plugin add events to the log? =

Yes. Call `perflog_record()` (check `function_exists( 'perflog_record' )` first) with an array:

* `type`, `action` and `summary` are required. `type` and `action` are 1 to 40 characters of a-z, 0-9, `_` and `-`. The stable types are `auth`, `content`, `media`, `comment`, `taxonomy`, `menu`, `widget`, `user`, `plugin`, `theme`, `core`, `translation`, `site_editor`, `setting`, `woocommerce`, `network`, `privacy_request`, `site_health`, `email` and `system`; you may use your own.
* `object_type`, `object_id`, `data` (an array), `user_id` and `user_label` are optional.

The time, the user (or WP-CLI, Cron or System), the IP address and a short browser summary are filled in for you, and secrets in `data` are masked. The `perflog_ignore` filter (`false`, the event) can drop any event, or return `false` to keep one the default list would ignore. The `perflog_ip` filter changes the stored IP address, for example behind a trusted proxy: by default only the connecting address is used, never a forwarded header.

= For developers: REST API =

Read only, for administrators (or whoever `perflog_view_capability` allows). Authenticate with a cookie and nonce, or an application password. Nothing can be written over REST.

* `GET /wp-json/performant-log/v1/events`: newest first. Parameters: `search`, `user_id`, `role`, `type`, `action`, `object_type`, `object_id`, `ip`, `after` and `before` (RFC 3339 dates), `page` (default 1) and `per_page` (1 to 100, default 10). The headers `X-WP-Total` and `X-WP-TotalPages` give the count.
* `GET /wp-json/performant-log/v1/events/<id>`: one event; 404 for an unknown ID.

Each event has `id`, `ts` (UTC), `user_id`, `user`, `type`, `action`, `object_type`, `object_id`, `summary`, `ip`, `browser` and `data` (an object), the same as the JSON export.

`curl -u admin:"xxxx xxxx xxxx xxxx xxxx xxxx" "https://example.com/wp-json/performant-log/v1/events?type=content&per_page=20"`

= For developers: event types =

The stable types, the actions each one records, its object type and the keys in its `data`. The object type is the `object_type` the event stores; `data` keys are listed where an event has them. Your own types and actions are fine too.

* `auth`: actions `login`, `logout`, `login_failed`, `password_reset_requested`, `password_reset`. Object `user` (empty for a failed login on a name that matches no user). No data keys.
* `content`: actions `created`, `edited`, `published`, `trashed`, `deleted`. Object `post`. Data: `post_type`; edits and publishes also have `changed` (the fields) and `diff` (old and new values).
* `media`: actions `uploaded`, `edited`, `deleted`. Object `attachment`. Data: `file`, `mime`; edits also have `diff`.
* `comment`: actions `approved`, `unapproved`, `spam`, `not_spam`, `trashed`, `restored`, `edited`, `deleted`. Object `comment`. Data: `post_id`.
* `taxonomy`: actions `created`, `edited`, `deleted`. Object `term`. Data: `taxonomy` (its name); edits also have `changed` (name, slug, description, parent) and `diff` (old and new values).
* `menu`: actions `created`, `renamed`, `deleted`, `items_changed`, `locations_changed`. Object `menu` (the menu's term ID). Data: renames have `old` and `new` (names); `items_changed` has `added`, `removed`, `changed` (counts) and `items` (titles of up to 20 items); `locations_changed` has `old` and `new` (location slug to menu ID).
* `widget`: actions `added`, `updated`, `removed`, `moved`. Object `widget` (the widget's ID, such as `text-3`). Data: `sidebar` (its sidebar's ID; for `removed`, the one it left), `from` (moved) and `old` and `new` (updated: the widget's settings, secrets masked). Moving a widget to the inactive list is `removed`.
* `user`: actions `created`, `deleted`, `role_changed`, `password_changed`, `profile_updated`. Object `user`. Data: `role`, `fields` (profile changes), `reassigned_to_id` (deleted), `network` (deleted on multisite).
* `plugin`: actions `installed`, `updated`, `activated`, `deactivated`, `deleted`. Object `plugin` (the plugin file). Data: the plugin's `name` and `version` headers, `old_version` on an update, `network_wide` on multisite.
* `theme`: actions `installed`, `updated`, `activated`, `deleted`. Object `theme`. Data: as for `plugin`.
* `core`: action `updated`. Object `core`. Data: `old_version`, `version`.
* `translation`: action `updated`. Object `plugin`, `theme` or `core` (the object ID is the plugin's or theme's slug, or `wordpress` for core). Data: `language` (the locale, such as `de_DE`), `type` and `version`.
* `site_editor`: actions `created`, `edited`, `deleted`, `reset`. Object `template`, `template_part`, `style`, `pattern` or `font` (the object ID is the post ID). Data: `slug`, `theme` (templates, parts and styles); edits also have `changed` and `diff` (old and new values; a style's diff is of its settings and styles as JSON, secrets masked). `reset` is deleting a customised template or part whose theme has the file, or emptying the global styles.
* `setting`: actions `added`, `updated`, `deleted`. Object `option` (the setting's name). Data: `old` and `new` (secrets masked), `network` on multisite.
* `woocommerce`: products, actions `created`, `edited`, `published`, `trashed`, `restored`, `deleted`, object `product`, data `product_type`; orders, actions `created`, `status_changed`, `edited`, `refunded`, `trashed`, `restored`, `deleted`, object `shop_order`, data `order_number` (plus `from` and `to` for `status_changed`, and `amount` and `currency` for `refunded`); stock, action `stock_changed`, object `product`, data `old`, `new`, `change`, `source`, `order_number` and `parent_id`; settings, action `settings_changed`, object `option`, data `old`, `new` and `tab`.
* `network`: sites, actions `created`, `deleted`, `archived`, `unarchived`, `spammed`, `unspammed`, `deactivated`, `activated`, object `site`, data `url`; users, actions `added_to_site` (data `role`), `removed_from_site`, `super_admin_granted`, `super_admin_revoked`, object `user`, data `site_id` where a site is involved.
* `site_health`: actions `status_changed` (object `test`, the test's slug; data `old`, `new` among `good`, `recommended`, `critical`, and `label`) and `checked` (object `test`, no ID; data `tests`, test slug ⇒ status, for tests with no earlier event). Recorded from WordPress's weekly Site Health check only.
* `email`: action `failed`. Object `mail` (no ID). Data: `recipients` (a count), `error_code`, `source` (the plugin folder, `theme` or the core screen, when known), `count` (failures folded into the row). Never an address, subject, message or error text.
* `privacy_request`: actions `requested`, `confirmed`, `completed`, `failed`. Object `request` (the request's ID). Data: `kind` (`export` or `erase`). Never the requester's email address.
* `system`: action `overflow`, recorded when a request records more than 100 events. Data: `not_recorded` (how many). Action `summary_failed`, recorded when the weekly summary email could not be sent. Data: `reason` (the mailer's message, without the address).

The hooks for developers: `perflog_record()` adds an event; `perflog_ignore` (`false`, the event) drops or keeps one; `perflog_ip` changes the stored address; `perflog_sensitive_patterns` and `perflog_sensitive_options` extend the masked names; `perflog_sensitive_value_patterns` adds value shapes (PCRE patterns) to mask; `perflog_view_capability` changes who can see the log; `perflog_loaded` runs once the plugin has loaded.

= Can I see every change to one setting? =

Yes. A setting event's Details has a History link to every recorded change of that option, newest first, with who, when, and before and after.

= Can I put a setting back? =

Yes. Open the History of a setting, press "Restore the earlier value" on a change or deletion, check the current value beside the one to restore, and press Restore. The restore is logged as a new change, so you can undo it. Values that were masked (secrets) or too large to store can't be restored, nor can settings that are not recorded.

= Can I read the log with WP-CLI? =

Yes: `wp performant-log list` prints this site's events, newest first, 100 by default (`--limit=0` for all). Filter with `--user=<id, login or email>`, `--type=<type>` (such as `auth`, `content` or `setting`), `--since=<date>` (such as `2026-12-01` or `"-7 days"`, in the site's timezone), `--role=<role>` (such as `administrator`, for users who hold that role on this site) and `--ip=<address>` (exactly as stored), and choose `--format=table`, `json` or `csv`. Times are shown in UTC. On multisite, `--url` picks the site. For example: `wp performant-log list --type=auth --since="-7 days" --format=csv`.

= Can I export the log? =

Yes. On Tools → Activity Log, filter the log as you like, then press "Export CSV" or "Export JSON". The file holds every event the current filters show, not only the page on screen, newest first, with times in UTC. Values are masked as they are in the log, and the CSV is safe to open in a spreadsheet: a cell that would run as a formula starts with `'`. The buttons show when the view has events.

= Can a user get a copy of their activity? =

Yes. Tools → Export Personal Data includes an "Activity log" group: each event the user did, on every site of a network, with its time (UTC), site (on multisite), type, action, summary, IP address and browser. An event's details are left out, because they can hold other people's content. Where an event is about another user, that person's name is replaced in the summary by "another user". The log stores no email addresses, so an email that belongs to no user exports nothing.

= Can a user's personal data be erased from the log? =

Yes, with Tools → Erase Personal Data. The user's activity log entries are kept for the site's records, but anonymised: their IP address and browser are removed and their name becomes "Erased user". Entries about them by others, such as an administrator changing their role, name "an erased user" instead of their login, and a display name recorded in a profile change becomes `[erased]`. It works in batches of 500, so a long history never slows the site down.

= What happens to a site's log when the site is deleted? =

Its entries stay in the network's log until retention removes them, like any other entry; the deletion itself is recorded in the main site's log.

= How long is the log kept? =

60 days or 10,000 events, whichever comes first; change both on Tools → Activity Log → Settings. Once a day the plugin removes older events, and the oldest events beyond the limit, 500 at a time. WP-Cron runs it in its own background request (or your server's cron), not in a visitor's page load, and each small batch keeps the table free for new events; if there are many to remove it finishes over a few runs, five minutes apart. The Log tab shows how many events there are, the oldest, and when the last clean-up ran.

= The log table is missing =

The plugin's table was not created, or was removed, so nothing is being recorded. Go to Tools → Activity Log and press Repair; it creates the table again and your settings are kept. Copy diagnostics on the Support tab and paste them into a support request.

= The log table could not be created =

The database refused to create the table, and the page shows the database's own reason. Ask your host to let the site's database user create tables (the CREATE privilege), then go back and press Repair again. Copy diagnostics on the Support tab and paste them into a support request.

= Can I get a weekly summary by email? =

Yes. Under Tools → Activity Log → Settings, tick "Email a weekly summary of the log" and, if you like, set the address (the admin email by default; on multisite, the network's). Once a week, starting a week after you turn it on, your site's own mail sends a plain-text email: events by type, failed logins, the most active users, plugins and themes changed, and a link to the log. A week with no events sends nothing. If the email can't be sent, that is noted once in the log as a `system` event and tried again the next week. On multisite it covers the whole network and is sent from the main site.

= How do I get help? =

Ask on the plugin's support forum on wordpress.org. Then go to Tools → Activity Log → Support, press Copy diagnostics, and paste the block into your post. It describes WordPress, the server, the log table, your plugin settings and any problems found. It has no email addresses, no passwords, no user data, no IP addresses and no web addresses beyond your site's domain.

= What happens when I delete the plugin? =

Deleting it from the Plugins screen removes the activity log, its settings and its scheduled jobs (the daily clean-up and the weekly summary): nothing of the plugin is left in your database. To keep the log, tick "Keep the activity log when the plugin is deleted" on Tools → Activity Log → Settings first; the log and its settings then stay, and reinstalling the plugin shows the same log. Deactivating the plugin never deletes anything.

== Screenshots ==

1. Who changed what, and when? The log filtered to one user: logins, page and post edits, a setting and a plugin change, with a burst of failed logins counted in one row.
2. What exactly changed? A page edit's before and after, field by field.
3. Secrets never reach the log: a settings change with its secret value shown as [masked].
4. Settings: how long to keep events and how many at most, the Dashboard widget switch, and settings you don't want logged.

== Changelog ==

= 0.1.0 =
* Site Health status changes from WordPress's weekly check are recorded, with one baseline row on a fresh log.
* New Statistics tab: events per day, by type, the most active users and failed logins per day, as charts with tables, drawn without script.
* REST API: read-only `GET /performant-log/v1/events` and `/events/<id>`, with the log screen's filters, for administrators.
* The log screen filters by Role and IP address, and each event's details link to Similar events; exports follow the filters.
* WP-CLI: `wp performant-log list` takes `--role=<role>` and `--ip=<address>` filters, as the log screen does.
* Failed emails are recorded, one entry per error code and source per 10 minutes, with no address, subject or message.
* Privacy export and erasure requests are recorded: created, confirmed, completed and failed, never the requester's email address.
* Site Editor changes are recorded: templates, template parts, global styles, patterns and fonts. Patterns are now `site_editor` events, not `content` events.
* Translation updates are recorded: one event per plugin, theme or WordPress language pack and locale that updated, with the locale and version.
* Navigation menus created, renamed and deleted, their items added, removed and changed (one event per save) and their theme locations.
* Widgets added, removed, moved and changed.
* Categories, tags and other terms created, edited (with the old and new name, slug, description and parent) and deleted.
* WooCommerce stock changes: the old and new quantity of a product or variation, and whether an order, a product edit, Quick Edit, Bulk Edit, an import, the REST API or WP-CLI made it.
* Settings history: a setting event's Details has a History link to every recorded change of that option, newest first, with before and after.
* Settings history can put a changed or deleted setting back with a "Restore the earlier value" button and a confirmation screen; a restore is recorded as an ordinary change, marked with the event it restored, so it can be undone.
* Settings history masks values shaped like a key (a JWT, a long hexadecimal or base64 string) whatever the setting's name; the `perflog_sensitive_value_patterns` filter adds shapes.
* New "Only record these settings" field on the Settings tab: list the option names to record, and other settings are skipped.
* The Log tab fits a phone screen: below 782 px each event stacks its cells under their column names, and a Details diff shows Before above After.
* Weekly summary email, off by default: once a week, through your site's own mail, to the address on the Settings tab. A week with no events sends nothing; a failed send is logged once.
* The Log tab's status line is one translatable sentence per case, so translators can reorder it; its wording is unchanged.
* Export: "Export CSV" and "Export JSON" on the Log tab download every event the current filters show.
* Deleting the plugin removes the log, its settings and its scheduled clean-up, unless "Keep the activity log when the plugin is deleted" is ticked on the Settings tab.
* The status line on the Log tab counts the events in the log now (and names the oldest while they fit one page), then says when it was last pruned.
* Copy diagnostics and Tools → Site Health → Info now say when the log was last pruned, how many events that deleted, and the row count and oldest event it left ("Last prune: not yet" before the first run; on a network's other sites, "main site only").
* Multisite: the plugin is network-activated only, so there is one log for the whole network and its daily clean-up always runs. Activated on a single subsite, the log was never pruned.
* Copy diagnostics and Tools → Site Health → Info now list the plugin's settings by name and value, with "(default)" after each default one. The ignored settings show only how many there are.
* The readme now describes what the plugin records, what it never does, what is free, and how to install it.
* Privacy: when a deleted user's content goes to another user, the log stores that user by ID only and shows their current name, so Tools → Erase Personal Data leaves no trace of their name.
* Tools → Export Personal Data: where an event is about another user, that user's name is replaced by "another user" in the summary, and the summary is withheld when that user no longer exists.
* Looking around the admin of a fresh site no longer adds a row: Action Scheduler's `as_has_wp_comment_logs` is ignored by default.
* Multisite: deleting a user from Network Admin → Users is one "Deleted user" event, no longer also a "Removed from site" event for each of their sites.
* WooCommerce: the plugin now declares compatibility with the cart and checkout blocks (as well as order tables, HPOS), and its header names the WooCommerce versions it is tested with (11.2 to 11.3).
* Settings: options that plugins (or WordPress itself, such as `recently_activated`) write on their own while an administrator only opens a page are no longer logged as settings changes; settings someone saves still are.
* A plugin that adds over 100 options while it activates (LiteSpeed Cache, for one) no longer pushes its own activation out of the log: when a request has recorded 100 events, the newest setting change gives way to any other event and is counted in the "more events were not recorded" row.
* Tools → Activity Log: when Repair fails, or when events could not be saved, the error now ends with "Need help? Copy diagnostics and paste them into a support request.", linking to the Support tab.
* Privacy: Tools → Activity Log → Settings → "IP addresses" stores addresses in full (the default), anonymised to the network (/24 or /64) or not at all, for new events; the plugin suggests a paragraph for your privacy policy (Settings → Privacy → Policy Guide).
* Tools → Activity Log: an event's Details now has an "Open this item" link to the item's own WordPress screen (the post or page editor, the user's profile, the comment, Plugins, the theme, Updates, or the network's site). Deleted items and settings have no link. It adds no database query.
* Settings: an Ignored settings field, so changes to the options you name (`*` as a wildcard) are not logged, with the built-in list shown under it.
* Retention: a daily clean-up removes events older than the retention period and beyond the row cap, 500 rows at a time; the log screen shows its status.
* The events table: created on activation (and repaired from the admin when its version changes), written in one query per request, read newest first with filters.
* A request that records events adds exactly one query, the write at its end, also when an event holds non-ASCII text (an edited post's title, say): WordPress no longer looks up the table's character set first. Failed logins keep their two.
* Admin screens other than Tools → Activity Log make no extra database query: the table's version is autoloaded, and on multisite each site keeps an autoloaded copy of the network's version.
* Secrets are masked before anything is logged; the list is in the FAQ.
* Tools → Activity Log: every event, newest first, 50 a page, with a search box, User, Type and date filters, and a Details button per event. When the log table is missing, a Repair button there creates it again. The `perflog_view_capability` filter changes who can see the log (default `manage_options`).
* Tools → Activity Log → Settings: how long to keep events (default 60 days, 1 to 3,650) and how many at most (default 10,000, 1,000 to 1,000,000), whichever limit comes first. On multisite the settings are network-wide and only a network administrator can change them.* A "Recent activity" Dashboard widget with the five newest events and a link to the full log, off by default: turn it on with "Show recent activity on the Dashboard" in Tools → Activity Log → Settings. Only users who can see the log get it. While it is off, the Dashboard never queries the log table; on a single site it makes no extra query at all, and on multisite it reads the network-wide settings once.
* When the database refuses to save events (a full disk, a column changed by hand), Tools → Activity Log says how many were lost, when, and what the database said, until you dismiss it. Nothing is shown elsewhere and nothing is sent anywhere.
* The Activity Log screen's styles are right-to-left safe (logical CSS properties), so the Details button sits correctly on Arabic, Hebrew and Persian sites.
* Tools → Activity Log → Support: Copy diagnostics, a plain-text block about your site and the plugin (no email addresses, no passwords) to paste into a support request, with a button that copies it. Without JavaScript, select the text in the box and copy it.
* Details show a before/after diff, like the revisions screen's, for content, media and settings changes: changed words are struck through or underlined, a value too long to store in full says so with its SHA-256, and unchanged fields are left out.
* Logins, logouts, failed logins (collapsed per IP address and user for 10 minutes, with a count) and password resets; users created, deleted, given a new role, or edited.
* Posts, pages and custom post types created, edited, published (also by cron), moved to the trash and deleted, with the old and new title, content, status and slug of each edit (64 KB per value at most).
* Users → Profile has a "My activity" section listing the 20 newest events of your own account on this site (when, what, IP address and browser), for every user whatever their role. Failed logins on your account are listed without the address and browser of whoever tried. Users who can see the log get a link to it filtered to themselves. No other user's activity is shown there.
* Tools → Export Personal Data includes the user's activity log entries (time, site, type, action, summary, IP address and browser; never an event's details; another user's name is replaced in a summary).
* Tools → Erase Personal Data anonymises the user's activity log entries, 500 at a time: the IP address, browser and name are removed, entries about them name "an erased user", and the entries themselves are kept.
* Media uploaded, edited (title, caption, description and alt text, with old and new values) and deleted permanently.
* Comments approved, unapproved, marked as spam or not spam, moved to and restored from the trash, edited and deleted permanently. The comment's text and its author's details are not stored.
* Plugins and themes installed, activated, deactivated, updated (with the old and new version) and deleted, and WordPress core updates; automatic updates are shown as Cron.
* Settings added, changed and deleted, with the old and new values and secrets masked; on multisite, network settings too. Recorded when a logged-in user saves or acts (not when they only open a page), in WP-CLI and on plugin activation; settings whose names end in `_lock`, `_last_run`, `_version` or `_db_version` are ignored.
* WooCommerce products created, edited, published, moved to and restored from the trash, and deleted, with the old and new name, descriptions, status, slug, SKU, prices, stock and catalog visibility of each edit; a variation's changes are shown on its product. Stock changes are recorded as their own events.
* WooCommerce orders, on the order tables (HPOS) and on the posts storage: status changes (old and new status), orders created in the admin, over the REST API or with WP-CLI, edits (the names of the changed items, totals, address fields and payment method), refunds (amount and currency), trash, restore and permanent deletion. A customer's checkout shows as its first status change. No customer details are stored: no names, email addresses, phone numbers, addresses or refund reasons.
* Copy diagnostics, part 1: a plain-text summary of WordPress, the server, the log table, active plugins and detected problems, for pasting into a support request. It holds nothing personal and is never sent anywhere.
* Copy diagnostics, part 3: the same summary appears as a "Performant Activity Log" section in Tools → Site Health → Info, so WordPress's own "Copy site info to clipboard" includes it.
* When the log table can't be created, the plugin tries again on the next admin page instead of giving up, and Repair shows the database's reason and what to ask your host.
* WooCommerce settings saved on WooCommerce → Settings, including payment gateways, with the tab and masked old and new values; WooCommerce's own background option writes are ignored by default.
* Multisite: sites created, deleted, archived, marked as spam or deactivated and the reverse; users added to or removed from a site; super admin granted and revoked. Network Admin actions are shown in the main site's log.
* WP-CLI: `wp performant-log list`, with `--user`, `--type`, `--since`, `--role`, `--ip` and `--limit` filters and table, JSON or CSV output.
* Events are buffered in memory and written once at the end of the request; `perflog_record()`, `perflog_ignore` and `perflog_ip` for developers.
