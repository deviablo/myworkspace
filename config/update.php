<?php

declare(strict_types=1);

/*
 * Where updates come from. The only place for this, also for install.php (read by bin/build-release.sh).
 *
 * project: page for people, linked in the settings.
 * files:   location of version.json and the package of the latest version. GitHub stores both with every release.
 *          Empty: no update check and no connection.
 */
return [
    'project' => 'https://github.com/deviablo/myworkspace',
    'files' => 'https://github.com/deviablo/myworkspace/releases/latest/download',
];
