=== WP Update Sentry ===
Tags: updates, staging, testing, rollback
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.8.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connects this site to the WP Update Sentry desktop app, which tests updates on a local clone before they go live.

== Description ==

WP Update Sentry is a desktop app that copies a WordPress site to a local clone, applies pending plugin, theme and core updates there, checks the pages for visual and PHP errors, and then deploys the tested updates to the live site with a rollback path. It can also deploy files of themes and plugins that you edited on your computer, and single pages, posts, Elementor templates and Thrive Architect popups and symbols that you made or changed in the clone.

This plugin is the live-site side of that app. It lets the paired app read the site's status and pending updates, export the database and files for the clone, and apply, back up and roll back updates, changed theme and plugin files, and pages.

All requests from the app are signed with a secret that is shared only between this site and the paired app.

== Installation ==

1. Upload the plugin and activate it.
2. Go to Settings → UpdateSentry and copy the pairing code.
3. Add the site in the WP Update Sentry app and paste the code.

From then on, new versions show up on the Plugins page. WordPress asks GitHub for them when it looks for plugin updates; nothing about your site is sent besides what WordPress puts into every request (its version and the site's address).

== Frequently Asked Questions ==

= My security plugin limits the REST API to logged-in users. Will the app still work? =

Yes. When another plugin answers a request to this plugin's own routes with "log in first" (HTTP 401), the plugin lifts that answer, but only for requests that carry a valid signature from the paired app, and for pairing while you have a pairing code open. Every other REST route stays blocked, and a deliberate block (HTTP 403, for example an IP or country block) is always respected. Each security plugin that needed this is recorded once in the activity log on the settings page.

To keep your security plugin's rule for this plugin too, add this to a small plugin or your theme's functions.php:

`add_filter( 'updatesentry_companion_override_rest_auth_errors', '__return_false' );`

The app will then not be able to reach the site while that rule is on.

== Changelog ==

= 0.8.5 =
* One-click login: "Skip two-factor" in the settings. When it is on, opening wp-admin from the app doesn't ask for a 2FA code. It is off until an administrator turns it on; logins with a password still ask.

= 0.8.4 =
* WP Engine: deploys and plugin updates from the app can write files. WP Engine lets only requests with its login cookie create PHP files; the plugin gives that cookie to the app, which keeps it only while it works. Needs the app from the same day.

= 0.8.3 =
* Deploys: when the site can't write to wp-content, the message says which file failed and why, and whether test files can be written there. Some hosts allow folders there but not files.

= 0.8.2 =
* Pages: opening a page no longer counts as an edit on sites with Spectra. Its caches don't count, and a deployed page gets new ones. Clones of such sites have to be refreshed once.

= 0.8.1 =
* Security: the key that the app signs its requests with is stored encrypted, so a stolen copy of the database can't be used to reach the site. If the security keys in wp-config.php are changed, the app has to pair again.
* Security: only users who may install plugins and edit users can connect the app or set up one-click login; in a network, only network administrators.
* Security: caching plugins are told not to keep any answer to the app.
* Security: requests with data that their signature doesn't cover are refused, and backup copies of wp-config.php are never sent to the app.
* Settings page: simpler words. Recent activity is kept for 45 days instead of 180.

= 0.8.0 =
* Saves pages made with Thrive Architect, with their popups, headers, footers, symbols and form settings.

= 0.7.1 =
* Settings page: the activity log says in one line what took many requests, such as a database export.
* Settings page: the clone session is part of the Security card.

= 0.7.0 =
* The app can update this plugin to its newest release. A version that can't be installed is taken back.
* The app and computer names on the settings page come from the label that the site has in the app.

= 0.6.0 =
* New versions of this plugin show up in wp-admin, like those of other plugins. They come from its releases on GitHub.
* The plugin is called WP Update Sentry now.
* Settings page: clearer names for deploys in the activity log.

= 0.5.0 =
* Private preview links: people without a login can look at the drafts of a deploy, for 14 days at most.
* The app can open wp-admin without a password, once an administrator turns that on and chooses the user.

= 0.4.0 =
* Saves Elementor templates, such as headers, footers and popups, with their display conditions, and makes the menus they need.

= 0.3.0 =
* Saves single pages and posts from the app with their images, with a backup and a rollback.

= 0.2.0 =
* Installs single files of themes, plugins and must-use plugins from the app, with a backup and a rollback.
* The watchdog reports the PHP error that made it put something back.

= 0.1.0 =
* Initial scaffold.
