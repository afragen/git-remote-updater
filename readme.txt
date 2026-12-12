# Git Remote Updater

Plugin Name:       Git Remote Updater
Plugin URI:        https://github.com/afragen/git-remote-updater
Author:            Andy Fragen
Author URI:        https://github.com/afragen
Donate link:       https://thefragens.com/github-updater-donate
License:           MIT
Stable tag:        master
Requires PHP:      8.0
Requires at least: 6.2
Tested up to:      trunk

## Description

Allows you to easily update Git Updater repositories in bulk via [REST API endpoint updating](https://github.com/afragen/git-updater/wiki/Remote-Management---RESTful-Endpoints).

The **Git Remote Updater** page allows updating via repository or site.

## Setup

Requires [Git Updater](https://github.com/afragen/git-updater) v12.0.0 or higher and an active license running on the sites you use with Git Remote Updater.

You can obtain the needed data from your `Git Updater > Remote Management` tab and then copy it into the `Settings > Add Site` form. You will only need to update data if your REST API key changes.

The site URL must use HTTPS, except for local development sites (`localhost`, `*.test`, `*.local`, `*.internal`, `*.home.arpa`, or private/loopback IP addresses), which may use HTTP. The REST API key is a bearer secret: it is stored in the database and sent as a query parameter on discovery requests to each configured site, so treat it like a password.

![Git Remote Updater Settings](https://github.com/afragen/git-updater/raw/develop/wiki-assets/screenshot-14.png)

Update feedback will show at the top of the page.

I recommend running Git Remote Updater from a local development environment installation of WordPress, though you can run it from any WordPress site.

## Usage

By using the `Site URL` and the `REST API key` you can add sites to the **Settings** page.

![Settings](./assets/screenshot-3.png)

Once you have site data added, the **Update** page will present options for you to update repositories.

You can update individual repositories across all the sites the repositories exist on.

![Update individual repos](./assets/screenshot-1.png)

Or you can update all the repositories on an individual site all at once.

![Update whole site](./assets/screenshot-2.png)

The update process attempts each webhook up to three times (filterable via `git_remote_updater_webhook_attempts`). Feedback is presented at the top of the page when the process has completed.

![Update Feedback](./assets/screenshot-4.png)

If there is a timeout error in the update process, Git Remote Updater retries up to the configured attempt limit before reporting the failure.

Other errors will not attempt to retry the update an will display the appropriate error.

Any site that is unreachable will not display any repository data in the **Actions** tab.

## Filters and Hooks

If you have specific repositories that you wish to exclude you can add them using the filter hook as follows.

```php
add_filter(
	'git_remote_updater_remove_site_data',
	function() {
		return [ 'caldera-forms', 'github-updater' ];
	}
);
```

If you wish to modify the transient timeout for repo data; return the number of seconds, as an integer, to the following filter. Default is 600 seconds. Less is better for testing.

```php
add_filter(
	'git_remote_updater_repo_transient_timeout',
	function() {
		return 5;
	}
);
```

PRs are welcome against the `develop` branch.

## Screenshots

1. Update by Repository
2. Update by Site
3. Settings
4. Feedback
