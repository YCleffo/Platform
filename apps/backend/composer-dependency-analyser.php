<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

$root = __DIR__;

return (new Configuration())
    ->disableComposerAutoloadPathScan()
    ->setFileExtensions(['php'])

    ->addPathToScan($root . '/src', isDev: false)
    ->addPathToExclude($root . '/src/bootstrap.php')
    ->addPathToScan($root . '/src/bootstrap.php', isDev: true)

    ->addPathToScan($root . '/config', isDev: false)
    // The Yii config plugin loads these runtime DI definitions from the installed packages.
    ->addPathToScan($root . '/vendor/yiisoft/cache/config', isDev: false)
    ->addPathToScan($root . '/vendor/yiisoft/router-fastroute/config', isDev: false)
    ->addPathToScan($root . '/public/index.php', isDev: false)
    ->addPathToScan($root . '/yii', isDev: false)

    ->addPathToScan($root . '/tests', isDev: true)
    ->addPathToExclude($root . '/tests/Support/_generated')

    ->ignoreErrorsOnPackages(
        [
            'yiisoft/di',
            'yiisoft/data',
        ],
        [
            ErrorType::PROD_DEPENDENCY_ONLY_IN_DEV,
        ],
    )

    ->ignoreErrorsOnPackages(
        [
            'yiisoft/config',
            'yiisoft/yii-console',
        ],
        [
            ErrorType::UNUSED_DEPENDENCY,
        ],
    );
