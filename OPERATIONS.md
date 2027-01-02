# Installing and running My Workspace

**English** · [Deutsch](OPERATIONS.de.md)

## Requirements

- PHP 8.4 or later with the extensions sodium, intl, mbstring, pdo_mysql, openssl, ctype and iconv
- MariaDB 10.5 or later, or MySQL 8
- Your own domain or subdomain with a certificate (HTTPS)
- The web server may open outgoing connections to other mail servers (IMAP 993, SMTP 465 and 587)
- A cron job that calls an address every minute. If your provider has none, an external cron service works too

## The easy way

For web space `install.php` is all you need, see the [README](README.md#installation-on-your-web-space). The rest of this page is for those who want to do it themselves.

## What is where

| Folder | Content |
|---|---|
| `public/` | only what the browser needs, plus `index.php` and `base.php` with the path to the program |
| `system-…/versions/1.0.0/` | the program, one folder per version. Never changed |
| `system-…/data/` | your data: settings, keys, backups, images, logs. No update touches it |
| `system-…/current` | the number of the running version |
| `index.php`, `.htaccess` | lead to `public` as long as the domain points to the folder above it |

On your own server `system-…` is simply called `my-workspace` and also contains `public`.

## Web space without `install.php`

1. Unzip `my-workspace-….zip`. Inside, `workspace/program.dat` is itself a ZIP: unzip that too and upload the folder `my-workspace` from it.
2. In the customer menu, set `my-workspace/public` as the domain’s target folder, activate the certificate and choose PHP 8.4.
3. Open `https://your-domain/`. This only works within two hours after the upload; later, upload the file `my-workspace/current` again.

The rules in `public/.htaccess` redirect to HTTPS, block hidden files and pass all pages to the workspace. `mod_rewrite` must be active. Put your own rules outside the marked section; there they survive updates.

## Your own server (nginx)

1. Unzip `my-workspace-….zip`, then the program inside to `/var/www`: `unzip workspace/program.dat -d /var/www`. The files belong to the PHP user, for example `www-data`:
   ```bash
   chown -R www-data:www-data /var/www/my-workspace
   ```
2. Copy `deploy/nginx.conf.example` from the source code to `/etc/nginx/sites-available/my-workspace` and adjust domain, path and PHP socket. Then enable the site and get the certificate, for example with certbot.
3. Open `https://your-domain/`. This only works within two hours after unzipping; later, `touch /var/www/my-workspace/current` helps. Enter the cron job in the crontab of `www-data`:
   ```
   * * * * * curl -fsS https://your-domain/cron/<secret> > /dev/null
   ```

nginx does not know `.htaccess`. The web server must therefore only point to `public`, never to the folder above it.

## Settings in `data/.env.local`

The installation writes `data/.env.local` with database access and key. Add something only in special cases:

| Entry | Purpose |
|---|---|
| `TRUSTED_PROXIES=127.0.0.1,REMOTE_ADDR` | The workspace runs behind a proxy or load balancer. Without this entry all visitors have the same address for it, and the lock after wrong passwords affects everyone. Only enter `REMOTE_ADDR` if the server can be reached exclusively through the proxy, otherwise anyone can pretend to have another address. |
| `WORKSPACE_ALLOW_INTERNAL_MAIL=1` | The mail server runs on the same server or in the same internal network. Otherwise the workspace refuses internal addresses, unusual ports and unencrypted connections for IMAP and SMTP. |
| `WORKSPACE_FORCE_HTTPS=0` | Switches off the redirect to HTTPS. Only useful if a server in front already does it and the workspace does not notice. |

## As an app

Everyone can install the workspace under Settings → App: in Chrome and Edge (Windows, macOS, Linux, Android) with a button, in Safari on iPhone, iPad and Mac via the share or file menu. This needs HTTPS. The app stores no data on the device; without a connection it only shows a note.

## Security in operation

- The keys in `data/keys` are the most important thing on the server. Without `app.key` stored mail passwords and second factors cannot be decrypted, without `backup.key` the nightly backups cannot be opened.
- So download a backup regularly under Settings, System. This file also contains the keys and is encrypted with your own password. Anyone who copies the whole `data` folder has everything as well.
- After five wrong passwords or codes, signing in is locked for 15 minutes; with further wrong codes twice as long each time, four hours at most.
- Links in emails to guests lead to the address under which an admin last opened the workspace.

## Updating

The easiest way is Settings, System. If the web space may not change itself, use FTP:

1. Unzip the new `my-workspace-….zip`, then `workspace/program.dat` inside it, which is itself a ZIP.
2. Upload the content of `my-workspace` over the existing folder. **Delete nothing**; `data` is empty in the package. If you installed with `install.php`, `versions` and `current` go into the folder `system-…` and the content of `public` into the folder `public` next to it.

The old version keeps running until the last file has arrived. Then the workspace makes a backup, adjusts the database and switches. If that fails, the old version runs again.

If an error remains, the reason is in `data/log`.

## Access lost

If someone has lost password, second factor and backup codes, an admin resets their access under Settings, Team. If it is the only admin, this only works on the server’s command line:

```bash
php versions/<version>/bin/console workspace:admin-reset <username> --url https://your-domain
```

## Data access under the GDPR

```bash
php versions/<version>/bin/console workspace:export-person <username> > person.json
```

## What the workspace protects by itself

- No search engine index: `noindex` in every response and `robots.txt`
- Strict Content Security Policy, no embedding in other sites, HSTS
- Passwords with a secure hash (bcrypt or Argon2), a second factor for everyone (app, passkey or backup code). Every code works only once
- A lock after too many wrong passwords or codes, a new password signs out all other devices
- Asking once more before new passkeys, resetting access, new admins, updates and backups
- Session cookies only over HTTPS, `SameSite=Strict`, signing out after 8 hours without activity
- Emails appear in a sealed frame without scripts, external images only after you allow them
- Mail servers and subscribed calendars must not point into the internal network
- Mail passwords, second factors and backups are stored encrypted
