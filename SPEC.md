# SPEC: Performant Activity Log

| Field | Value |
| --- | --- |
| Slug | `performant-activity-log` |
| Status | approved (Mike, 12-12, factory#344) |
| Last updated | 2026-12-12 |
| Minimum versions | WordPress 6.8, PHP 8.0 (as cm; factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-activity-log.md`; data in Performant-Web/plugin-scout |
| Taste and defaults | factory [`design-guidance.md`](https://github.com/Performant-Web/factory/blob/main/design-guidance.md) |

## 1. One-liner
Who changed what, and when. A fast activity log that never slows your site, never takes it down, and never floods your inbox.

## 2. Who has the problem
Site owners and agencies who need to answer "who changed this page / setting / plugin, and when" after something breaks or for a client handover; stores that need a record of order and product edits; anyone asked for an audit trail (SOC 2 questionnaires, GDPR records).

## 3. The pains we fix (77 low-star reviews across the top plugins; shares overlap)
- **P1 Crashes and slowdowns (47%):** fatal errors after updates, four updates in a month, logging that adds work to every page load.
- **P2 Paywalled basics (26%):** "doesn't really have features, you need Premium"; retention and search behind a paywall.
- **P3 Nags and noise (22%):** notices outside the plugin's pages; "40 emails a week"; log tables full of transient and option churn nobody asked for.
- **P4 Trust:** an activity log that misses events, or that logs secrets, is worse than none.

## 4. Competitors and our angle
Simple History (300k+, 4.9★) is excellent and free-first; WP Activity Log (300k+) is the enterprise one with a heavy Pro. The market is large (978k+ installs across 13 plugins). **Our angle:** Simple History's honesty with a performance promise competitors can't make (zero added work on page loads, write-once at shutdown, bounded tables), no nags, retention and search free, and Pro only for alerts, export and external storage.

## 5. Must never
1. Log passwords, tokens, API keys, nonces or secret option values. Mask by key pattern (`*password*`, `*secret*`, `*token*`, `*key*`) and by WordPress's known sensitive options; the masking list is public and extensible.
2. Add work to a front-end page load beyond buffering events in memory; write once at `shutdown`, in one query. On cron-time and REST requests the same.
3. Flood the inbox: free sends no email; Pro alerts are digests with per-rule rate limits, never one email per event.
4. Let the table grow without bound: a row cap and a retention period are always on (defaults below), pruned by a daily event in small batches.
5. Log transient and cache churn, cron ticks, or our own writes. The ignore list is on by default and editable.
6. Show a notice outside the plugin's own screen, or an admin-bar item.

## 6. Scope
**Free (v0.1):**
- **F1 Record:** logins and failed logins (rate-limited per IP/user), content (posts, pages, CPTs: create, edit, publish, trash, delete, with a before/after diff for title, content, status, slug), media, comments moderation, users (create, role change, delete, profile), plugins and themes (install, activate, update, delete), core updates, settings changes (option key, masked values), WooCommerce products, orders and settings when WooCommerce is active, multisite network actions. Each event: who (user or "system/cron/WP-CLI"), what, when (UTC, shown local), where (IP, user agent summarised), and context (object type and ID, link).
- **F2 Browse:** one screen, newest first, with search and filters (user, type, object, date range), a diff view for content and settings changes, keyboard-accessible; a dashboard widget **off** by default.
- **F3 Retention:** keep 60 days or 10,000 rows (whichever first) by default; both configurable; pruning daily in batches of 500; a status line "rows, oldest, last prune".
- **F4 Privacy:** IP storage optional (default on, since it is the point of a log; anonymised to /24 or /64 with one switch); exporter and eraser integration; a per-user "my activity" view in the profile.
- **F5 WP-CLI:** `wp performant-log list --user= --type= --since=`, `--format=json|csv`.
- **F6 Developer API:** `perflog_record( $event )` for other plugins; `perflog_ignore` filter; stable event types documented.

**Pro (later, candidates):** alert digests by rule (hourly/daily, email or webhook), export (CSV, JSON, scheduled), session view and forced logout, external storage (syslog, S3-compatible, Logtail), longer retention and search across archives, per-site policies on multisite.

## 7. Design
- One custom table `perflog_events` (id, ts, user_id, user_label, type, action, object_type, object_id, summary, data JSON, ip, ua_short, site_id), indexed on (ts), (user_id, ts), (type, ts), (object_type, object_id). No `wp_options` writes per event.
- Buffer in memory per request; one multi-row INSERT at shutdown; if the table is missing, skip silently and show Repair on the status screen (SPEC §8-style, as cm's run log).
- `Recorder` (`src/Recorder.php`, with the global `perflog_record()` in `src/functions.php`): the only way into the log. Validates an event (`type` and `action` are 1–40 characters of `a-z 0-9 _ -`; stable types in `Recorder::TYPES`), fills in when (UTC), who (user, else `WP-CLI`, `Cron` or `System`), where (`REMOTE_ADDR` only, through `perflog_ip`, and the user agent summarised by `UserAgent`; both empty under WP-CLI and cron), masks `data`, applies `perflog_ignore` (default rule: transients, `cron`, `rewrite_rules`, `perflog_*` and `action_scheduler_*` settings, WooCommerce's background writes (`woocommerce_admin_*`, `wc_admin_*`, `wc_remote_inbox_*`, `woocommerce_tracker_*` and `woocommerce_marketplace_suggestions`), and names ending in `_lock`, `_last_run`, `_version` or `_db_version`), and buffers at most 100 events per request plus one `system`/`overflow` event. The first buffered event hooks one `shutdown` write; every failure is caught.
- `Admin\LogScreen` (`src/Admin/LogScreen.php`, with `Admin\LogFilters` for the GET filter form, `Admin\LogTable` for the rows and `Admin\LogDiff` for the before/after diffs in each Details row; `assets/css/admin-log.css`, `assets/js/admin-log.js`): Tools → Activity Log (F2), server-rendered, 50 events a page, newest first. Capability `manage_options` through `perflog_view_capability` (§10). At most four queries a view: the table check, the rows, the count, the user list (`Store::users()`, one `DISTINCT`). A missing table shows an error notice with Repair (a nonced POST that calls `Store::install()`) on this screen only (§5.6). A Details row shows each `data.diff.<field>` pair, and a settings event's top-level `old`/`new` pair, as core's `wp_text_diff()` table captioned with the field's name (arrays as pretty JSON); an unchanged field shows nothing, a cut pair adds a note with both SHA-256 hashes, and a settings side too large to store shows its size. Every other `data` key is listed by name and value. The diffs are built from the rows already read: no query. Hooked in the admin only; its assets load on this screen only.
- `UserAgent` (`src/UserAgent.php`): a pure function that turns a user agent into "Browser on System"; the full user agent is never stored.
- Diffs computed at write time for text fields with a size cap (store a hash and the first N KB).
- `Masker` (`src/Masker.php`): pure functions that replace secret values with `[masked]` before an event is buffered (§5.1); patterns and known names extensible by `perflog_sensitive_patterns` and `perflog_sensitive_options`, listed in the readme FAQ.
- `Listeners\Auth` (`src/Listeners/Auth.php`) and `Listeners\Users` (`src/Listeners/Users.php`): hooked on every request (no query), they turn login and user hooks into `auth` events (`login`, `logout`, `login_failed`, `password_reset_requested`, `password_reset`) and `user` events (`created`, `role_changed`, `deleted`, `profile_updated`, `password_changed`). A failed login for a name that matches no user stores no trace of the name. A profile change names the fields that changed; only the display name keeps its values; an email or password change keeps no value.
- `Listeners\Content` (`src/Listeners/Content.php`): hooked on every request (no query), it turns post hooks into `content` events (`created`, `edited`, `published`, `trashed`, `deleted`; object `post`) for every post type with `show_ui`, except `attachment`, `product` and `shop_order*`; revisions, autosaves and auto-drafts are never recorded. One event per save, chosen from the status transition and recorded on `wp_insert_post`; a save that changes no field (ignoring `post_modified*` and a draft's floating date) records nothing. `edited` and `published` hold `changed` (the field names) and `diff` (old/new of title, content, status and slug; a value over 64 KB keeps its first 64 KB at a UTF-8 boundary plus the SHA-256 of both full values). A post password is named, never stored.
- `Listeners\Media` (`src/Listeners/Media.php`): hooked on every request (no query), it turns attachment hooks into `media` events (`uploaded`, `edited`, `deleted`; object `attachment`; `data` holds `file`, the file's base name, and `mime`). `edited` is recorded when the title, caption or description changes (`data.diff` holds old/new of `post_title`, `post_excerpt` and `post_content`, cut as content diffs are), and separately when the alt text changes (`data.diff.alt`); a save that changes none of them records nothing. The meta WordPress removes while deleting an attachment is not an edit. An empty title reads as the file name. Image edits in the media editor are not recorded.
- `Listeners\Comments` (`src/Listeners/Comments.php`): hooked on every request (no query), it turns comment moderation hooks into `comment` events (`approved`, `unapproved`, `spam`, `not_spam`, `trashed`, `restored`, `edited`, `deleted`; object `comment`; `data.post_id` the post it is on). A change from the trash is `restored` and from spam `not_spam`, whatever the new status. A new comment or reply is not recorded. The comment's text and its author's name, email, website and IP are never stored.
- `Listeners\Extensions` (`src/Listeners/Extensions.php`): hooked on every request (no query), it turns plugin, theme and upgrader hooks into `plugin` and `theme` events (`activated`, `deactivated` (plugins), `installed`, `updated`, `deleted`; object the plugin file or the theme's folder; `data` holds `name` and `version` read from the header, and `old_version` for an update) and `core` events (`updated`, object `wordpress`, with `version` and `old_version`). An update records one event per plugin or theme that succeeded, with the version read before its files were replaced; a failed install, update or deletion records nothing. A missing header names the item by its file or folder. Translation updates are not recorded.
- `Listeners\Settings` (`src/Listeners/Settings.php`): hooked on every request (no query), it turns option hooks into `setting` events (`added`, `updated`, `deleted`; object `option`, the option name; `data` holds `old` and `new` as WordPress passed them, and `network` true for a multisite network option). Recorded only with a logged-in user, under WP-CLI or during a plugin's activation; front-end and cron requests without a user record none (DECISIONS row 89). A sensitive option name has both sides masked; any other change that masking hides entirely records nothing. A side whose JSON is over 64 KB is kept as `{ sha256, bytes, truncated }` of its masked JSON.
- `Listeners\Network` (`src/Listeners/Network.php`): hooked from `Plugin::boot()` only on multisite (no query), it turns site and network-user hooks into `network` events. Sites (object `site`, the blog ID; `data.url` the domain and path): `created`, `deleted`, `archived`, `unarchived`, `spammed`, `unspammed`, `deactivated`, `activated`. Users (object `user`, the user ID; `data.site_id` for a site): `added_to_site` (with `data.role`), `removed_from_site`, `super_admin_granted`, `super_admin_revoked`. Adding a new site's first administrator is part of `created`, and removing a user who is being deleted records nothing (`Listeners\Users` records the deletion). WordPress switches to the target site for some of these hooks; the event is kept on the site the caller was on, so Network Admin actions appear in the main site's log and a user added from a site's own admin in that site's.
- `Listeners\WooSettings` (`src/Listeners/WooSettings.php`): hooked from `Plugin::boot()` only when WooCommerce is active (no query), it tracks WooCommerce → Settings saves: from `woocommerce_settings_save_<tab>` (early) to `woocommerce_update_options` (late); `WooSettings::tab()` is the tab's ID, or null outside a save. In that window `Listeners\Settings` records each option change once, as a `woocommerce` event (`settings_changed`; object `option`, the option name) with the same `old`/`new` data, masking and 64 KB rule, plus `data.tab`. A payment gateway's settings array is masked by key name (`secret_key`, `api_key`, `webhook_secret`, …).
- `Listeners\WooProducts` (`src/Listeners/WooProducts.php`): hooked from `Plugin::boot()` only when WooCommerce is active (no query), it turns product saves into `woocommerce` events (`created`, `edited`, `published`, `trashed`, `restored`, `deleted`; object `product`, the product ID; `data.product_type`). A product is saved as a post and as a WooCommerce object, one often inside the other; their changes are one event per save, recorded when the outermost ends, and a save that changes nothing records nothing. `edited` and `published` hold `changed` (WooCommerce's property names) and `diff` (old/new, cut as content diffs are) of name, description, short description, status, slug, SKU, regular and sale price, stock status, stock quantity and catalog visibility. A variation's change is an `edited` event on its parent with `data.variation_id`. Stock an order changes (checkout, refund restock, order edit) is not a product edit and is not recorded.
- `Cli\ListCommand` (`src/Cli/ListCommand.php`): `wp performant-log list` (F5), registered from `Plugin::boot()` only under WP-CLI. Reads the current site's events through `Store::query()` only (`--url` picks the site on multisite), newest first, 100 a page up to `--limit` (default 100, `0` for all). Filters: WP-CLI's global `--user=<id|login|email>` as typed on the command line (WP-CLI checks it and never passes it to a command; a `user:` in `wp-cli.yml` does not filter), `--type` (the Recorder's slug rule), `--since` (any `strtotime()` date, read in the site's timezone, turned into UTC). Prints `id`, `ts` (UTC), `user`, `type`, `action`, `object_type`, `object_id`, `summary`, `ip` with WP-CLI's formatter, `--format=table|json|csv` (default `table`); no rows prints `[]` or the CSV header and exits 0. Exits 1 for an invalid `--type`, `--since` or `--limit`, an unknown `--user`, or a missing table. No capability check (WP-CLI runs as the server user); it only reads, so it records nothing.
- `Diagnostics` (`src/Diagnostics.php`): Copy diagnostics, part 1 (CORE C8). `Diagnostics::text()` builds a plain-text block for support, only when called (no hooks), in English, one `Key: value` per line under `### WordPress`, `### Performant Activity Log`, `### Plugins` and `### Problems`: WordPress, PHP, database and web server versions; multisite and the object cache drop-in, yes or no; the home URL's scheme and host; the plugin's version and the stored `perflog_db_version` against `Store::DB_VERSION`; whether the table exists, with its row count and oldest and newest `ts`; the settings by name and value (none yet); WooCommerce and its version; the theme and active plugins, names and versions only; our last 20 `system` events (`overflow`, `prune`), time and summary only. Problems named with their cause: the table missing, the DB version behind. Nothing personal: no user, email, IP, user agent, another event's summary or object, or other URL. At most four queries (the table check; count with min/max `ts`; the system events); with the table missing it says `Table: missing` and does not query it.
- Login brute-force noise: failed logins collapsed per IP/user per 10 minutes with a count (`Recorder::collapse()`, written at shutdown by `Store::bump()`: a lookup of the newest matching row, then an update of its `data.count`, `ts` and summary, or an insert; the one event that costs two queries).

## 8. Performance budget
- Front-end page load: +0 queries when nothing changed; +1 INSERT at shutdown when something did; under 2 ms added.
- Admin screens: +0 queries on screens other than ours.
- The log screen with 10,000 rows: under 300 ms server time, 5 queries or fewer; with 200k rows (large fixture) under 600 ms.
- Daily prune: batched; never a full-table DELETE.

## 9. Compatibility and tests
- WordPress oldest-supported/most-common/newest; multisite; WooCommerce current and one back; object cache on and off.
- PHPUnit: masking (a settings change containing a key never reaches the table), buffering and single write, retention/prune, ignore list, exporter/eraser, every recorded event type.
- Playwright: edit a page → the event with a diff; a failed login burst → one collapsed row; filters; the org pain suite reproduces P1–P3 (a page load with the plugin active adds no queries).
- Large fixture: 200k rows, screen and prune within budget (§8).

## 10. Privacy, security, install
- No outside connections. Support context comes from Copy diagnostics (`Diagnostics`, §7), a block the user copies and pastes; nothing is sent. IPs are personal data: documented, optional, anonymisable, erased by the eraser.
- The table is readable only by `manage_options` (filterable); the per-user view shows only the user's own rows.
- Uninstall drops the table and options unless the user keeps the log.

## 11. Decisions (Mike, 12-12; factory#344)

Approved with every recommendation accepted.

1. **Default retention:** 60 days or 10,000 rows, whichever comes first (F3); Pro extends.
2. **IP storage default:** on, full IP, with the anonymise switch on the settings screen and in the readme's privacy section (F4).
3. **WooCommerce events:** free (F1). Pro is alerts, export and external storage.
4. **Diff storage cap:** 64 KB per field (§7).
5. **Name and slug:** "Performant Activity Log", `performant-activity-log`.
