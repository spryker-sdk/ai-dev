<?php

declare(strict_types = 1);

use Spryker\ApiPlatform\SprykerApiPlatformConfig;

return static function (SprykerApiPlatformConfig $sprykerApiPlatform): void {
    $sprykerApiPlatform->sourceDirectories([
        'src/Pyz',
        'vendor/spryker',
        'vendor/spryker-shop',
    ]);
};
