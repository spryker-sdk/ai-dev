<?php

/**
 * Local time for the timestamps of the project-start scripts, as `date` prints it and as `run-log.php`
 * of spryker-customization writes it: TZ, else the system zone (the /etc/localtime link), else php.ini.
 */

declare(strict_types=1);

function lt_use_local_timezone(): void
{
    $zone = (string) getenv('TZ');
    if ($zone === '' && is_link('/etc/localtime')) {
        $target = (string) readlink('/etc/localtime');
        $position = strpos($target, 'zoneinfo/');
        $zone = $position === false ? '' : substr($target, $position + 9);
    }
    if ($zone !== '' && in_array($zone, timezone_identifiers_list(), true)) {
        date_default_timezone_set($zone);
    }
}
