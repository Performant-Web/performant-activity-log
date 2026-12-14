# src/Admin/: the log screen

Tools → Activity Log. `Plugin::boot()` calls `LogScreen::hook()` in the admin only. A view flows
like this: `LogScreen::render()` checks the capability and the table, reads the filters from the
request with `LogFilters::from_request()`, asks `Store::query()` for one page of rows and
`Store::users()` for the user list, then prints the filter form (`LogFilters::render()`) and the
rows (`LogTable::render()`). Each row's Details are split into diffs and other values by
`LogDiff::split()`, from the row already read: no extra query. Repair is a nonced POST to
`admin-post.php` handled by `LogScreen::repair()`. The CSS and JS are in `assets/` and load on this
screen only.

Details, including the four-query budget, are in [SPEC §7](../../SPEC.md#7-design).

| Class | What it does | Takes and gives | Tests |
| --- | --- | --- | --- |
| `LogScreen` | The screen: menu, assets, page, Repair, the failed-write notice. | `hook()`; `add_menu()` on `admin_menu`, `enqueue()` on `admin_enqueue_scripts`, `repair()` on `admin_post_perflog_repair`, `dismiss_write_error()` on `admin_post_perflog_dismiss_write_error`; `capability()` through `perflog_view_capability`. | `tests/phpunit/LogScreenTest.php`, `tests/phpunit/LogScreenBudgetTest.php`, `tests/e2e/log-screen.spec.ts` |
| `LogFilters` | The GET filter form and the query arguments it stands for. | `from_request()`, `query_args()`, `is_filtered()`, `page()`, `url()`, `render()`. | `tests/phpunit/LogScreenTest.php`, `tests/e2e/log-screen.spec.ts` |
| `LogTable` | Prints the rows, with a Details row each. | `render()` with the rows; prints HTML. | `tests/phpunit/LogScreenTest.php`, `tests/e2e/log-screen.spec.ts` |
| `LogDiff` | Builds the before/after diffs in a Details row. | `split()`: a row in, diffs and other values out. | `tests/phpunit/LogDiffTest.php`, `tests/e2e/log-diff.spec.ts` |
