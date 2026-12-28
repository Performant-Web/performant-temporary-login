# Rollback: going back to an earlier version, and what the plugin leaves behind

Written for site owners and whoever runs the site. Every claim here was checked against the code on `main` (see the table at the end). Where the code does not do what the design says, this file says what it does and points to the issue.

## Going back to an earlier zip

Version 0.1.0 is the first release, so there is no earlier zip to go back to. To stop using it, use the steps below and do not install anything in its place.

For a later version, the steps are the same for any version of the plugin:

1. **Note the live links.** Users → Temporary Login lists them. Deactivating ends them all (below), so a live link you still need will stop working.
2. **Optional: back up the database** before any change. The tables and the option are listed below.
3. **Deactivate** the plugin under Plugins.
4. **Delete** the plugin.
5. **Upload** the earlier zip, **activate** it.

Activation creates the tables if they are missing, leaves existing tables alone, and schedules the hourly cleanup if it is not already scheduled. The database schema is the same for every 0.1.x release (`Lifecycle::DB_VERSION = '1'`, no migrations), so an earlier 0.1.x zip reads the same data. Any later schema change needs its own note in this file before it ships.

## What deactivating does

Deactivating the plugin:

- **Revokes every live link.** Each live link's sessions are destroyed, its role is removed, and its temporary user is deleted. Posts that user created are given to the link's creator, or to the lowest-ID administrator if the creator no longer exists. (`Lifecycle::deactivate()`, `Revoker::revoke_all()`, `UserRemover::remove()`.)
- **Stops the hourly cleanup.** The cron event `perftl_cleanup` is cleared. (`Lifecycle::deactivate()`.)
- **Keeps everything else:** both tables, the `perftl_db_version` option, every link row and log row, and the temporary user accounts that could not be removed (these are shown in Users → Temporary Login and in Site Health until removed).
- **Leaves two short-lived transients** that expire on their own: the refused-attempt counters (15 minutes) and the duplicate-submit guards (1 hour).

Access ends at deactivation. While the plugin is off, nothing enforces expiry, which is why deactivation revokes the links first.

## What uninstalling removes

Deleting the plugin runs `uninstall.php`, which calls `Lifecycle::uninstall()`. On a network, it runs once per site.

Removed:

- Both tables, `{prefix}perftl_links` and `{prefix}perftl_log`. The log holds each event's time, the link id, the creator id and the visitor address (`REMOTE_ADDR`), so deleting the table deletes those addresses.
- The `perftl_db_version` option.
- Every transient whose name starts with `perftl_`.
- The `perftl_cleanup` cron event.

- Any temporary user still present, and its `perftl_link_id` user meta. Their posts go to the lowest-ID administrator. If the site has no other administrator, that user is kept, and so is its meta, because we never delete content.
- The `perftl_keep_data` option.

**Keep data:** the log holds addresses (`REMOTE_ADDR`), so this keeps personal data on the site until you drop the table. Tick "Keep the log when the plugin is deleted" under the Links list first, and the `perftl_log` table is kept; everything else is still removed.

## What the plugin writes to the rest of the site

- **Temporary users** are created with a random login (`perftl-` followed by 12 letters and digits), a random password nobody sees, and no email address, or a reserved `.invalid` address if WordPress refuses an empty one. Each is removed when its link is revoked, or by the hourly cleanup after it expires.
- **Posts** a temporary user wrote are reassigned to the link's creator when the user is removed, so they are not deleted.
- **Nothing else.** The plugin does not create, edit or delete posts, pages, terms or other options. It sends nothing off the site.

## Checks behind this file

| Claim | Where it is in the code |
| --- | --- |
| Deactivation revokes every live link and removes its user | `src/Lifecycle/Lifecycle.php` `deactivate()`, `revoke_live_links()`; `src/Links/Revoker.php` `revoke_all()`; `src/Cleanup/UserRemover.php` `remove()` |
| Deactivation keeps tables, option, rows | `Lifecycle::deactivate()` does not drop or delete them |
| Deactivation clears the cron event | `Lifecycle::deactivate()` calls `wp_clear_scheduled_hook()` |
| Uninstall drops both tables, the option, `perftl_` transients and the cron event | `uninstall.php`; `Lifecycle::uninstall_site()` |
| Uninstall removes left-behind users and their meta; keep data keeps the log only | `Lifecycle::remove_left_behind_users()`; `Lifecycle\KeepData` |
| Temporary users get a random login, a random password and no email, or a `.invalid` one | `src/Links/LinkFactory.php` `insert_user()` |
| Posts reassigned on removal | `src/Cleanup/UserRemover.php` `delete()` and `heir()` |
| Log stores `REMOTE_ADDR` only | `src/Log/UseLog.php` `address()` |
| Schema version is the same for all 0.1.x (no migrations) | `Lifecycle::DB_VERSION`; SPEC §14 Upgrade |
