# Release read: v0.1 against SPEC

Commit read: `d66a298` (main, 2026-12-24). Issue #230.

## What was read

`src/` (all of it, with attention to every request entry point), `uninstall.php` and the main file, against SPEC §5 first, then §6 flows and the parity table. The test names below come from `tests/phpunit/` and `tests/e2e/`. This read opened each test's name and the code it covers; it did not re-run each test on its own (the gate runs them all).

## Security look

Every entry point checked for capability, nonce, input handling, output escaping, prepared SQL.

| Entry point | Capability | Nonce | Input | Proof |
| --- | --- | --- | --- | --- |
| `admin_post_perflog_repair` (`LogScreen::repair`) | `LogScreen::capability()` | `check_admin_referer` | none | `org/security.spec.ts` "Repair without a nonce…", "Repair, even with the subscriber's own valid nonce" |
| `admin_post_perflog_save_settings` (`SettingsScreen::save`) | `can_save()` (view capability, plus `manage_network_options` on multisite) | `check_admin_referer` | only keys of `Settings::DEFAULTS`, strings, `sanitize_textarea_field`, then `Settings::update()` validates | "the settings save without a nonce…", "…subscriber…" |
| `admin_post_perflog_dismiss_write_error` | view capability | `check_admin_referer` | none; `wp_safe_redirect` | "Dismiss without a nonce…" |
| `admin_post_perflog_export` (`ExportHandler`) | view capability | `check_admin_referer` | format against a fixed list; filters validated by `LogFilters` | `ExportHandlerTest::test_a_subscriber_is_forbidden`, `test_a_bad_or_missing_nonce_is_refused`, `test_an_unknown_format_is_a_bad_request` |
| Log, Settings, Support screens | view capability | n/a (read only; filters come from `$_GET` through `LogFilters`) | `LogFilters` | "the log screen: 403 and no event" |
| Dashboard widget, profile "My activity" | view capability; profile shows only the user's own rows | n/a | none | `DashboardWidgetTest::test_a_user_without_the_capability_does_not_get_it`, `ProfileActivityTest::test_a_subscriber_sees_only_their_own_20_newest_events_with_the_count_in_two_queries` |
| `wp performant-log list` | WP-CLI (shell access) | n/a | read only | `ListCommandTest`, `cli-list.spec.ts` |
| REST routes | none registered (SPEC: later) | | | grep for `register_rest_route`: no match |

SQL: every query in `Store*.php`, `Diagnostics.php` goes through `$wpdb->prepare` with `%i`, `%s`, `%d`. The two places that build a statement from parts (`Store::update_rows` placeholders, `Lifecycle::drop_tables`) use only placeholders built from counts and a table name from a constant. Output: summaries are escaped on render (`DashboardWidgetTest::test_a_script_summary_is_escaped`, `ProfileActivityTest::test_a_script_summary_is_escaped`). Multisite: `StoreQuery` adds `site_id` for subsites (`ExportHandlerTest::test_a_subsite_exports_its_own_rows_only`); settings save needs `manage_network_options`.

## "Must never" (SPEC §5)

| # | Line | What proves it |
| --- | --- | --- |
| 1 | No passwords, tokens, keys, nonces, secret option values | `MaskerTest` (`test_each_pattern_is_sensitive_in_any_case`, `test_the_json_of_the_result_contains_no_fixture_secret`, others); `RecorderTest::test_a_secret_in_a_setting_event_never_reaches_the_table`, `test_a_secret_in_the_reason_is_stored_masked` |
| 2 | Front end: buffer in memory, one write at shutdown | `RecorderTest::test_recording_runs_no_query_and_the_flush_runs_one_insert`; `org/write-once.spec.ts`; `org/frontend-zero.spec.ts` |
| 3 | At most one email a week, only after opt-in | `WeeklySummaryTest::test_a_run_sends_one_mail_with_the_summary_then_nothing_the_same_day`, `test_switch_off_sends_nothing_and_clears_the_event`; `org/no-email.spec.ts` |
| 4 | Table never grows without bound | `PrunerTest::test_old_rows_go_in_three_bounded_deletes`, `test_rows_beyond_the_cap_go_and_the_newest_stay`, `test_every_delete_is_bounded`; `RecorderOverflowTest`; `LargeFixtureTest` |
| 5 | No transient/cache/cron churn or our own writes | `RecorderRulesTest::test_the_default_rule_drops_churn_settings`, `test_saving_the_ignored_settings_is_not_itself_logged`; `org/no-churn.spec.ts` |
| 6 | No notice outside our screen, no admin-bar item | `org/no-nags.spec.ts`, `org/menus.spec.ts`. Seen by hand: Dashboard and Tools pages showed nothing of ours. |

## Parity table, v0.1 rows (SPEC §4)

| Row | What proves it |
| --- | --- |
| Posts, pages, CPTs, media, comments, users, logins, plugins, themes, core updates, settings (F1) | `ContentListenerTest`, `MediaListenerTest`, `CommentsListenerTest`, `UsersListenerTest`, `AuthListenerTest`, `ExtensionsListenerTest`, `SettingsListenerTest`; `EventTypesDocumentedTest`. Seen by hand: login, page publish, page edit with a diff, plugin activation, setting change. |
| WooCommerce orders, products, settings | `WooOrdersListenerTest`, `WooProductsListenerTest`, `WooSettingsListenerTest`; `woocommerce-order-events.spec.ts`, `woocommerce-hpos.spec.ts`. Not seen by hand: WooCommerce is not installed on the dev site. |
| Search and filters (user, type, date); details with before/after diff | `LogScreenTest`, `StoreQueryTest`, `LogDiffTest`; `log-screen.spec.ts`. Seen by hand: the Details row with a Content and Title diff. |
| Dashboard widget, off by default | `DashboardWidgetTest::test_it_is_off_by_default`. Seen by hand: the Settings checkbox is unticked. Switched on, it was looked at by hand at both widths. |
| Export CSV/JSON of the current view | `ExportHandlerTest` (the tests listed above plus `test_the_filters_narrow_the_export`); `export.spec.ts`. By hand: the two buttons are shown; the CSV and JSON responses were fetched and read. |
| Weekly summary email, off by default | `WeeklySummaryTest`, `SummaryEmailTest`. By hand: the checkbox is unticked, address field empty. No mail sent. |
| Retention 60 days / 10,000 rows, both settable | `PrunerTest`, `SettingsTest`. By hand: defaults 60 and 10000 on the Settings tab. |
| IP: full by default, with a switch | `RecorderIpSettingTest`, `IpAddressTest`; `ip-setting.spec.ts`. By hand: "Store in full (default)" is selected; the login row shows an IP. |
| WP-CLI list | `ListCommandTest`; `cli-list.spec.ts`; run by hand with `--type=user`. |
| Developer API, `perflog_record()`, `perflog_ignore` | `RecorderRulesTest::test_perflog_ignore_can_drop_any_event_and_sees_it_masked`, `EventTypesDocumentedTest`. |
| Privacy exporter, eraser, "My activity" in the profile (F4) | `PrivacyExporterTest`, `PrivacyEraserTest`, `ProfileActivityTest`. "My activity" seen by hand at both widths; the exporter and eraser not. |
| Admin-bar quick view: never | `org/menus.spec.ts`, `org/no-nags.spec.ts`. |

## Used by hand

Two passes. First (#230): dev site (WordPress 7.2, PHP 8.3, single site), real Chrome driven through DevTools, admin user. Second (#238), same stack: eight pages created then edited and a user with a long login name made with WP-CLI, so the log had 23 rows with long titles; screenshots at 1280 px and 390 px were looked at and not committed. States made: an empty result (search with no match) and a failed write (the `perflog_write_error` option set, so the red notice with Dismiss shows).

| Flow | 1280 px | 390 px |
| --- | --- | --- |
| Activate | Plugin was active; deactivate then activate again by WP-CLI worked, no output of ours. Activating again after uninstall also worked and made an empty log. | n/a |
| Log tab with events | 23 rows, long titles wrap to two lines, filters and Export buttons in a row, no cut-off. "WP-CLI" wraps to two lines in the Who column; harmless. | Filters wrap into three rows; the table is wider than the screen and scrolls sideways, so Type and IP address are off screen until scrolled. Readable. Fixed in [#241](https://github.com/Performant-Web/performant-activity-log/issues/241): below 782 px each row stacks its cells under their column names; at 390 px nothing is past the screen's edge. |
| Details with a diff | Opened on a page edit: Content and Title tables side by side, long title wraps, nothing cut. | Same row: the "After" column is past the right edge until the table is scrolled sideways (the page is 721 px wide inside a 390 px screen). Fixed in [#241](https://github.com/Performant-Web/performant-activity-log/issues/241): below 782 px Before sits above After, each full width; at 390 px the page is no wider than the screen. |
| Log, empty state | Same text and Clear filters link beside the Filter button; the form stays on one row. | "No events match these filters." with Clear filters; the layout holds. |
| Log, failed state | The notice runs full width on two lines with Dismiss under it, above the tabs; nothing cut. | Red notice: "7 events could not be saved…" with the database's message, Copy diagnostics link and Dismiss button; wraps well, no overflow. |
| Settings tab | Whole form visible, fields aligned, no cut-off. | Whole form usable. Found: the "Keep at most" field showed `1000(` (70 px, wp-admin's narrow-screen `max-width: 4.375em`). Fixed in this PR (`max-inline-size: 100%`, test in `AdminCssTest`); now 128 px and the five digits show. |
| Support tab | Diagnostics block and Copy diagnostics button fit; `Rows: 23` matches the log (#231 is fixed). | Readable, the block wraps, the button is visible. |
| Dashboard widget switched on | "Recent activity" in the left column with five rows and "View the full log"; long names wrap. | Same widget full width, wraps, no sideways scroll. |
| Profile "My activity" | Table with When, What, IP address, Browser; "Showing 3 of 3" and the link. | Columns narrow and the dates wrap to three lines; no sideways scroll. |
| Export CSV / JSON | Both links fetched from the page with the search `long`: 200, `text/csv` and `application/json`, `Content-Disposition: attachment` with a dated filename, the header row and the filtered rows. The browser's own save dialog was not seen. | Same links, same markup. |
| WP-CLI `performant-log list` | `--type=user --format=json` printed the one matching row. | n/a |
| Deactivate | Done by WP-CLI; the site worked, table and options stayed. | n/a |
| Uninstall | `wp plugin uninstall performant-activity-log --skip-delete`: the table, all four `perflog_*` options and the schedule were gone; the plugin's files stayed. | n/a |

Not done, because it needs an outside service or is not installed here: the weekly email (no mail server in the sandbox; the opt-in checkbox and empty address were seen, and `WeeklySummaryTest` covers a send), WooCommerce screens (not installed; the Woo specs cover them), and a multisite network (the gate runs the multisite tests).

Seen while using it:
- The Log tab status line said `0 events, oldest none` over a table of 5 events, and the Support tab said `Rows: 6`. Filed as #231.
- Nothing moved while loading. Pages loaded without a visible layout shift.
- The console showed one `ERR_NAME_NOT_RESOLVED` on each admin page. The sandbox has no outside network. It was not traced to a source; the dev site also runs Query Monitor and shows an avatar, which are the likely requests. `org/no-outbound.spec.ts` is the test of our own files' requests.
- A WP-CLI run logged `Changed setting fresh_site` (an option WordPress itself changes on first run). Not filed: one row, once, on a new site.

## Not checked

- A multisite site by hand; WooCommerce by hand; the weekly email (see above); the browser's save dialog for an export; the 200k-row large fixture timing (`bin/check --large`).
- Keyboard use of the screen by hand (the `org/a11y.spec.ts` specs cover axe checks).
- The Playwright script by hand was not written: the browser was driven interactively, and the existing specs were not re-run apart from the gate.
