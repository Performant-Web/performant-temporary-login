# SPEC: Performant Temporary Login

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-temporary-login` (free on WordPress.org: yes, checked 2026-12-25; the plugin URL redirected to search, which is not proof; recheck before the repo is created) |
| Status | in review |
| Category | site-health-performance |
| Last updated | 2026-12-28 |
| Minimum versions | WordPress 6.8, PHP 8.0 (factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-temporary-login.md` |
| Prefix | `perftl_` (options, hooks, tables, user meta); namespace `Performant\TemporaryLogin`; REST none in v0.1; CLI `wp performant-temporary-login` |

## 1. One-liner

Give a support person a sign-in link for a set time, with a role, an expiry and a log. Revoke it at once. No password is shared.

## 2. The problem and who has it

A site owner or agency needs to let a developer, host or support person into the dashboard for a short time. Sharing a password leaves it live for good; creating a user by hand and remembering to delete it is a step people skip. They want a link that works for a named person, ends by itself, and shows who used it and when.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Site owner | Let one helper in for an afternoon without sharing a password | The link stops working on time; nothing is left behind |
| Agency or freelancer | Give a client's host or a colleague limited access | The role is what they chose and no higher; the log says who did what |
| Administrator on a managed site | See every open link and end one now | One screen lists every live link; revoke works immediately |

## 3. Evidence: the pains we fix

Review titles only (bodies were not read in the research; see §15).

| # | Pain (their words) | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | "Doesn't work on my staging site"; "Does not work" | [leader's 1★ reviews](https://wordpress.org/support/plugin/temporary-login-without-password/reviews/?filter=1), [Temporary Login's 1★](https://wordpress.org/support/plugin/temporary-login/reviews/?filter=1) | The link opens on `wp-login.php`, which caches and hosts already leave alone; the response is `no-store`; a refused link says why (expired, revoked, used, unknown) |
| P2 | "Beware Deleted My Registration Page its now a 404" | [leader's 1★ reviews](https://wordpress.org/support/plugin/temporary-login-without-password/reviews/?filter=1) | The plugin never creates, edits or deletes a post or page. The only content it touches is reassigning a deleted temporary user's own posts (§6, §14) |
| P3 | The case in §2: a shared password or a forgotten user | [leader's description](https://wordpress.org/plugins/temporary-login-without-password/) | Expiry is enforced on every request, not only at sign-in; the temporary user is removed after expiry, or the owner is told it was not (§8 F3) |

## 4. Competitors and our angle

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [Temporary Login Without Password](https://wordpress.org/plugins/temporary-login-without-password/) | 90,000+ | 2026-12-11 | 5.0 (1,565) | Free; custom redirect and language are free; logs listed as a feature | 4 low-star reviews, titles in §3 |
| [Temporary Login](https://wordpress.org/plugins/temporary-login/) | 30,000+ | 2026-12-07 | 4.2 (5) | Free | One 1★ of 5 ratings |
| [Login as User](https://wordpress.org/plugins/login-as-user/) | 30,000+ | 2026-12-07 | 4.8 (41) | Free | 2 low-star of 41 |
| [Smart Password Protect](https://wordpress.org/plugins/smart-password-protect/) | 200+ | 2026-12-21 | 3.7 (3) | Free | 1 low-star of 3 |

**Our angle in one sentence:** a small, free temporary sign-in link whose security is written down and testable: one-time by default, a role never above the creator's, expiry enforced on every request, and every live link on one screen.

**Parity with the closest competitor's free version.** Read from its wordpress.org page on 2026-12-25 (research); its free plugin code was not read.

| Their free version | Ours (v0.1 / later / not doing) | Where (§ or F-number) |
| --- | --- | --- |
| Temporary sign-in link with a role | v0.1 | F1, F2 |
| Expiry (set time) | v0.1 | F1, F3 |
| Custom redirect after sign-in | v0.1 (same-site path only) | F1 |
| Language for the temporary user | later | §7 |
| Activity logs (listed as a feature) | v0.1 | F5 |
| Revoke a link | v0.1 | F4 |
| Links beyond these (not read) | later, after §15.1 | §15 |
| Language for the temporary user, chosen when the link is made (continues the "later" row above) | **v0.2** | F8 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | Temporary Login |
| Tags (up to 5) | temporary login, login link, magic link, support access, users |
| Other phrases for the readme | passwordless login link, give support access, expiring login, share access without password |

How these were chosen: the plugin names found searching "temporary login" and "temporary login without password" on 2026-12-25 (research).

## 6. Must never

Each has a test in §12.

1. **Make a link for a role above the creator's.** A role is offered and accepted only when every capability it grants is one the creator holds. Checked when the link is made and again when it is used.
2. **Work after expiry or revoke,** on sign-in or on any later request of the session.
3. **Put the token in a log, in an email the site sends, in a stored option, in the admin screen after the creation page, or in any error message.** Only its hash is stored.
4. **Leave the temporary user behind without saying so.** If a user could not be removed, the screen and Site Health say so until it is.
5. **Let the temporary user make more access:** it cannot create, edit, promote or delete users, make links, use application passwords, reset a password or sign in with a password.
6. **Touch any post, page, term or option** other than reassigning the removed temporary user's own posts to the creator.
7. **Send anything off site.** No request leaves the site.
8. **Skip a log entry** for create, use, refuse, revoke, expire and removal.
9. **Offer Administrator without a tick-box confirmation,** or preselect it.
10. **Show or accept a link whose token is in a redirect URL, a notice or a referrer.**

## 7. Scope

All free.

| Capability | In v0.1 |
| --- | --- |
| Create a link: name, role, expiry (1 hour to 14 days; default 24 hours), uses (once by default, or until expiry), optional same-site redirect path | yes |
| Link shown once, copy button | yes |
| Confirm page before sign-in (so a chat preview cannot spend a one-time link) | yes |
| List of every link with state, creator, expiry, uses, last use | yes |
| Revoke one link, or all, at once | yes |
| Expiry enforced on every request; temporary user removed after expiry | yes |
| Log of each event, kept 30 days after a link ends, 5,000-row cap | yes |
| Rate limit on the sign-in endpoint | yes |
| WP-CLI: create, list, revoke | yes |
| Site Health test for a user left behind | yes |
| Privacy exporter, eraser and policy text | yes |

**v0.2 scope.** All free. Written from the lines above marked "later"; the row "Links beyond these" stays later until §15.1 is answered.

| Capability | In v0.2 |
| --- | --- |
| **v0.2** Language per link: an optional choice among the languages installed on this site, set as the temporary user's own language; "Site default" is the default; also `--locale=` in WP-CLI | yes |

**Not doing (v1), and why:** a language per link (later, small); sign-in by email or SMS (adds sending and secrets); roles the creator does not hold (never); multisite network activation (refused, §11); a link that creates a user with a chosen password; any AI feature.

## 8. User flows and acceptance criteria

1. **F1 Create a link:** Users → Temporary Login → name, role, expiry, uses → Create → the link is shown once.
   - [ ] Given an administrator, when they submit a name, a role they hold and 24 hours, then a user with a random login and a 64-character random password exists, a link row holds only a hash, and the page shows the link once with `Cache-Control: no-store`.
   - [ ] Given the page is reloaded, when it renders, then the token is gone and the list shows the link without it.
   - [ ] Given a role the creator does not fully hold, when submitted (also by a forged POST), then nothing is created and the error names the role.
   - [ ] Given Administrator, when the confirmation box is not ticked, then nothing is created; Administrator is never preselected.
   - [ ] Given an expiry under 1 hour or over 14 days, or a name that is empty, then nothing is created.
   - [ ] Given a redirect path to another site, when submitted, then it is refused (`wp_validate_redirect`).
   - [ ] Given a subscriber or an editor, when they open the screen or POST, then 403.
2. **F2 Open a link:** open the link → confirm page → press the button → signed in.
   - [ ] Given a live link, when it is opened (GET), then a confirm page shows the name and role, nothing is spent, and the response has `no-store`, `Referrer-Policy: no-referrer` and `X-Robots-Tag: noindex`.
   - [ ] Given the confirm page, when the button is pressed (POST with the nonce), then one use is spent atomically, the user is signed in, and the cookie expires no later than the link.
   - [ ] Given a one-use link used once, when it is opened again, then it is refused as "used" and logged.
   - [ ] Given the browser is signed in as another user (for example the administrator who made the link), when the confirm page is shown, then it says "You are signed in as {name}. Continuing signs you out of that account first."; when the button is pressed, then that session is destroyed, its cookie cleared, and the temporary user signed in. A refused or lost POST signs nobody out.
   - [ ] Given two simultaneous POSTs on a one-use link, then exactly one signs in.
   - [ ] Given a wrong secret for a real id, an unknown id, or a malformed token, then the same generic refusal, and the time taken does not depend on how much of the secret matched (`hash_equals`).
   - [ ] Given 10 refused attempts from one address in 15 minutes, when another arrives, then 429 until the window passes.
   - [ ] Given the creator was deleted or no longer holds the role's capabilities, when the link is used, then it is refused.
3. **F3 Expiry:** time passes → the session ends → the user is removed.
   - [ ] Given a signed-in temporary user, when the link's expiry passes, then the next request (admin, front end, REST, AJAX) is signed out and sessions are destroyed.
   - [ ] Given an expired link, when the hourly cleanup runs, then the user is removed with their posts reassigned to the creator, and the log says so.
   - [ ] Given removal fails, then the user has no role, the list shows "expired, user not removed" with the reason, and Site Health reports it until fixed.
4. **F4 Revoke:** Revoke on a row, or Revoke all.
   - [ ] Given a live link, when revoked, then its sessions are destroyed in the same request, the next request of that session is signed out, the user is removed, and the link row shows revoked.
   - [ ] Given a revoked link, when opened, then refused as "revoked".
5. **F5 Read the log:** the screen's Log tab.
   - [ ] Given any event in §6.8, then one row with time, event, link, and the address where one applies, and never the token.
   - [ ] Given rows past 30 days after a link ended, or past 5,000 rows, when cleanup runs, then they are deleted, oldest first.
6. **F6 Deactivate and uninstall:**
   - [ ] Given live links, when the plugin is deactivated, then every link is revoked, sessions destroyed and temporary users removed (§14).
   - [x] Given uninstall, then the leftover scan finds nothing of ours, including tables and cron events. (Built: tables, options, transients, cron event, and any temporary user left behind with its `perftl_link_id` meta (#98). Exceptions: a user is kept, meta included, when the site has no other administrator to take its posts; the log table is kept when "keep data" is ticked.)
7. **F7 WP-CLI:** `wp performant-temporary-login create|list|revoke`.
   - [ ] Given the same inputs as F1, then the same rules apply (the creator is `--user=`), and `create` prints the link once.

8. **F8 Language per link (v0.2):** the create form and `create --locale=`.
   - [ ] Given the create form, when it renders, then a Language field lists "Site default" (selected) and each language installed on the site, and nothing else; with no extra language installed it shows "Site default" only and says "Install a language under Settings → General to choose one."
   - [ ] Given an installed locale chosen, when the link is made, then the temporary user's `locale` is that value; given "Site default", then the user has no `locale` value and follows the site.
   - [ ] Given a locale that is not installed, malformed or empty-looking (also by a forged POST or `--locale=`), when submitted, then nothing is created and the error names the field; the value is never used in a path or query unescaped.
   - [ ] Given a link with a language, when the temporary user is removed (F3, F4, F6), then the value goes with the user; no option, table column or schema change exists for it (`Lifecycle::DB_VERSION` stays `'1'`).
   - [ ] Given a subscriber or an editor, then 403 as in F1; the language field adds no new capability.
   - [ ] Given the filter `perftl_allowed_roles` or the role rule (§6.1), then language has no effect on them.

## 9. Design

**Components** (one job each):

1. `Bootstrap`: constants, requirement check, refuses network activation (CORE C1).
2. `Lifecycle`: tables, cron, deactivation and uninstall registry (C12).
3. `TokenService`: makes `<id>.<secret>`, hashes, compares.
4. `RoleGuard`: the capability-subset rule.
5. `LinkRepository`: link rows; the atomic use update.
6. `LinkFactory`: makes the user and the link.
7. `LoginEndpoint`: GET confirm page and POST redeem on `login_form_perftl`.
8. `SessionEnforcer`: expiry and revoke on every request; cookie lifetime.
9. `AccessLimiter`: removes user-admin capabilities, application passwords, password sign-in and reset for temporary users.
10. `Revoker`: revoke one or all.
11. `ExpiryCleaner`: hourly cron; removes users; retention.
12. `UseLog`: log table and writer (C6).
13. `RateLimiter`: failed-attempt counter per address.
14. `AdminScreen`: list, create form, log tab, diagnostics tab (C3).
15. `Cli`: the three commands.
16. `HealthTest`: Site Health test for a left-behind user.
17. `Privacy`: exporter, eraser, policy text (C13).
18. `OtherSession`: the browser's other signed-in user; ends that session before a link signs in (F2, §13).
19. `Admin\Diagnostics`: the plain-text support block on the Diagnostics tab and in Site Health → Info; built only there; holds no token, hash, name, email, address or redirect path (C8).
20. **v0.2** `LocaleChoice`: lists the installed languages (`get_available_languages()`), validates a chosen locale against that list, and returns the value `LinkFactory` stores as the temporary user's `locale`. No query, no write of its own.

Supporting classes in `src/` that have no job of their own in the list above (added as the code grew, 2026-12-28): `Link` and `CreateRequest` (value objects), `Schema` (table names and `CREATE TABLE`), `UserRemover` (the removal used by 10, 11 and 14), `Admin\CreateHandler` and `Admin\RevokeHandler` (admin-post handlers behind 14), `Admin\LinksTable` and `Admin\LogTable` (list tables behind 14), `Lifecycle\KeepData` (the keep-data option and tick box, §14), `Plugin` (boot), `Requirements` and `Autoloader` (bootstrap).

**Data:**

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Links: id, user id, creator id, role, token hash (64 hex), created, expires (UTC unix), uses allowed, uses made, last use, redirect path, state (`active`, `used`, `expired`, `revoked`), removal note | table `{prefix}perftl_links`, index on user id, state, expires | none | yes |
| Log: id, time, event, link id, creator id, address (`REMOTE_ADDR` only) | table `{prefix}perftl_log`, index on time, link id | none | yes, unless "keep data" is ticked: then the log table stays, with its addresses, until the site owner drops it |
| Keep data | option `perftl_keep_data` (`'1'` when ticked), autoload off | off (option absent) | yes |
| Temporary user marker | user meta `perftl_link_id` | — | yes: users are removed on revoke, expiry cleanup, deactivation and uninstall, and the meta goes with the user; the one exception is a user kept at uninstall because the site has no other administrator, whose meta stays with it |
| Failed-attempt counters | transients, 15 minutes | — | yes |
| Schema version | option `perftl_db_version`, autoload off | — | yes |

Columns (v0.1, `Lifecycle::DB_VERSION = '1'`): links `id`, `user_id`, `creator_id` (BIGINT UNSIGNED), `role` (VARCHAR 100), `token_hash` (CHAR 64), `created_at`, `expires_at`, `last_used_at` (BIGINT UNSIGNED, UTC unix; `last_used_at` 0 = never), `uses_allowed` (INT UNSIGNED; 1 = once, 0 = until expiry), `uses_made` (INT UNSIGNED), `redirect_path` (VARCHAR 255), `state` (VARCHAR 10), `removal_note` (VARCHAR 255); keys `user_id`, `state_expires` (`state`, `expires_at`). Log `id`, `logged_at` (BIGINT UNSIGNED), `event` (VARCHAR 20), `link_id`, `creator_id` (BIGINT UNSIGNED), `address` (VARCHAR 45); keys `logged_at`, `link_id`. The version is written only after both tables are verified present.

No settings page; the only setting is the "keep data" tick box under the Links list (§14). Limits (14 days, 30 days, 5,000 rows) are constants; a constant may lower a limit, never raise it. `PERFTL_MAX_EXPIRY_DAYS` (integer 1 to 13) lowers the 14-day expiry maximum; any other value is ignored.

**Token:** 32 bytes from `random_bytes`, base64url (43 characters), as `<link id>.<secret>`. Only `hash('sha256', secret)` is stored: the secret already has 256 bits of entropy, so a slow hash adds nothing. The row is found by id and compared with `hash_equals`.

**Hooks and REST:** no REST routes. Sign-in is `wp-login.php?action=perftl&t=<token>`. Admin POSTs use `admin-post.php` with a nonce and capability check. Filters for developers: `perftl_allowed_roles` (can only remove roles), `perftl_redirect_paths` (`apply_filters( 'perftl_redirect_paths', [ '/' ], $creator )`: a list of allowed path prefixes, default any path on this site; a link's redirect path must start with one). Filter `perftl_remote_address` (`apply_filters( 'perftl_remote_address', $address )`): the address the rate limit counts, for a site behind a reverse proxy; the result must be a valid IP address. Any other result becomes `''`, so every such visitor shares one counter (as built; `RateLimiter::address()`). Action `perftl_link_used` carries the link id, never the token.

**Admin UI:** one submenu under Users, "Temporary Login": list table (empty, loading, error states), a create form, a Log tab. Assets load only there.

**Component → flows map:**

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Token/*`, `src/Roles/RoleGuard` | F1, F2 | administrator, editor (refused) |
| `src/Links/*` | F1, F2, F4 | administrator |
| `src/Login/LoginEndpoint` | F2 | logged out, administrator |
| `src/Session/SessionEnforcer`, `AccessLimiter` | F2, F3, F4 | temporary user, administrator |
| `src/Cleanup/*`, `src/Lifecycle/*` | F3, F6 | administrator |
| `src/Log/*`, `src/Privacy/*` | F5 | administrator |
| `src/Admin/*`, `src/Cli/*`, `src/Health/*` | F1, F4, F5, F7 | administrator, editor (refused) |
| **v0.2** `src/Locale/LocaleChoice` | F1, F7, F8 | administrator, editor (refused) |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page (active vs inactive) | +0 queries and 0 bytes for visitors who are signed out; ≤ +1 query for a signed-in user who is not temporary; time recorded, judged nightly | QUALITY.md §5 |
| A temporary user's request | ≤ +2 queries (marker, link row) | a test on that request |
| Sign-in POST | ≤ 12 queries | a test on that request |
| Our admin screen | ≤ 12 queries, ≤ 400 ms on a fixture of 1,000 links and 5,000 log rows | nightly large fixture |
| **v0.2** Create form with the language list | no extra query; the installed-language list is read from disk once per screen load, ≤ 5 ms with 20 languages; the screen's ≤ 12 queries still hold | a test on the create screen |
| Background work | hourly cleanup handles ≤ 50 links per run, ≤ 20 s; the rest wait for the next run | a test with 120 expired links |

## 11. Compatibility

- Versions: `research/PRODUCTION_PROFILE.md` floors and matrix.
- Runs alongside: caching plugins (the endpoint sends `no-store` and is on `wp-login.php`), login-page changers and two-factor plugins (a link sign-in skips a second factor by design; the confirm page says so, and a plugin that blocks the `perftl` action blocks the link), security plugins that limit `wp-login.php`.
- Multisite: per-site activation only. Network activation is refused with a message. Link creation needs `create_users` and `promote_users`, so on multisite only those who hold them can make links.
- Block editor, classic editor, shortcodes, widgets: not involved.
- WooCommerce: not involved.

## 12. Tests that prove it

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| §6.1 | PHPUnit `RoleGuardTest` | Editor cannot make Editor+, Shop-manager link; every role is checked against subset, including a custom role with one extra capability, at creation and at use |
| §6.2, F3 | PHPUnit `SessionEnforcerTest`, e2e `expiry.spec` | Admin, front, REST and AJAX requests after expiry or revoke are signed out |
| §6.3 | PHPUnit `NoTokenLeakTest` | Token absent from the log table, options, mail captured by the outbound logger, admin HTML after creation and error messages |
| F2 | PHPUnit `TokenServiceTest`, `RedeemRaceTest` | wrong secret, unknown id, malformed, reused, expired, revoked, and two parallel uses all behave as in §8 |
| §6.4, F3 | PHPUnit `CleanerTest` | removal failure leaves a role-less user, a visible note and a failing Site Health test |
| §6.5 | PHPUnit `AccessLimiterTest` | temporary user cannot do any user, link or application-password action |
| §6.6, P2 | PHPUnit `NoContentWritesTest` | post and term checksums unchanged except the reassigned posts |
| §6.7 | outbound-request logger | zero requests in every flow |
| §6.9, F1 | PHPUnit `AdminPostTest`, e2e `create.spec` | Administrator needs the tick; forged and subscriber POSTs fail |
| F2, P1 | e2e `signin.spec` | GET does not spend a link; POST does; headers present |
| F2 | PHPUnit `RateLimiterTest` | the 11th refusal in 15 minutes is a 429 |
| F5 | PHPUnit `LogRetentionTest` | rows older than 30 days after link end and rows over the cap are deleted |
| F6 | PHPUnit `LifecycleTest`, leftover scan | as §8 F6 |
| §10 | budget test | queries as §10 |
| **v0.2** F8 | PHPUnit `LocaleChoiceTest` | only installed locales accepted; "Site default" stores nothing; malformed and uninstalled values refused at the form, forged POST and CLI |
| **v0.2** F8, §6.6 | PHPUnit `NoContentWritesTest` (extended) | a link with a language changes no option, term or post, and no column |
| **v0.2** F8 | e2e `create.spec` (extended) | the Language field shows "Site default"; choosing an installed language makes the link and the user's language is that one |

Edge cases to test: a creator demoted after making a link; a link made for a role later edited to gain a capability; clock change; a name with markup; a very long name; a user whose posts are reassigned and the creator is deleted; cron disabled (`DISABLE_WP_CRON`); an object cache; a reverse proxy (address is `REMOTE_ADDR` unless a filter says otherwise); empty email on a multisite install.

## 13. Privacy, security and outside connections

### Security review (read this before approving)

**What the link is.** A password in a URL. Whoever holds the link can sign in as the temporary user until it is used (one-use links) or until it expires. The design limits what that can do.

**The token.**
- 256 bits from `random_bytes`, never from `rand`, `uniqid` or time.
- Shown once, on the creation response (`no-store`). Not recoverable: lose it, revoke and make another.
- Stored only as a SHA-256 hash. The row is read by id and compared with `hash_equals`. A leaked database gives no way into the site.
- Never written to our log, to mail, to options or to a redirect URL. A web server's own access log may record the link's URL when the link is opened; that is outside the plugin, and it is why links are one-use by default and short-lived.
- The first request (GET) only shows a confirm page; the token moves to a POST body with a nonce, so a chat or email preview cannot spend the link and the token is not in the redirect after sign-in.
- `Referrer-Policy: no-referrer`, `Cache-Control: no-store` and `noindex` on both responses.
- Refusals are generic ("This link is not valid") for unknown, wrong and malformed tokens, so the screen does not reveal which ids exist. Expired, revoked and used links say which, because the token already proved possession.
- Failed attempts: 10 per address per 15 minutes, then 429. This is a second line of defence only; a 256-bit secret cannot be guessed.

**Single account.** Each link makes its own user (random login, random 64-character password nobody sees, no email). The user can sign in only through that link. Password sign-in, password reset and application passwords are blocked for it.

**Someone already signed in.** If the browser is signed in as another user, the confirm page says so and pressing Sign in ends that session first (destroyed on the server and its cookie cleared), so the earlier session cannot be picked up again from this browser. Core's own sign-in would only replace the cookie.

**Expiry on every request.** Not only at sign-in. On every request that has a temporary user, the link row is read; if it is expired, revoked or missing, the user is signed out and their sessions destroyed, before anything else runs. The cookie lifetime is also capped to the expiry. An hourly cleanup then removes the user; the check does not depend on the cleanup running (cron disabled does not extend access).

**Role cap.** A role is allowed only if every capability it grants is held by the creator, checked at creation and again at use. Administrator needs a tick-box and is never preselected. The temporary user can never manage users or links, whatever its role.

**What a leaked link allows.** One-use link, not yet used: one sign-in as that role, until expiry, by whoever opens it first. Already used: nothing (refused, logged). Multi-use link: sign-ins until expiry or revoke. An Administrator link allows everything an administrator can do; that is the owner's choice and the screen says so. Leaked after expiry or revoke: nothing.

**How the owner sees and ends every live link.** The Users → Temporary Login screen lists each live link with who it is for, role, creator, expiry, uses and last use. "Revoke" ends one at once; "Revoke all" ends all. WP-CLI does the same. The Log tab shows each use with its time and address. Deactivating the plugin ends all of them (§14). Site Health reports any temporary user left behind.

**What this does not defend against.** A compromised administrator account (it can make an Administrator link); a host that logs full URLs; a link pasted into a public place before it is used; a temporary user with a role that can do harm, doing it (the log shows sign-ins, not every action).

### Outside connections and personal data

- External requests: none. Nothing is sent from the site.
- Personal data stored: the temporary user has a display name the creator typed and no email; the log holds the address (`REMOTE_ADDR`) of whoever created, used or revoked a link, kept 30 days after the link ends, never sent anywhere. If the site owner ticks "keep data", the log table stays after the plugin is deleted, with no retention job to trim it; it is still never sent anywhere. Exporter and eraser are registered for the creator's user (rows whose `creator_id` is the email's user): the exporter lists each row's time, event, link and address; the eraser blanks the address and keeps the rows, which go by retention (provisional, #35); the address of a helper with no account on the site cannot be matched to a request, and retention is the control. The policy text says so.
- Capability, nonce, sanitisation and escaping: creation and revoke need `create_users` and `promote_users` plus a nonce; all output escaped late; the redirect path goes through `wp_validate_redirect` and must be on this site; SQL only through `$wpdb->prepare()`; the single-use update is one `UPDATE ... WHERE uses < allowed AND state = 'active' AND expires > now` checked by rows affected.

## 14. Install, upgrade, deactivate, uninstall

- **Install:** creates the two tables and the hourly event, and verifies them; a failure shows on our screen, never as a fatal.
- **Upgrade:** versioned, idempotent migrations (STANDARDS §5.2). v0.1 has none.
- **Deactivate** (as built, `Lifecycle::deactivate()`): revokes every live link, destroys their sessions, removes their role and then the temporary users (posts reassigned to the creator, or to the lowest-ID administrator), and stops the cron event. Without the plugin nothing would enforce expiry, so no temporary account is left live. Links, the log, the tables and the schema option are kept. If a user cannot be removed, it is left with no role and a note on its link row; the Links list and Site Health show it until it is removed. The hourly cleanup tries again once the plugin is active again.
- **Uninstall** (`uninstall.php` → `Lifecycle::uninstall()`, per site on a network): removes any temporary user still present (posts go to the lowest-ID administrator; if there is none, the user is kept, since we never delete content) and its `perftl_link_id` meta, drops both tables, deletes the `perftl_db_version` and `perftl_keep_data` options and the `perftl_` transients, and clears the hourly event. If "Keep the log when the plugin is deleted" is ticked (tick box under the Links list, option `perftl_keep_data`), the log table is kept and everything else is removed.  `Lifecycle\KeepData` holds the option and the tick box. The tick box sits under the Links list, in its own small form with a Save button, because there is no settings page; the placement was the developer's choice (#98) and is awaiting Mike's decision. The log holds addresses (§13), so keeping it is a choice the site owner makes with the tick box; it is off by default and the label says what it keeps.

## 15. Open questions

1. What the closest competitor's free version does beyond §4 (its code and recent changelog were not read). Resolves: the planner, before the parity table is final.
2. Whether an empty email works for `wp_insert_user` on multisite and with common user-management plugins; the fallback is a reserved `.invalid` address. Resolves: the developer.
3. Whether managed hosts block `wp-login.php?action=perftl`. Resolves: the developer, with a test on the dogfood sites.
4. Reassigning posts when the creator has since been deleted: assign to the lowest-ID administrator. Resolves: the developer, with the test in §12.
5. Review bodies behind the titles in §3. Resolves: the developer, before the readme FAQ is written.
6. **v0.2** Where core applies a user's `locale` for a user who is signed in only through a link (the admin screens, the front end, the toolbar). Partly answered 2026-12-28 by reading WordPress 7.2's `determine_locale()`: the user's locale applies in the admin (`is_admin()`) and to JSON requests that pass `_locale=user`; the front end keeps the site's language. The readme says only that. Still open: a check of the toolbar and of a live sign-in on the dogfood sites, which the code reading does not cover. Resolves: the developer.
7. **v0.2** The confirm page (F2) is shown before sign-in, so it stays in the site's language; showing it in the link's language needs a read of the user's meta on a logged-out request. Resolves: Mike (see the PR's "Decisions for Mike").

## 16. Sources

- Installs, ratings, dates: https://api.wordpress.org/plugins/info/1.2/ (searches "temporary login", "temporary login without password"), 2026-12-25.
- Reviews: https://wordpress.org/support/plugin/temporary-login-without-password/reviews/?filter=1 and `filter=2`, https://wordpress.org/support/plugin/temporary-login/reviews/?filter=1, 2026-12-25.
- Leader's description: https://wordpress.org/plugins/temporary-login-without-password/, 2026-12-25.
