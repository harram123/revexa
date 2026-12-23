# Team CRM production release

This release includes the application source, compiled Vite assets and production-only PHP dependencies. The deployment does not require npm on the server. Composer is only needed to reinstall or update the bundled dependencies. The ZIP contains no active `.env`, databases, storage contents, caches or users.

## cPanel or equivalent hosting

Use PHP 8.2 or newer for both the website and terminal. Enable the Laravel extensions and PDO MySQL. Make `storage/` and `bootstrap/cache/` writable by the PHP account. Point the domain's document root to the new release's `public/` directory. Issue a valid TLS certificate and enable HTTPS.

This release includes the application's Apache rewrite rules as `PUBLIC-HTACCESS.txt`. For a fresh Apache or LiteSpeed site without existing rewrite rules, copy that file to `public/.htaccess`. Preserve an existing `.htaccess` and verify the domain rewrites dynamic requests to `public/index.php`.

## Choose the installation path

### New CRM with an empty database

1. Extract the ZIP into a new folder outside any existing website's document root. Create an empty MySQL/MariaDB database and a dedicated user in the hosting panel.
2. Create a new private `.env` from `PRODUCTION-ENV.example`. Set the real domain and DB credentials, and configure authorized SMTP and the host's scanner. Keep this file in the project root outside `public/`.
3. Run the following from the project folder, using the hosting account's PHP binary if it differs from `php`.

```sh
php artisan key:generate
php artisan migrate --force
php artisan crm:create-admin
php artisan optimize
```

### Move the existing local Team CRM data or update an existing live CRM

1. Back up the current database, private storage, and project configuration. Use a separate release folder. For a move from the PC, import the database into a new database on the host and securely copy the corresponding private data, including `storage/app/private`. Set the target connection in the release's private environment. Preserve the matching original `APP_KEY` so encrypted data remains readable.
2. For an existing live CRM, retain the current environment and persistent storage. Stage the new code and vendor folder, compare local customizations and preserve existing web server rules. Review migration status. Take a fresh backup and apply only reviewed pending migrations before switching the document root to the staged release. Keep the previous release and assets during the rollback window. An already up-to-date Team CRM schema has no new migrations in this release.
3. Run `php artisan optimize` in the staged release after configuring it. Existing users and permissions come from the retained database. Keep the current `APP_KEY`, and leave demo seeders unused.

## Verify on the actual production host

- In cPanel Cron Jobs, run the scheduler every minute. Replace both paths with the host's actual absolute paths.

  ```cron
  * * * * * /absolute/path/to/php /absolute/path/to/team-crm/artisan schedule:run >> /absolute/path/to/team-crm/storage/logs/schedule.log 2>&1
  ```

- Confirm `/up` and login over HTTPS, and check secure cookies. Confirm the private storage folder is outside the web root and the configured ClamAV scanner passes `php artisan crm:upload-scanner-check`.
- After the scheduler has had time to run, use `php artisan crm:release-check`. Verify fresh checkout and reconciliation heartbeats, access to the verified HTTPS clock, and invitation/password-reset delivery through the configured mail provider.
- Leave `BROADCAST_CONNECTION=null` for standard synchronization unless Reverb and its WSS endpoint are already configured and verified. Calls are disabled in the sample configuration.
- Rollback for a code-only cutover is to restore the previous document root and previous code/vendor/assets together. Keep backups for a database move or any separately reviewed migration. Avoid database resets or destructive rollback commands.

## Validation

The dependency update was tested on PHP 8.4 with a separate SQLite database. The production Composer audit reported zero known advisories for the included lock, and npm audit reported zero known advisories for the frontend lock. 114 PHP tests and 14 Chromium desktop routes plus 10 mobile pages passed. PHP 8.2.12 was checked for dependency resolution. Host-specific MySQL, HTTPS, SMTP, scanner and scheduled execution still require verification.
