# src/Cli/: the log in a terminal

`wp performant-log list` prints the current site's events, newest first. `Plugin::boot()` calls
`ListCommand::register()` only under WP-CLI, so a web request never loads the class. The command
reads through `Store::query()` only, 100 rows a page up to `--limit`, and prints them with WP-CLI's
formatter. It only reads, so it records nothing; there is no capability check, as WP-CLI runs as
the server user.

Inputs: WP-CLI's global `--user=<id|login|email>` as typed on the command line (only that user's
events), `--type`, `--since` (a date in the site's timezone, such as `2026-12-01` or `"-7 days"`),
`--role=<role>` (only users who hold the role on this site; an unknown role exits 1),
`--ip=<address>` (exact, as stored; an invalid address exits 1), `--limit` (default 100, `0` for
all), `--format=table|json|csv` (default `table`), and `--url` to pick the site on multisite.

Output: the columns `id`, `ts` (UTC), `user`, `type`, `action`, `object_type`, `object_id`,
`summary`, `ip`. No rows prints `[]` or the CSV header and exits 0. It exits 1 for an invalid
`--type`, `--since` or `--limit`, an unknown `--user`, or a missing table.

Details are in [SPEC §7](../../SPEC.md#7-design) (`Cli\ListCommand`).

| Class | What it does | Takes and gives | Tests |
| --- | --- | --- | --- |
| `ListCommand` | `wp performant-log list`: the site's events, filtered, in a table, JSON or CSV. | `register()` from `Plugin::boot()`; `__invoke()` with the options above; prints rows, exits 0 or 1. | `tests/phpunit/ListCommandTest.php`, `tests/e2e/cli-list.spec.ts` |
