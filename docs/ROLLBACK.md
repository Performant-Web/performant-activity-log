# Rolling back Performant Activity Log

This note is for site owners and support who need to undo an update or remove the plugin. It lists what the plugin leaves in the database at each step. The list is the one in `src/Lifecycle.php`, which `tests/phpunit/UninstallTest.php` checks.

## Before you change anything

- **Keep the zip of the version you run.** Save the current release's zip before you update, so you can install it again. Version 0.1.0 is the first release, so there is no earlier zip to go back to. For 0.1.0, rolling back means removing the plugin or restoring a site backup.
- **Take a backup of the database and the files.** It is the only full undo for the site's data.
- **Export the log if you want to keep it.** Tools → Activity Log → Log: with no filters, press "Export CSV" or "Export JSON". The export holds every event in the log, newest first, with times in UTC.

## What the plugin leaves in the database

| What | Where | Removed when |
| --- | --- | --- |
| The events table | `{prefix}perflog_events` (one table for the whole network on multisite) | Deleting the plugin, unless "Keep the activity log when the plugin is deleted" is ticked |
| Settings | option `perflog_settings` | Deleting the plugin, unless the log is kept |
| Schema version | option `perflog_db_version` | Deleting the plugin, unless the log is kept |
| Clean-up status | option `perflog_prune_status` | Deleting the plugin |
| Last failed write | option `perflog_write_error` | Deleting the plugin, or Dismiss on the Log tab |
| Last weekly summary attempt | option `perflog_summary_last` | Deleting the plugin |
| Daily clean-up | WP-Cron event `perflog_prune` | Deactivating, and deleting the plugin |
| Weekly summary | WP-Cron event `perflog_weekly_summary` | Deactivating, and deleting the plugin |

On multisite the options are network options, and the cron events are on every site. The registry is the full list of what the plugin creates. It has no user meta, and the plugin makes no outside connections (SPEC §10).

## What deactivating does

Deactivating the plugin:

- stops recording events, because the plugin's hooks only run while it is active;
- clears the two cron events, so the daily clean-up and the weekly summary stop;
- **deletes nothing**: the table, its events and the options all stay.

Activating it again creates the table if it is missing, schedules the daily clean-up, and schedules the weekly summary if it is switched on.

## What deleting does

Deleting the plugin from the Plugins screen runs its uninstall step.

- **Keep the log unticked (the default):** the table, its events, the options and both cron events are removed. This cannot be undone.
- **Keep the log ticked** (Tools → Activity Log → Settings, before you delete): the table, its events, `perflog_settings` and `perflog_db_version` stay. The other options and both cron events are removed. Installing the plugin again shows the same log with the same settings.

## Going back to an earlier zip

1. Export the log if you want a copy (see above).
2. Tick "Keep the activity log when the plugin is deleted" and save.
3. Deactivate the plugin, then delete it.
4. Upload the earlier zip, install it and activate it.

**Caution:** an earlier version checks the stored schema version (`perflog_db_version`) on its first admin request. If the two differ, it runs its own table setup on the existing table. Earlier versions have not been checked against the current table in this repository. Try the rollback on a copy of the site first.

If the update broke the site, restoring the backup taken before the update is the safest route.

## Removing the plugin for good

Delete the plugin with "Keep the activity log" unticked. Everything in the table above is removed, and the log cannot be recovered except from a backup or an export taken earlier.

## Related

- `uninstall.php` and `src/Lifecycle.php`: the uninstall step and the list of what it removes.
- `SPEC.md` §10: the privacy and uninstall rules.
- `readme.txt`, "What happens when I delete the plugin?": the same rules for site owners.
