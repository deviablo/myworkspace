# My Workspace

Email, calendar, tasks, contacts and notes for you alone or for teams of up to 10 people. On your own web space, without anyone else’s cloud.

*Deutsche Fassung: [README.de.md](README.de.md)*

## Download

**[Download my-workspace-1.0.0.zip](https://github.com/deviablo/myworkspace/releases/download/v1.0.0/my-workspace-1.0.0.zip)** (14 MB)

Unzip it, upload the files to your web space, open `install.php`, done. All you need is ordinary web space with PHP 8.4 and a database, see [Installation](#installation-on-your-web-space). The same file is also the update: drag it into the field “Update” without unzipping it.

![The calendar in the week view](docs/screenshots/en/calendar.jpg)

## What it is about

At its heart is a steady rhythm: **plan together, get things done individually, wrap up together.** The week’s tasks sit next to your calendar, and you drag them to where you have time.

- **On every device:** in the browser or as an app on iPhone, iPad, Android, Mac, Windows and Linux. With its own window, icon and notifications it feels like a native app.
- **Your data stays with you:** everything is on your web space. No ads, no tracking, no account with anyone else.
- **Secure from the start:** a second factor for everyone, encrypted passwords and backups, and one more question before anything that changes a lot.
- **Grows with you:** alone you only see what you need alone. Invite someone, and it becomes a team.
- **Made for shared hosting:** built from the start to run on ordinary web space for a few euros a month. No server of your own, no command line, no process that runs all the time.
- **No technical knowledge needed:** installation, updates, backups and moving all happen in the browser.
- **German and English:** everyone picks their own language.

## What it looks like

### Tasks
The backlog on the left, next to it a column for each person. You hand out the tasks together and start the sprint.

![The team’s tasks in a sprint](docs/screenshots/en/tasks.jpg)

### Shared mailbox
Every email shows who is handling it. “Take over” and “Done” apply to everyone.

![Shared mailbox with an open conversation](docs/screenshots/en/mail.jpg)

### Notes
Just for you or shared, with images, tables, files and links to other notes.

![An open note](docs/screenshots/en/notes.jpg)

### On your phone
Installed as an app, with notifications even when it is closed.

<p>
<img src="docs/screenshots/en/phone-calendar.jpg" width="32%" alt="Calendar on a phone">
<img src="docs/screenshots/en/phone-tasks.jpg" width="32%" alt="Tasks on a phone">
<img src="docs/screenshots/en/phone-mail.jpg" width="32%" alt="Email on a phone">
</p>

### Dark
Follows your device’s setting.

![Calendar in the dark design](docs/screenshots/en/dark.jpg)

### Settings
Invite your team, pick a colour, update and back up in the browser.

![Overview of the settings](docs/screenshots/en/settings.jpg)

<sub>All names and contents in the pictures are made up.</sub>

## What’s inside

**Email**
- Personal mailboxes and shared ones (for example info@) for the whole team
- Conversations instead of single emails, earlier messages neatly folded away
- Shared mailbox: see who is handling something, take over, and mark it done for everyone
- Turn an email into a task or an event; both stay linked
- Search across all mailboxes; writing windows stay open in every area
- Rules that sort new emails into folders; for shared mailboxes the admin sets them up
- Drafts, attachments, undo when moving, and a signature with logo and colours for each private mailbox

**Calendar**
- Week, month and, on your phone, a continuous list of days
- Tasks next to the week, ready to drag into the calendar
- Shared events, series on the weekdays you choose, buffer time before and after, reminders; when inviting you see who is already busy
- Invite guests by email, with reply links and a calendar file for Outlook, Gmail and Apple
- **Booking links:** customers book a free slot themselves, by video, callback or on site. You choose what is offered and how many bookings a day are possible
- Working from home and absence without a reason, for one day, several in one go or just a few hours
- “Your working week”: how your time splits between events and tasks that are not private, visible only to you
- German public holidays by state, birthdays from your contacts
- Subscribe to other calendars (iCalendar links)

**Tasks**
- Projects with a colour, a filter and an archive
- A shared backlog from which you hand out tasks
- Sprints of one or two weeks: plan together, get things done individually, wrap up together
- A review on the last day: what got done, how far each project has come and how the last five sprints went
- Other tasks just for you, like a personal backlog, also recurring and private

**German and English**
- Everyone picks their own language; guests see the one of their browser. Installation and invitation come in both languages too

**Contacts and notes**
- Your own contacts and a separate list for each shared mailbox, collected automatically from emails
- Notes with formatting, colours, images, tables, files and code, private or shared, with pinning and a bin
- Links between notes, each with its own address
- Turn selected text into a task; both stay linked

**As an app**
- Installs on iPhone, iPad, Android, Mac, Windows and Linux, with an icon in your workspace’s colour
- Notifications even when the app is closed: reminders, invitations, bookings and, if you like, new emails
- Shortcuts and the number of unread emails on the icon, where the system allows it

**Security**
- Signing in always takes a second factor: an app on your phone or a passkey
- Before anything that changes a lot, the workspace asks once more whether it is you
- Stored passwords and backups are encrypted
- A backup of everything every night; restore and move in the browser
- Updates with one click, never by themselves, reversible for up to 30 days
- No ads, no tracking. Connections to the outside only for your emails and calendar subscriptions, for notifications you switch on, and once a day to look for new versions. Nothing about your workspace is sent along, and you can switch it off. Notifications are encrypted; the delivery service only sees that one is coming

---

## Installation on your web space

This takes about ten minutes. If you can upload a file, you can do it.

### What you need

| | |
|---|---|
| **Web space** with **PHP 8.4** | With most providers you can set this in the customer menu. |
| **An empty database** (MariaDB 10.5 or later, or MySQL 8.0 or later) | Included with almost every web space. |
| **Your own domain or subdomain** with a certificate | For example `workspace.your-company.com`. The certificate is usually free and one click away. |
| **An authenticator app** on your phone | For example Google Authenticator, Microsoft Authenticator or 2FAS. |

> **Tip:** Not sure whether your plan is suitable? Ask your provider’s support: “Does my plan support PHP 8.4, a MySQL database, cron jobs and outgoing connections to mail servers (ports 993 and 465)?” The assistant tests this itself. To do so it briefly connects to the mail servers of GMX or Gmail without sending anything.

### In three steps

1. **Download:** [Download](#download) the file **`my-workspace-….zip`** and unzip it. Inside is the folder **`workspace`**.
2. **Upload:** In the customer menu, create a subdomain with its own empty folder. Upload all files from `workspace` into it, via FTP or with your provider’s file manager.
3. **Open:** Go to `https://workspace.your-company.com/install.php` in your browser, with your own address of course.

> **Also possible:** upload the ZIP and unzip it on the web space, or upload the folder `workspace` as a whole. The address is then `https://workspace.your-company.com/workspace/install.php`. After the installation the workspace still runs directly under your domain.

> ⚠️ Do **not** use the button “Code → Download ZIP”. Important parts are missing there.

From here the assistant guides you through the database, your access, the second factor, backup codes, colour and holidays. The uploaded files then delete themselves.

> **Start right away:** For your safety the installation can only be started within two hours after the upload, and it belongs to the browser that starts it. After that, take your time. Too late? Simply upload the files again.

### How secure should it be?

At the end you choose the security level. Both work right away, and you can change it later under Settings, System.

| | Highest security (recommended) | Normal security |
|---|---|---|
| **What you do** | Add `/public` to the path of your domain in the customer menu | nothing |
| **Protection** | The web server cannot get to program and data at all | Rules lock them, and the workspace checks this every day |

Everything stays in the folder you chose:

| | |
|---|---|
| `public` | what the browser may load |
| `system-…` | **your workspace: program, data and backups. Never delete it!** |

### The cron job

So that emails arrive even when nobody is signed in, the assistant shows you an address. In the customer menu, create a **cron job** that calls it **every minute**. It is often called “scheduled tasks”.

You can also do this **later**. Until then the workspace works as long as someone has it open, and Settings, System tells you what is missing.

---

## First steps in the workspace

- **Invite your team:** Settings › Team › Invite someone. You set name, username and role and get an invitation link to pass on by email or messenger. Open invitations already count, so you can set up mailboxes in advance.
- **Connect email:** on your own under Settings › Email. In a team, personal mailboxes are under Settings › Team with the person, shared ones like info@ under Settings › Mailboxes. The workspace recognises well-known providers by the address, so you usually only need the password.
- **Install as an app:** Settings › App. On an iPhone via “Share › Add to Home Screen”.
- **Enter your working hours:** Settings › Calendar. Your booking links follow them.
- **Check the status:** Settings › System shows whether cron job and backup are running.

## Backups

The workspace backs itself up every night and keeps 30 copies, plus one before every update. They contain everything in the workspace. Your emails stay with your mail provider.

- **Download:** Settings, System, “Download”. You get one file, encrypted with a password you choose. Keep the two apart: **without the password the file cannot be opened.** Once a month a dot next to “Settings” reminds you.
- **Restore:** in the same place, from the list or “From file”. The current state is saved first.
- **Move:** open `install.php` on the new web space, as for the installation, and choose “Restore from a backup”. All logins stay valid.

## Updating to a new version

1. Download the new file **`my-workspace-….zip`**. It is the same one as for the installation; this time there is no need to unzip it.
2. Drag it into the “Update” field under Settings, System.

The workspace checks that the file arrived complete, backs everything up and only switches once the new version is completely in place. If something fails, the old one keeps running. For up to 30 days one click takes you back.

It **never updates by itself**.

> **Only take updates from this page or its releases.** An update is a program that can get to everything in your workspace, and the workspace cannot tell who made a file. Ignore files somebody sends you.

## If something doesn’t work

| Problem | Solution |
|---|---|
| “There is already a website here” | Your provider’s start page is still in the folder, often `index.html`. Delete it or use a separate subdomain. |
| “The file program.dat is incomplete” | The upload was interrupted. Upload `program.dat` again. |
| “Set PHP 8.4 with your provider” | Set PHP 8.4 for the domain in the customer menu. If something is still missing, ask support about the extensions named. |
| “Activate a certificate” | Activate the certificate in the customer menu, wait a few minutes and open the page with `https://`. |
| “Your data would be readable from the internet” | Nothing was set up. Create a subdomain with its own folder or ask your provider whether `.htaccess` is allowed. |
| “Connection to mail servers” with a cross | Your plan blocks mail connections. Ask support whether they can be enabled, or choose another plan. |
| The cron job does not arrive | Check that the address was copied completely and that the job runs every minute. |
| A page shows “Error” | The exact reason is in the folder `system-…` under `data/log`. |

More for advanced users (your own server with nginx, proxy, your own mail server): [OPERATIONS.md](OPERATIONS.md)

---

## Building

Built with PHP 8.4, Symfony 7.4, Doctrine, Vue 3, TypeScript and Vite. You need PHP 8.4, Composer, Node.js and MariaDB.

```bash
composer install
npm ci
npm run build
bin/dev.sh demo team running   # sample data: solo, team, ten and planning, running, closing
bin/dev.sh serve              # preview on http://localhost:8099
bin/dev.sh check              # all tests, static analysis and the interface
```

`bin/dev.sh` starts a database of its own and leaves the one of your system alone.

| Folder | Content |
| --- | --- |
| `src` | Server. `src/System` takes care of installation, updates and backups and runs without Symfony |
| `assets` | User interface (Vue) |
| `assets/app/i18n`, `translations` | Texts in German and English |
| `deploy` | Installation, and what sits in front of the program on the web space |
| `docs` | [How it works](docs/architecture.md) and the pictures of this page |
| `tests` | Tests. `tests/Release` plays finished packages through from installation to moving |

## Contributing

Bug reports, translations and pull requests are welcome, see [CONTRIBUTING.md](CONTRIBUTING.md). Found a vulnerability? Please do not report it publicly, but as described in [SECURITY.md](SECURITY.md).

## License

My Workspace is free software under the [GNU Affero General Public License v3.0 or later](LICENSE). You may use, change and share it free of charge. If you offer a modified version to others over a network, you must publish its source code as well. Privacy: [PRIVACY.md](PRIVACY.md).

The typeface Ubuntu Sans has [its own licence](assets/fonts/LICENCE.txt).

© 2026 Deviablo
