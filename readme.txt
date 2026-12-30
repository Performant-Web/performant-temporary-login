=== Performant Temporary Login ===
Contributors: performantweb
Tags: temporary login, login link, magic link, support access, users
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Give a support person a sign-in link for a set time, with a role, an expiry and a log. Revoke it at once. No password is shared.

== Description ==

Performant Temporary Login gives someone a sign-in link for a set time, with a role you choose, an expiry and a log. You can revoke the link at once. No password is shared.

Under Users → Temporary Login, create a sign-in link for a role you hold: name, role, expiry and one use or until expiry. Expiry is between 1 hour and 14 days. You can also choose a page on this site to open after sign-in, and a language for the temporary user from the languages installed here. The link is shown once, with a Copy button, and every link is listed with its state. Opening the link shows a confirm page; pressing Sign in uses the link and signs the temporary user in.

WP-CLI does the same with three commands: `wp performant-temporary-login create` (prints the link once), `list` and `revoke`. Run them with `--user=<an administrator>`. `create` also takes `--locale=` for the language.

**What you see as the owner.** Every live link on one screen, with who it is for, its role, expiry and uses. Revoke ends one link at once; Revoke all ends them all. The Log tab shows every create, sign-in, refusal, revoke and expiry, newest first. Site Health reports any temporary user that could not be removed.

**Security, in short.**

* Only a hash of the link is stored. The link is shown once and cannot be recovered; lose it and make another.
* The expiry is checked on every request, not only at sign-in. Deactivating the plugin ends every link.
* A role is never above the role of the person who made the link. Administrator needs a tick-box and is never preselected.
* A temporary user cannot manage users, make links, use application passwords or sign in with a password.

**What it does not protect against.**

* A compromised administrator account, which can make an Administrator link.
* A host that logs full URLs, including the one the temporary user opens.
* A link pasted into a public place before it is used.
* A temporary user with a role that can do harm, doing it. The log shows sign-ins and refusals, not every action.

**No data leaves your site. The plugin makes no outside requests.**

== Frequently Asked Questions ==

= Why does the link show a page with a button first? =

So a chat or email preview can't use up a one-time link.

= This link is not valid. =

The link is unknown, wrong or incomplete. Check that you copied all of it, or ask the person who sent it for a new one.

= This link has expired. =

The link passed its expiry time. Ask the person who sent it for a new one.

= This link was revoked. =

Someone ended the link on purpose. Ask the person who sent it for a new one.

= This link was already used. =

A one-use link has already been opened and signed in. Ask the person who sent it for a new one.

= This link can no longer be used. =

The person who made the link lost the capabilities of its role, or was deleted. Ask an administrator to make a new link.

= Too many attempts. Try again in a few minutes. =

Ten refused attempts came from one address within 15 minutes, so that address is blocked for a while. Wait a few minutes, then try again.

= This page has expired. Open the link again. =

The confirm page was open too long before pressing Sign in. Open the link again from the start.

= Tick the box to confirm a link with the Administrator role. =

A link for the Administrator role needs the tick-box on the creation screen. It is never ticked for you, so tick it on purpose.

= The redirect must be a path on this site, such as /wp-admin/. =

The page to open after sign-in must be a path on this site. Enter a path that starts with /, not a full address on another site.

= Choose a language from the Language list. =

The language chosen for the link is not installed on this site, or a value was typed by hand in WP-CLI. Pick a language from the Language list on the creation screen, or install the language under Settings → General first. In WP-CLI, use a locale code from `wp language core list --status=installed`.

= Can the temporary user see the dashboard in another language? =

Yes, in the admin screens. Install the language under Settings → General first, then choose it in the Language list when you make the link. The temporary user then sees the admin screens in that language, and so do REST requests that ask for the user's language with `_locale=user`. The front end of the site, including the toolbar shown there, stays in the site's language.

= Which language is the confirm page in? =

The site's language. Nobody is signed in yet when the link is opened, so the link's language starts only after Sign in.

= My two-factor plugin is skipped. =

Signing in with a temporary link skips any second sign-in step by design. A plugin that blocks the `perftl` action also blocks the link.

= Does it work with page caching? =

Yes. The link opens on `wp-login.php` with `no-store`, so a caching layer should not keep it.

= Multisite? =

Performant Temporary Login works per site. Activate it on each site instead of the whole network.

= How do I get help? =

Open Users → Temporary Login → Diagnostics, press Copy diagnostics and paste it into your support request.

== For developers ==

* `PERFTL_MAX_EXPIRY_DAYS` (in wp-config.php): a whole number from 1 to 13 that lowers the 14-day maximum. It never raises it.
* Filter `perftl_allowed_roles` ( $roles, $creator ): can only remove roles from the list offered. It cannot add one the creator does not hold.
* Filter `perftl_redirect_paths` ( $prefixes, $creator ): the path prefixes a redirect may start with. The default is `/`.
* Filter `perftl_remote_address` ( $address ): for a site behind a reverse proxy, return the real visitor address. It must return a valid IP address.
* Action `perftl_link_used` ( $link_id ): runs when a link is used. It gets the link's id, never the token.

== Changelog ==

= 0.1.0 =
* First release.
* Users → Temporary Login: create a sign-in link with a name, a role, an expiry (1 hour to 14 days) and one use or until it expires. The link is shown once, with a Copy button.
* Optionally, a page on this site to open after sign-in, and a language for the temporary user, chosen from the languages installed on the site.
* Opening a link shows a confirm page first, so a chat or email preview cannot use it up. Pressing Sign in uses the link and signs the temporary user in.
* If the browser is already signed in as someone else, the confirm page says so, and Sign in ends that session first.
* Every live link is listed with its state. Revoke one link, or all of them, at once; their temporary users are signed out and removed.
* A link past its expiry stops working on the next request, whatever page is opened. An hourly cleanup removes its temporary user. A user that could not be removed is shown in the list with the reason, and Site Health warns until it is gone.
* After 10 refused attempts from one address within 15 minutes, that address is blocked until the 15 minutes end.
* A temporary user, whatever their role, cannot add, edit, promote or delete users (their own profile included), make links, use application passwords, or sign in or reset with a password.
* Deactivating the plugin revokes every live link.
* Log tab: every create, sign-in, refusal, revoke, expiry and removal, newest first, 50 to a page. The log keeps a link's events for 30 days after its last event, and at most 5,000 rows, oldest deleted first.
* WP-CLI: `create`, `list` and `revoke`.
* Diagnostics tab and Site Health → Info: a plain-text block to paste into a support request. It holds no link, name, email or address.
* Privacy: Tools → Export Personal Data lists a creator's log rows; Erase Personal Data blanks their addresses and keeps the rows until retention ends them. Suggested privacy-policy text on Settings → Privacy.
* Per site only: network activation is refused.
