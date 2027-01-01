<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests/unit',
    ])
    ->withSkip([
        Rector\Php80\Rector\Class_\StringableForToStringRector::class,

        // TODO: Temporarily skipped to keep the Rector 2 upgrade diff small. Remove these skips and apply the rules separately.
        Rector\Php70\Rector\Variable\WrapVariableVariableNameInCurlyBracesRector::class,
        Rector\Php74\Rector\If_\IfToNullCoalescingAssignRector::class,
    ])
    ->withPhpSets(php80: true);
