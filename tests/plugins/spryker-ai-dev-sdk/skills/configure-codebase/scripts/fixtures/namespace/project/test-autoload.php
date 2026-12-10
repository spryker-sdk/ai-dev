<?php

$autoloader = function ($className) {
    $classNameParts = explode('\\', ltrim($className, '\\'));
    $filePathPartsSupport = [];
    if ($classNameParts[0] === 'PyzTest') {
        array_shift($classNameParts);
        $filePathPartsSupport = [__DIR__, 'tests', 'PyzTest', implode(DIRECTORY_SEPARATOR, $classNameParts) . '.php'];
    }

    return $filePathPartsSupport !== [];
};

spl_autoload_register($autoloader);
