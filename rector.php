<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Property\RemoveDefaultValueFromAssignedPropertyRector;
use Rector\Symfony\CodeQuality\Rector\Class_\EventSubscriberToAttributeRector;
use Rector\Symfony\HttpFoundation\Rector\New_\CookieConstructorDefaultsRector;
use Rector\Symfony\Symfony61\Rector\Attribute\RouteRequirementStringToConstantRector;
use Rector\Symfony\Symfony61\Rector\Class_\CommandConfigureToAttributeRector;
use Rector\Symfony\Symfony63\Rector\Class_\ParamAndEnvAttributeRector;
use Rector\Symfony\Symfony73\Rector\Class_\GetFiltersAndFunctionsToAsTwigAttributeRector;
use Rector\Symfony\Set\SymfonySetList;
use Rector\TypeDeclaration\Rector\ClassMethod\AddVoidReturnTypeWhereNoReturnRector;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/config',
        __DIR__ . '/public',
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->withRules([
        AddVoidReturnTypeWhereNoReturnRector::class,
    ])
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true
    )
    ->withPhpSets(php83: true)
    ->withComposerBased(symfony: true)
    ->withSets([
        SymfonySetList::SYMFONY_CODE_QUALITY,
        SymfonySetList::SYMFONY_CONSTRUCTOR_INJECTION,
    ])
    ->withImportNames(true, true, false, true)
    ->withSkip([
        '**/config/bundles.php',
        // Doctrine entities: their nullable properties keep a default value
        RemoveDefaultValueFromAssignedPropertyRector::class,
        // Migrations to newer Symfony attributes, to adopt on their own
        GetFiltersAndFunctionsToAsTwigAttributeRector::class,
        CommandConfigureToAttributeRector::class,
        EventSubscriberToAttributeRector::class,
        ParamAndEnvAttributeRector::class,
        RouteRequirementStringToConstantRector::class,
        CookieConstructorDefaultsRector::class,
    ]);
