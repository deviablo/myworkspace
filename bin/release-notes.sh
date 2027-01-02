#!/usr/bin/env bash
# Release text for the package built last:  bin/release-notes.sh 1.0.0
set -euo pipefail
cd "$(dirname "$0")/.."
zip="$(ls var/release/*/my-workspace-"$1".zip)"
changes="$(awk -v v="## $1" '$0 == v { on = 1; next } /^## / { on = 0 } on' CHANGELOG.md)"
[ -n "$changes" ] || { echo "CHANGELOG.md says nothing about $1." >&2; exit 1; }
cat <<NOTES
Email, calendar, tasks, contacts and notes for you alone or for teams of up to 10 people. On your own web space, without anyone else’s cloud.
$changes

## Installing

1. Download **$(basename "$zip")** below and unzip it.
2. Upload all files from the folder \`workspace\` to an empty folder of your web space.
3. Open \`install.php\` in your browser within two hours. The assistant does the rest.

You need PHP 8.4, an empty database (MariaDB 10.5 or MySQL 8.0, or later) and a domain with a certificate. More in the [README](https://github.com/deviablo/myworkspace#installation-on-your-web-space).

**Updating:** drag the same file into the field “Update” under Settings, System, without unzipping it.

*Auf Deutsch: [README.de.md](https://github.com/deviablo/myworkspace/blob/main/README.de.md#installation-auf-deinem-webspace)*

Do not use “Source code (zip)”, important parts are missing there.

SHA-256:

\`\`\`
$(cd "$(dirname "$zip")" && sha256sum "$(basename "$zip")")
\`\`\`
NOTES
