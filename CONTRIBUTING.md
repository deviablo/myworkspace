# Contributing

Thank you for helping. Bug reports, translations and pull requests are welcome, in English or German.

## Reporting a bug

Say which provider and which PHP and database version you use (Settings, System helps), which browser or app, what you did and what happened. The exact reason of an error is in the folder `system-…` under `data/log`. **Never post passwords, the address of your cron job or the content of emails**, and remove the address of your workspace.

Found a security hole? Please do not open a public issue. Use “Report a vulnerability” under “Security” on GitHub.

## Changing code

1. Install the tools as described in the [README](README.md#building).
2. Read [docs/architecture.md](docs/architecture.md). It explains the rules that keep data safe.
3. Try your change with sample data: `bin/dev.sh demo team running` and `bin/dev.sh serve`.
4. Run the same checks as the build server:

```sh
bin/dev.sh check
```

Every new address of the interface needs a test that strangers, signed-out people and members without the right see and change nothing. It must all run on ordinary web space: no command line, no process that runs all the time, no outside services.

## Texts

No text is written into the code. Every text exists in German and English, and a test finds what is missing, unused or fixed. They are here:

- **Interface:** `assets/app/i18n/de` and `assets/app/i18n/en`
- **Server:** `translations/messages.de.yaml` and `translations/messages.en.yaml`

The name “My Workspace” is not translated.

## Style

Follow the code around you. Code, comments and commit messages are in English. Comment only what the code cannot say: why something is done this way. Names and tests explain the rest. Colours only through variables, always light and dark. All parts of the interface are shown at `/components` in the preview.
