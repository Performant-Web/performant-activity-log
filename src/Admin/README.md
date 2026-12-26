# src/Admin/: the log screen, its Statistics, Settings and Support tabs and the Dashboard widget

Tools → Activity Log. `Plugin::boot()` calls `LogScreen::hook()` in the admin only. A view flows
like this: `LogScreen::render()` checks the capability and the table, reads the filters from the
request with `LogFilters::from_request()`, asks `Store::query()` for one page of rows and
`Store::users()` for the user list, then prints the filter form (`LogFilters::render()`), the Export CSV and Export JSON buttons
(`ExportHandler::render_buttons()`, nonced GET links to `admin-post.php` handled by `ExportHandler::download()`) and the
rows (`LogTable::render()`). Each row's Details are split into diffs and other values by
`LogDiff::split()`, from the row already read: no extra query, except a deleted user's heir (`reassigned_to_id`), looked up with `get_userdata()` to show their login (#139); `ObjectLink::url()` adds the link to the object's own screen, also without a query. Repair is a nonced POST to
`admin-post.php` handled by `LogScreen::repair()`. The CSS and JS are in `assets/` and load on this
screen only. The Settings tab (`&tab=settings`) is printed by `SettingsScreen::render()`; its form
posts to `admin-post.php`, handled by `SettingsScreen::save()`, which saves through `Settings::update()`.
The Support tab (`&tab=support`) is printed by `SupportScreen::render()`: `Diagnostics::text()` in a
read-only textarea, and a "Copy diagnostics" button that `assets/js/admin-support.js` reveals.
`DashboardWidget::register()` runs on `wp_dashboard_setup` and adds the "Recent activity" widget only
when the `dashboard_widget` setting is on; its `render()` reads `Store::recent()` once.
`ProfileActivity::render()` runs on `show_user_profile` (the user's own profile only) and lists their
20 newest events from one `Store::query()`.

Details, including the four-query budget, are in [SPEC §7](../../SPEC.md#7-design).

| Class | What it does | Takes and gives | Tests |
| --- | --- | --- | --- |
| `LogScreen` | The screen: menu, assets, page, Repair. | `hook()`; `add_menu()` on `admin_menu`, `enqueue()` on `admin_enqueue_scripts`, `repair()` on `admin_post_perflog_repair`; `capability()` through `perflog_view_capability`. | `tests/phpunit/LogScreenTest.php`, `tests/phpunit/LogScreenBudgetTest.php`, `tests/e2e/log-screen.spec.ts` |
| `WriteErrorNotice` | The failed-write notice on the log screen, and its Dismiss. | `render()`; `dismiss()` on `admin_post_perflog_dismiss_write_error` (hooked by `LogScreen`). | `tests/phpunit/LogScreenTest.php`, `tests/e2e/log-screen.spec.ts` |
| `SettingsScreen` | The Settings tab: the retention fields, the Dashboard switch and their save. | `hook()`; `save()` on `admin_post_perflog_save_settings`; `render()`, `url()`, `is_current()`, `can_save()`. | `tests/phpunit/SettingsTest.php`, `tests/e2e/settings-screen.spec.ts` |
| `SupportScreen` | The Support tab: Copy diagnostics in a read-only textarea, and its copy button. | `hook()`; `enqueue()` on `admin_enqueue_scripts` (this tab only); `render()`, `markup()`, `url()`, `is_current()`. | `tests/phpunit/SupportScreenTest.php`, `tests/e2e/support.spec.ts` |
| `StatsScreen` | The Statistics tab (F17): the 7, 30 or 90 day window as plain links, then the charts and tables from `StoreStats::window()`; the empty, failed and 403 states. | `render()`, `url()`, `is_current()`, `days()`. | `tests/phpunit/StatsScreenTest.php`, `tests/phpunit/LogScreenBudgetTest.php`, `tests/e2e/statistics.spec.ts` |
| `StatsChart` | Pure: figures in, escaped HTML out. Inline SVG charts (events per day stacked by type, by type, failed logins per day), each with a pattern per series and a table of the same numbers; the top users as a table. | `per_day()`, `by_type()`, `failed_logins()`, `users()`, `series()`. | `tests/phpunit/StatsChartTest.php` |
| `ExportHandler` | Export CSV and Export JSON on the Log tab, and their download. | `render_buttons()` with the filters and total; `url()`; `download()` on `admin_post_perflog_export` (hooked by `LogScreen`), `send()`, `headers()`. | `tests/phpunit/ExportHandlerTest.php`, `tests/e2e/export.spec.ts` |
| `LogFilters` | The GET filter form and the query arguments it stands for. | `from_request()`, `query_args()`, `is_filtered()`, `page()`, `url()`, `render()`. | `tests/phpunit/LogScreenTest.php`, `tests/e2e/log-screen.spec.ts` |
| `SettingsHistory` | The history view of one setting (F19): `&history=<option>` is the Log tab filtered to `object_type` `option` and that `object_id`; the History link in a setting row's Details. | `option_from()`, `url()`, `has_history()`; used by `LogFilters` and `LogTable`; no query of its own. | `tests/phpunit/SettingsHistoryTest.php`, `tests/phpunit/LogScreenTest.php`, `tests/phpunit/LogScreenBudgetTest.php` |
| `StatusLine` | The status line above the table: the count, the oldest and the last prune, one translatable sentence per case. | `text()`: the table's query and the filter flag in, the text out; reads the prune option, no query. | `tests/phpunit/PrunerTest.php`, `tests/phpunit/PrunerMultisiteTest.php` |
| `LogTable` | Prints the rows, with a Details row each. | `render()` with the rows; prints HTML. | `tests/phpunit/LogScreenTest.php`, `tests/e2e/log-screen.spec.ts` |
| `ObjectLink` | The "Open this item" link in a Details row: the object's own WordPress screen. | `url()`: a row in, an admin URL or `''` out; no query. | `tests/phpunit/ObjectLinkTest.php`, `tests/phpunit/LogScreenTest.php`, `tests/e2e/log-screen.spec.ts` |
| `LogDiff` | Builds the before/after diffs in a Details row. | `split()`: a row in, diffs and other values out. | `tests/phpunit/LogDiffTest.php`, `tests/e2e/log-diff.spec.ts` |
| `DashboardWidget` | The Dashboard's "Recent activity" widget, off by default. | `hook()`; `register()` on `wp_dashboard_setup`; `render()` prints the five newest events. | `tests/phpunit/DashboardWidgetTest.php`, `tests/e2e/dashboard-widget.spec.ts` |
| `ProfileActivity` | "My activity" on the user's own Profile screen. | `hook()`; `render()` on `show_user_profile`: the 20 newest of the user's own events. | `tests/phpunit/ProfileActivityTest.php`, `tests/e2e/profile-activity.spec.ts` |
| `RoleFilter` | A role into user IDs for the Role filter (F16); no admin-only code, so the CLI and REST can use it. | `user_ids()`: a role in, up to 1,000 IDs by ID ascending out (one `get_users()` query), `null` for an unknown role; `truncated()`. | `tests/phpunit/RoleFilterTest.php` |
