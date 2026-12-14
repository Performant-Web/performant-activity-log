# Org pain suite

The shared end-to-end tests every Performant plugin runs. They encode the factory's trust rules (STANDARDS.md §1) and the most common failure patterns from wordpress.org reviews. The full list, with what each test does and when it fails, is in the factory's [QUALITY.md §3](https://github.com/Performant-Web/factory/blob/main/QUALITY.md).

| Spec | Checks | Here |
| --- | --- | --- |
| `lifecycle.spec.ts` | activate → every screen → main flow → deactivate → uninstall with a clean `debug.log` and nothing left behind (QUALITY §3.1) | not yet |
| `no-nags.spec.ts` | no notices from us outside our own screens | present |
| `menus.spec.ts` | only the menu entries SPEC §7 declares (one Tools submenu) | present |
| `no-outbound.spec.ts` | no outbound requests with default settings and consent declined | not yet |
| `consent.spec.ts` | nothing sent before opt-in or after opt-out | not yet |
| `security.spec.ts` | every REST route and AJAX action refuses anonymous users, subscribers and missing nonces | not yet |
| `textdomain.spec.ts` | no early text-domain loading notices; strings translatable | not yet |
| `autoload.spec.ts` | autoloaded options grow by at most 2 KB | not yet |
| `frontend-zero.spec.ts` | no added front-end queries or time beyond SPEC §8 | present |
| `a11y.spec.ts` | axe-core: no serious or critical violations on our screens | not yet |
| `upgrade.spec.ts` | upgrading from every released version keeps data and settings | not yet |

`frontend-zero.spec.ts` measures with the test-only mu-plugin `tests/e2e/fixtures/perf-mu-plugin.php` (QUALITY §5): the spec copies it into the tests site's `mu-plugins` and removes it afterwards. It records only requests that carry an `X-Perflog-Perf` header.

The specs land here as the screens and flows they test are built (ROADMAP *Now*). This folder is copied from the pilot into the shared template in factory PLAN Phase 6; until then, edit it here.

Run it with the rest of the e2e suite: `npx playwright test` (or only this folder: `npx playwright test tests/e2e/org`).
