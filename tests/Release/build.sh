#!/usr/bin/env bash
# Builds two test packages from the last commit and plays them through:
#   tests/Release/build.sh <empty folder> [tag]
# With a tag such as v1.0.0 the first package is that published version, which tests the real update.
# Both have the same version and differ only in the build. The second adds its own migration, which play.php looks for
# after the update and after the way back.
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd)"
mkdir -p "$1"
out="$(cd "$1" && pwd)"
export WORKSPACE_PROJECT=
rm -rf "$out/a" "$out/b"
for c in a b; do git clone -q "$root" "$out/$c"; cp -r "$root/vendor" "$out/$c/vendor"; done
cat > "$out/b/migrations/Version20270101000000.php" <<'P'
<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101000000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE probe_new (id INT PRIMARY KEY, t VARCHAR(20))');
        $this->addSql("INSERT INTO probe_new VALUES (1, 'new')");
    }
}
P
[ -z "${2:-}" ] || git -C "$out/a" checkout -q "$2"
git -C "$out/b" add -A
git -C "$out/b" -c user.name=Test -c user.email=test@localhost commit -qm Test
(cd "$out/a" && bin/build-release.sh) > "$out/a.log" 2>&1 & one=$!
(cd "$out/b" && bin/build-release.sh) > "$out/b.log" 2>&1 & two=$!
wait $one || { tail -20 "$out/a.log" >&2; exit 1; }
wait $two || { tail -20 "$out/b.log" >&2; exit 1; }
exec "$root/bin/dev.sh" run php "$root/tests/Release/play.php" "$out"/a/var/release/* "$out"/b/var/release/*
