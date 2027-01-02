# How My Workspace works

A Symfony server and a Vue interface, made for ordinary web space: no command line, no process that runs all the time, no outside services. A cron job calls one address every minute; while somebody has the workspace open, the browser does the same.

## Parts

| Folder | Purpose |
| --- | --- |
| `src/System` | Installation, updates, backups, moving. Runs without Symfony, so that it still works when a version does not start |
| `src/Install`, `deploy` | The assistant, `install.php`, and what sits in front of the program on the web space |
| `src/Security` | Second factor, passkeys, encryption, limits, protection against internal addresses |
| `src/Service` | What several areas share: access rights, backups, updates, the level of security |
| `src/Calendar`, `src/Tasks`, `src/Mail`, `src/Notes`, `src/Contacts` | The rules of each area |
| `src/Push` | Notifications: encrypted here, delivered through the service of the browser |
| `src/Cron` | The work of each minute. Every step stands alone, so one broken email stops nothing else |
| `src/Controller/Api` | What the interface talks to |
| `assets/app` | The interface, one folder per area. `store.ts` holds the state |
| `migrations` | The database |

## Rules that keep data safe

- **Rights are checked on the server.** What someone may not see never leaves it; for others a private event is only “Busy”. Every address has a test for strangers and for members without the right.
- **Asking again:** before new passkeys, resetting access, new admins, updates and backups, the workspace asks for a passkey or code (`Confirm`).
- **Secrets are encrypted** with keys that are only on the web space: passwords of mailboxes, second factors, backups. Secret links are masked in every log (`Mask`).
- **Emails are strangers' content.** They are cleaned on the server and shown in a sealed-off frame without scripts. Pictures from elsewhere are only loaded when allowed.
- **Connections to the outside** never go to internal addresses (`NetGuard`).

## Repeating events and tasks

What repeats and is not private counts as work and leaves out weekends and public holidays (`Calendar\Workdays`). Days that are left out are not moved. Private series take place on every day. A single event or task may be on any day.

## On the web space

Everything is in one folder: `public` for the browser and `system-…` with a random name for program and data. With the highest security the domain points to `public`, and the web server cannot get to the rest. With the normal one, rules lock it, and the workspace checks every day whether they hold (`Sealed`).

## Updates

- A package is a ZIP with a checksum (SHA-512) in its comment. It is checked before anything in it is read, so incomplete and damaged files are refused (`Package`). It does not prove who made the package. Only an admin can install one, after confirming again, and the workspace only looks for new versions in the releases on GitHub (`config/update.php`), over HTTPS.
- The new version is unpacked next to the running one. A program folder is never changed.
- `Machine` works through fixed steps: back up, read the backup back, change the database, switch. Every request does a few seconds of it. If one breaks off, the next goes on from there.
- If anything fails, the old state comes back. For 30 days an admin can also go back by hand.
- `tests/Release` plays this through with finished packages and kills the server again and again on the way.
