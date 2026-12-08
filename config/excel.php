<?php

/*
| Only the keys that differ from maatwebsite/excel's defaults. The package
| merges its own config underneath this file, so every other option keeps
| its default value.
*/
return [
    // Text that starts with "=" stays text instead of becoming a formula
    // (spreadsheet formula injection from uploaded data).
    'value_binder' => [
        'default' => App\Support\LiteralFormulaValueBinder::class,
    ],
];
