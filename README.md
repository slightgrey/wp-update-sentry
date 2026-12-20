# WP Update Sentry

The WordPress plugin for the [WP Update Sentry](https://wpupdatesentry.app) desktop app. The app copies a site to a local clone, tests plugin, theme and core updates there, and then brings what passed to the live site, with a way back. This plugin is the live site's side of it.

## Install

1. Download `updatesentry-companion-<version>.zip` from the [newest release](https://github.com/slightgrey/wp-update-sentry/releases/latest).
2. In wp-admin, go to Plugins → Add New → Upload Plugin, choose the zip and activate it.
3. Go to Settings → UpdateSentry, copy the pairing code, and paste it in the app.

Take the zip of the release, not "Source code" or "Download ZIP": the folder has to be named `updatesentry-companion`.

## Updates

New versions show up on the Plugins page in wp-admin, from version 0.6.0 on. Older versions need the zip once more: upload it and choose "Replace current with uploaded".

## Requirements

WordPress 6.0 and PHP 7.4, or newer.

## Security

Every request from the app is signed with a secret that only the site and the paired app have. The activity log on the settings page shows what the app did. Please report a security problem privately, through "Report a vulnerability" on the Security tab.

## License

GPL-2.0-or-later. What changed in each version is in [readme.txt](readme.txt).
