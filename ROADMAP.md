# Roadmap

**Now: v0.1, then v0.2.** v0.1 is the free scope in SPEC §6 (F1 to F8); v0.2 is SPEC §6's F9 to F20 and SPEC §12, from the **later** list and Mike's 2026-12-24 additions. v0.2 issues do not wait for a release (Mike, 2026-12-25). The planner fills this repo's queue with `ready` issues from SPEC.md (factory#344); the developer workflow takes the highest-priority, then oldest, pickable one every 30 minutes (factory DECISIONS rows 90 and 94).

## v0.1

Still to build for v0.1, in this order (SPEC §6, decided 2026-12-16): F7, export the current view as CSV or JSON; F8, the weekly summary email, off by default.

## v0.2

Build order, after the v0.1 milestones (each step stands alone, so a later step never blocks on an earlier one except where named):

1. **Shared groundwork:** new event types in `Recorder::TYPES` and the readme FAQ, as each feature needs them; `ValueMasker` and the `recorded_options` setting (F19's base).
2. **F19 Settings history:** the history view, then restore (needs the masker and the allow-list).
3. **F20 WooCommerce stock source.**
4. **F9 Taxonomies, F10 Menus and widgets, F11 Translation updates.**
5. **F13 Site Editor changes** (settle the `Listeners\Content` overlap first, SPEC §12 question 3), **F12 Privacy requests, F14 Site Health status changes, F15 Failed emails.**
6. **F16 Role and IP filters, similar events** (`Store::query()` arguments, then the screen, export, CLI).
7. **F18 REST API** (after F16, which gives it its filters).
8. **F17 Statistics** (last: reads every type above).

Open questions that block part of v0.2 are in SPEC §12; not written until answered: notes, other plugins' events. Decided against for now and listed for Mike in the PR: access-denied pages, core file integrity checks, the password-protected RSS feed.

**Next:** feedback from the first users, then the Pro candidates in SPEC §6 (in the Pro repo, once v0.1 ships).
