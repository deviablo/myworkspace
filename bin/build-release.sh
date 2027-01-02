#!/usr/bin/env bash
# Builds the release files into var/release/<version>/:
#   my-workspace-<version>.zip   the single download, for new installations and for the "Update" field. Contains the folder "workspace":
#                                install.php, program.dat (the program, itself a ZIP) and short instructions
#   version.json                 part of the release: installed workspaces look here for updates
# Both ZIPs carry a checksum by which a workspace recognises damaged files.
#
# For testing only: WORKSPACE_VERSION=1.1.0 overrides the version, WORKSPACE_PROJECT=<address or empty> the project page in the package.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root"
if [ -n "$(git status --porcelain)" ]; then
  echo "There are uncommitted changes. Please commit first." >&2
  exit 1
fi
# The build number, the number of commits, is appended to the version: 1.0.0-13. A newer package thus replaces an older one of the
# same version, and 1.0.1 is still newer than any 1.0.0. People see "1.0.0 (13)", and the file is called my-workspace-1.0.0.zip.
version="$(sed -n 's/^  "version": "\(.*\)",$/\1/p' package.json)"
[ -n "$version" ] || { echo "package.json has no version." >&2; exit 1; }
plain="$version"
if [ -n "${WORKSPACE_VERSION:-}" ]; then version="$WORKSPACE_VERSION"
elif [ "$(git rev-parse --is-shallow-repository)" = true ]; then echo "The history is incomplete, so the build cannot be counted. Please clone completely." >&2; exit 1
else version="$version-$(git rev-list --count HEAD)"; fi
if [ -n "${WORKSPACE_PROJECT+x}${WORKSPACE_VERSION:-}" ]; then echo "WARNING: test package with its own project page or version. Do not publish." >&2; fi

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
pack="$work/my-workspace"
dir="$pack/versions/$version"
mkdir -p "$dir"
git archive --format=tar HEAD | tar -x -C "$dir"
cd "$dir"

# No package with known vulnerabilities. --ignore-scripts: third-party packages must not run anything during the build
composer audit --locked --no-interaction || { echo "Packages with known vulnerabilities: run composer update first, then check again." >&2; exit 1; }
npm audit --omit=dev --audit-level=low || { echo "Packages with known vulnerabilities: run npm update first, then check again." >&2; exit 1; }
npm ci --ignore-scripts --no-audit --no-fund --loglevel=error
RELEASE=1 npm run build
APP_ENV=prod composer install --no-dev --optimize-autoloader --classmap-authoritative --no-interaction --no-progress --no-scripts --quiet

# The installation adds data/.env.local with key and database
sed -i 's/^APP_ENV=.*/APP_ENV=prod/' .env
grep -q '^APP_DEBUG=' .env || echo 'APP_DEBUG=0' >> .env
echo "$version" > VERSION
if [ -n "${WORKSPACE_PROJECT+x}" ]; then
  php -r '$c = require "config/update.php"; $c["project"] = $argv[1]; $c["files"] = "" === $argv[1] ? "" : $argv[1]."/releases/latest/download"; file_put_contents("config/update.php", "<?php\n\nreturn ".var_export($c, true).";\n");' "$WORKSPACE_PROJECT"
fi
files="$(php -r 'echo (require "config/update.php")["files"];')"

# web/ holds everything for the public folder
mv public web
mv web/.htaccess web/htaccess
mkdir public
mv web/index.php public/index.php
# The font's licence requires a copy to be included
cp assets/fonts/LICENCE.txt web/build/UbuntuSans-LICENCE.txt
cp deploy/web/index.php web/index.php
# For the folder above, as long as the domain still points there
cp -r deploy/root root
php bin/build-installer.php "$work/install.php" "$files" "$version"
php -l "$work/install.php" > /dev/null
cp NEWS.json "$work/news.json"

rm -rf CLAUDE.md CONTRIBUTING.md NEWS.json .github node_modules assets tests deploy docs package.json package-lock.json tsconfig.json vite.config.ts phpunit.dist.xml phpstan.dist.neon .env.test .env.dev .gitignore .editorconfig .gitattributes .claude \
       bin/build-release.sh bin/release-notes.sh bin/build-installer.php bin/phpunit bin/dev-router.php bin/dev.sh bin/demo-english.php
find . -type l -delete
find . -type f ! -name FILES -printf '%s /%P\n' | LC_ALL=C sort -k2 > FILES

# Wrapped in a folder so the package can also simply be uploaded by FTP
cp -r web "$pack/public"
mv "$pack/public/htaccess" "$pack/public/.htaccess"
echo "$version" > "$pack/current"
mkdir -p "$pack/data"
deny="$(printf 'Require all denied\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n<IfModule mod_authz_core.c>\n    <FilesMatch "^">\n        Require all denied\n    </FilesMatch>\n</IfModule>')"
for d in "$pack" "$pack/data" "$pack/versions"; do echo "$deny" > "$d/.htaccess"; done
cd "$root"
php -r '
  $news = json_decode(file_get_contents($argv[1]), true)[$argv[3]] ?? null;
  if (!$news || empty($news["de"]) || empty($news["en"])) { fwrite(STDERR, "In NEWS.json fehlt, was in $argv[3] neu ist.\n"); exit(1); }
  file_put_contents($argv[2]."/package.json", json_encode(["version" => $argv[4], "php" => "8.4", "from" => "1.0.0-dev", "news" => $news], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
' "$work/news.json" "$pack" "$plain" "$version"

out="$root/var/release/$version"
rm -rf "$out"
mkdir -p "$out"
zip="$out/my-workspace-$plain.zip"
seal() { php -r 'require "vendor/autoload.php"; App\System\Package::seal($argv[1]); echo App\System\Package::open($argv[1])->info["version"], " verified\n";' "$1"; }
load="$work/load/workspace"
mkdir -p "$load"
(cd "$work" && zip -qr -X -D "$load/program.zip" my-workspace)
seal "$load/program.zip"
mv "$load/program.zip" "$load/program.dat"
cp "$work/install.php" "$root/deploy/root/index.php" "$root/deploy/load/LIESMICH-README.txt" "$load/"
# Uncompressed, so the workspace can read the program inside without a temporary file
(cd "$work/load" && zip -qr -X -D -0 "$zip" workspace)
seal "$zip"
php -r 'echo json_encode(["version" => $argv[1], "file" => basename($argv[2]), "size" => filesize($argv[2])]), "\n";' "$version" "$zip" > "$out/version.json"
ls -l "$out"
