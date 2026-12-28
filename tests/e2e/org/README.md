# Org pain suite

The shared end-to-end tests every Performant plugin runs. They encode the factory's trust rules (STANDARDS.md §1) and the most common failure patterns from wordpress.org reviews. The full list, with what each test does and when it fails, is in the factory's [QUALITY.md §3](https://github.com/Performant-Web/factory/blob/main/QUALITY.md).

| Spec | Checks | Here |
| --- | --- | --- |
| `lifecycle.spec.ts` | activate → every screen → main flow → deactivate → uninstall with a clean `debug.log` and nothing left behind (QUALITY §3.1); a second run with "Keep the activity log when the plugin is deleted" ticked leaves only the table, `perflog_db_version` and `perflog_settings`. Uninstall runs `uninstall.php` with `wp plugin uninstall --skip-delete`, since the plugin's folder is the checkout | present |
| `no-nags.spec.ts` | no notices from us outside our own screens | present |
| `menus.spec.ts` | only the menu entries SPEC §7 declares (one Tools submenu) | present |
| `no-outbound.spec.ts` | no outbound request from our files with default settings (activation, main flow, cron), and no front-end request to a host the site doesn't ask without us | present |
| `no-email.spec.ts` | no `wp_mail()` call from activation, the main flow, a failed-login burst, a settings save or the due cron events: not from our files, and not at all (SPEC §5 Must never 3) | present |
| `consent.spec.ts` | nothing sent before opt-in or after opt-out | retired: the plugin sends nothing, not even opt-in (factory#339) |
| `security.spec.ts` | every entry point of ours (the log screen, Repair, the settings save) refuses anonymous users, subscribers and missing or wrong nonces, with nothing changed; the spec expects the REST namespace index `performant-log/v1` and the two read-only routes `/performant-log/v1/events` and `/performant-log/v1/events/(?P<id>\d+)`, and no admin-ajax action; a new route or action fails the spec until it is added | present |
| `textdomain.spec.ts` | no early text-domain loading notices in a non-English locale; our screen's heading translated (untranslatable strings: PHPCS's i18n sniffs) | present |
| `autoload.spec.ts` | autoloaded options grow by at most 2 KB from before a first activation to after the main flow | present |
| `frontend-zero.spec.ts` | no added front-end queries beyond SPEC §8; time recorded, not gated (row 109) | present |
| `write-once.spec.ts` | a request that records an event adds exactly one query, the INSERT at shutdown: a front-end, a REST and a WP-Cron request (SPEC §5 Must never 2, §8 "+1 INSERT at shutdown when something did") | present |
| `no-churn.spec.ts` | an administrator, already logged in, who only opens Dashboard, Posts, Plugins, Updates, Site Health, Settings → General (and WooCommerce → Home and Orders when it is active), each until its own requests finish, then a `wp cron event run --due-now`, adds no row to the log; a failure lists each new row (SPEC §3 P3, §5 Must never 5). Churn it finds goes into the Recorder's default ignore rule | present |
| `a11y.spec.ts` | axe-core (WCAG 2.x A and AA rules) on the log screen with filters set and a Details row open, the Settings tab, the Support tab, "My activity" on the profile (one row), the Dashboard's "Recent activity" widget switched on, and the log screen's empty, missing-table and failed-write states: no serious or critical violations inside `#wpbody-content` (or, for the profile and widget, inside our own block); every violation is attached to the report | present |
| `upgrade.spec.ts` | upgrading from every released version keeps data and settings | not yet: nothing to upgrade from before 0.1.0 (#319) |

`frontend-zero.spec.ts` measures with the test-only mu-plugin `tests/e2e/fixtures/perf-mu-plugin.php` (QUALITY §5): the spec copies it into the tests site's `mu-plugins` and removes it afterwards. It records only requests that carry an `X-Perflog-Perf` header. `write-once.spec.ts` measures with it too, and also copies `tests/e2e/fixtures/write-once.php` into `mu-plugins`: with the plugin active, it records one `test` event on a front-end request with `?perflog_write_once=1` and from the single cron event `perflog_write_once_cron` (the REST request records its own `content`/`edited` event). The spec compares medians over 10 rounds, plugin inactive then active, and checks the events are in the table.

The other test-only fixtures are copied in the same way, by the spec that needs them, and removed after it:

- `security.spec.ts` copies `tests/e2e/fixtures/security-probe.php` into `mu-plugins`. For a logged-in user it answers the admin-ajax action `e2e_security_probe` with our admin-ajax and admin-post hooks and REST routes (by name or by a callback in our folder), and, with `nonce_for`, that user's own nonce for an action, so the spec can show a subscriber with a valid nonce is still refused.

- `no-outbound.spec.ts` copies `tests/e2e/fixtures/outbound-logger.php` into `mu-plugins`. It changes no request; it notes each `pre_http_request` with its URL, whether it is a loopback to the site, and the files on the call stack, in `wp-content/perflog-outbound.jsonl`. The spec fails on a non-loopback request with one of our files on the stack.
- `no-email.spec.ts` copies `tests/e2e/fixtures/mail-logger.php` into `mu-plugins`. It short-circuits every `wp_mail()` on `pre_wp_mail`, so nothing is sent, and notes each call's subject, recipient count and the files on the call stack in `wp-content/perflog-mail.jsonl`. The spec fails on any entry: one with our files on the stack, and, since none of its flows makes core send mail, any other.
- `lifecycle.spec.ts` runs `tests/e2e/fixtures/leftovers.php` with `wp eval-file` (nothing is copied): it uses no plugin code and prints, as JSON, everything with `perflog` in its name in the options and network options of every site, user and post meta keys, cron hooks, Action Scheduler groups, tables and the uploads folder.
- `textdomain.spec.ts` copies `tests/e2e/fixtures/performant-activity-log-de_DE.l10n.php` into `wp-content/languages/plugins` (and, as a stand-in for core's, to `wp-content/languages/de_DE.l10n.php`) and sets the site language to German. WordPress loads a domain just in time, and warns when that happens too early, only if a translation file exists.

`a11y.spec.ts` injects `axe-core` from `node_modules` (the dev image's copy) with `page.addScriptTag()` and calls `axe.run()` itself, so it needs no `@axe-core/playwright`.

`no-outbound.spec.ts` and `autoload.spec.ts` share the main flow in `tests/e2e/utils/main-flow.ts`: log in, edit a page, open Tools → Activity Log.

The specs land here as the screens and flows they test are built (ROADMAP *Now*). This folder is copied from the pilot into the shared template in factory PLAN Phase 6; until then, edit it here.

Run it with the rest of the e2e suite: `npx playwright test` (or only this folder: `npx playwright test tests/e2e/org`).
