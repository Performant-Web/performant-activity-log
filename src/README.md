# src/: the plugin's core

The bootstrap (`performant-activity-log.php`) checks `Requirements`, registers the `Autoloader` and calls
`Plugin::boot()` on `plugins_loaded`. `boot()` hooks the listeners (`Listeners/`), the log screen
(`Admin/`, admin only), `SiteHealth` (admin only), the `PrivacyExporter`, the `PrivacyEraser`, the WP-CLI command (`Cli/`, WP-CLI only) and the read-only REST routes (`Rest/`).

An event flows one way: a listener (or another plugin, through `perflog_record()`) calls
`Recorder::record()`, which validates it, fills in who, when and where, masks `data` with `Masker`,
applies `perflog_ignore` and buffers it in memory. The first buffered event hooks `Recorder::flush()`
on `shutdown`, which writes the whole buffer with one `Store::insert_many()`. Nothing is written
before `shutdown`. Reading goes the other way: `Store::query()`, `Store::recent()` and `Store::users()`, with the SQL
built by `StoreQuery`.

Details of each class are in [SPEC §7](../SPEC.md#7-design); this file is only the map.

| Class | What it does | Takes and gives | Tests |
| --- | --- | --- | --- |
| `Plugin` | Hooks everything up, once; offers the privacy-policy text. | `boot()` on `plugins_loaded`; fires `perflog_loaded`; `add_privacy_policy_content()` on `admin_init`. | `tests/phpunit/PluginLoadsTest.php`, `tests/phpunit/RecorderIpSettingTest.php`, `tests/e2e/smoke.spec.ts` |
| `Recorder` | The only way into the log: validates, fills in, masks, filters and buffers events; writes them at shutdown. | `record()`, `collapse()`, `flush()` on `shutdown` (a refused write goes to the `perflog_write_error` option); filters `perflog_ignore`, `perflog_ip`. | `tests/phpunit/RecorderTest.php`, `tests/phpunit/RecorderRulesTest.php`, `tests/phpunit/RecorderIpSettingTest.php` |
| `EventCompleter` | Fills in an event's when, who and where, masks its data, and makes the overflow event; the row `Store` writes. | `complete()`, `overflow_event()`, `ip_setting()`, `user_label()`: an event array in, a row or a value out. | `tests/phpunit/RecorderTest.php`, `tests/phpunit/RecorderIpSettingTest.php`, `tests/phpunit/RecorderOverflowTest.php` |
| `WriteError` | Keeps the last failed write (the count, the time and the masked reason) in the `perflog_write_error` option, for the log screen. | `note()`, called by `Recorder::flush()` only after a failed write. | `tests/phpunit/WriteErrorTest.php`, `tests/phpunit/RecorderTest.php` |
| `Store` | The `perflog_events` table: write and read. | `table()`, `exists()`, `insert_many()`, `bump()`, `write_error()`, `query()`, `recent()`, `users()`, `user_rows()`, `update_rows()`; `install()`, `DB_VERSION` and `VERSION_OPTION` pass through to `StoreSchema`. | `tests/phpunit/StoreTest.php` |
| `StoreSchema` | The table's schema: creates it, checks it exists, records `perflog_db_version`, upgrades it on admin requests. | `install()`, `install_error()`, `maybe_upgrade()` on `admin_init`. | `tests/phpunit/StoreSchemaTest.php` |
| `StorePrune` | The prune's bounded queries, for `Pruner`. | `delete_older_than()`, `delete_beyond()`: at most the given rows; `counts()`; each `null` on a database error. | `tests/phpunit/PrunerTest.php`, `tests/phpunit/PrunerMultisiteTest.php` |
| `StoreSummary` | The weekly summary's figures: counts per type, failed logins, the most active users, the newest plugin and theme changes; the whole network table. | `week()`: a UTC window in, figures out (one query for an empty week, four at most); `null` on a database error. | `tests/phpunit/StoreSummaryTest.php` |
| `StoreStats` | The Statistics tab's figures for the last 7, 30 or 90 days (never beyond the retention): events per day and type, the 10 most active users, failed logins per day; the current site's rows. | `window()`: days in, figures out (three queries at most); `null` on a database error. | `tests/phpunit/StoreStatsTest.php`, `tests/phpunit/LargeFixtureTest.php` |
| `WeeklySummary` | The weekly summary's send: schedule, one `wp_mail()` a week, the failure record. | `hook()`; `run()` on `perflog_weekly_summary`; `sync()` after saving the settings and on activation; `unschedule()` on deactivation. | `tests/phpunit/WeeklySummaryTest.php` |
| `SummaryEmail` | The weekly summary's subject and plain-text body; no query, no hooks. | `subject()`, `body()`: figures, dates and the log screen's URL in, text out. | `tests/phpunit/SummaryEmailTest.php` |
| `Pruner` | The daily prune: retention period and row cap, in DELETEs of 500 rows; stores a status line. | `hook()`; `run()` on `perflog_prune`; `schedule()` on activation and `admin_init`; `unschedule()` on deactivation; `status()`. | `tests/phpunit/PrunerTest.php`, `tests/e2e/log-status.spec.ts` |
| `StoreQuery` | Builds the read SQL from filter arguments; runs nothing. | `rows_sql()`, `count_sql()`, `users_sql()`: strings. | `tests/phpunit/StoreQueryTest.php` |
| `SettingRestore` | Puts a setting back to the value a `setting` event recorded (F19): the rules, the hash check, the write; no hooks. | `can_restore()`: an event in, null or the reason out; `restore()`: an event ID and the shown value's hash in, `restored` and the summary or reason out; `current_hash()`. | `tests/phpunit/SettingRestoreTest.php` |
| `Masker` | Replaces secret values with `[masked]` before an event is buffered. | `is_sensitive_key()`, `looks_secret()`, `mask_value()`, `mask_array()`; filters `perflog_sensitive_patterns`, `perflog_sensitive_options`. | `tests/phpunit/MaskerTest.php` |
| `ValueMasker` | Masks a value shaped like a key (JWT, long hexadecimal or base64), whatever the name of its field. | `looks_like_secret()`, `mask()`; filter `perflog_sensitive_value_patterns`. | `tests/phpunit/ValueMaskerTest.php` |
| `Settings` | The typed settings: defaults, validation, reading and saving one option. | `all()`, `get()`, `get_cheaply()`, `update()`: error messages per rejected field. | `tests/phpunit/SettingsTest.php`, `tests/e2e/settings-screen.spec.ts` |
| `IpAddress` | Stores an IP address as the "IP addresses" setting says: in full, anonymised (/24 or /64) or not at all. | `stored()`, `anonymise()`: a string in, a string out. | `tests/phpunit/IpAddressTest.php`, `tests/e2e/ip-setting.spec.ts` |
| `UserAgent` | Turns a user agent into "Browser on System". | `summarise()`: a string in, a string out. | `tests/phpunit/UserAgentTest.php` |
| `Diagnostics` | The Copy diagnostics block for support. | `facts()`: sections of label/value pairs; `text()`: the same as plain text. | `tests/phpunit/DiagnosticsTest.php` |
| `SiteHealth` | Adds our section to Tools → Site Health → Info. | `hook()`; `add_section()` on `debug_information`. | `tests/phpunit/SiteHealthTest.php`, `tests/e2e/site-health.spec.ts` |
| `Export` | Writes every event a set of filters matches to a stream as CSV or JSON, 50 a batch (F7). | `write()`: filters, format, stream in; events written out. `csv_cell()`: the formula guard; `item()`: a row as exported, shared with the REST API. | `tests/phpunit/ExportTest.php` |
| `PrivacyExporter` | Adds a user's events to Tools → Export Personal Data. | `hook()`; `register()` on `wp_privacy_personal_data_exporters`; `export()`: one page of items. | `tests/phpunit/PrivacyExporterTest.php` |
| `PrivacyEraser` | Anonymises a user's events in Tools → Erase Personal Data, keeping the rows. | `hook()`; `register()` on `wp_privacy_personal_data_erasers`; `erase()`: one batch of 500. | `tests/phpunit/PrivacyEraserTest.php` |
| `Requirements` | Checks PHP and WordPress versions before anything else loads. | `are_met()`, `unmet()`, `render_notice()` on `admin_notices`. | `tests/phpunit/RequirementsTest.php` |
| `Autoloader` | Loads `Performant\ActivityLog\*` classes from `src/`. | `register()` with the base folder. | `tests/phpunit/PluginLoadsTest.php` |
| `functions.php` | The public `perflog_record()` for other plugins. | An event array; passes it to `Recorder::record()`. | `tests/phpunit/RecorderTest.php` |
| `Lifecycle` | The registry of everything the plugin creates (table, options, cron hook), and the uninstall that removes it unless the log is kept (CORE C12, SPEC §10). | `uninstall()`, called by `uninstall.php`; constants `TABLES`, `OPTIONS`, `CRON_HOOKS`, `KEPT_OPTIONS`. | `tests/phpunit/UninstallTest.php`, `tests/e2e/org/lifecycle.spec.ts` |

The folders `Admin/` and `Listeners/` have their own README.
