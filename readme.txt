=== Performant Temporary Login ===
Tags: temporary login, login link, magic link, support access, users
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Give a support person a sign-in link for a set time, with a role, an expiry and a log. Revoke it at once. No password is shared.

== Description ==

Performant Temporary Login is in development and not yet released.

Under Users → Temporary Login, create a sign-in link for a role you hold: name, role, expiry and one use or until expiry. The link is shown once, with a Copy button, and every link is listed with its state.

WP-CLI does the same with three commands: `wp performant-temporary-login create` (prints the link once), `list` and `revoke`. Run them with `--user=<an administrator>`.

== Frequently Asked Questions ==

= Why does the link show a page with a button first? =

So a chat or email preview can't use up a one-time link.

= How do I get help? =

Open Users → Temporary Login → Diagnostics, press Copy diagnostics and paste it into your support request.

== Changelog ==

= 0.1.0 =
* In development.
* Every hour, links past their expiry end and their temporary users are removed; a user that could not be removed is shown in the list with the reason.
* Diagnostics tab and Site Health → Info section: a plain-text block to paste into a support request, with nothing personal in it.
* Site Health warns while a temporary user could not be removed.
* Users → Temporary Login: create a link, see it once, list all links.
* Log tab: every create, sign-in, refusal, revoke, expiry and removal, newest first, 50 to a page.
* Opening a link shows a confirm page; pressing Sign in uses the link and signs the temporary user in.
* If the browser is already signed in as someone else, the confirm page says so and Sign in ends that session first.
* A temporary user, whatever their role, cannot add, edit, promote or delete users (their own profile included), make links, use application passwords, or sign in or reset with a password.
* Revoke one link, or all of them, from the list; the temporary users are signed out and removed at once.
* The log keeps each link's events for 30 days after the link ends, and at most 5,000 rows, oldest deleted first.
* Privacy: Tools → Export Personal Data lists a creator's log rows; Erase Personal Data blanks their addresses and keeps the rows until retention ends them. Suggested privacy-policy text on Settings → Privacy.
