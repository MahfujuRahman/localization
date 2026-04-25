<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Blade Views Directory  (translate:wrap)
    |--------------------------------------------------------------------------
    | The directory that translate:wrap will scan and modify. It wraps any
    | un-translated static text it finds with the __() helper function.
    | Default: resources/views
    */
    'views_path' => resource_path('views'),

    /*
    |--------------------------------------------------------------------------
    | Language / JSON Output Directory  (translate:extract, translate:sort)
    |--------------------------------------------------------------------------
    | The directory where translation JSON files are read from and written to.
    | Laravel 9+ places this at /lang; older versions use /resources/lang.
    | Leave as null to auto-detect based on what exists in your project.
    */
    'lang_path' => null, // null = auto-detect (lang/ or resources/lang/)

    /*
    |--------------------------------------------------------------------------
    | Google Translate Request Delay  (translate:extract)
    |--------------------------------------------------------------------------
    | Microsecond delay between each Google Translate API call to avoid
    | rate limiting. Default is 100,000 µs (0.1 second).
    */
    'translate_delay' => 100000,

    /*
    |--------------------------------------------------------------------------
    | Backup Directory  (translate:wrap)
    |--------------------------------------------------------------------------
    | Before modifying any Blade files, translate:wrap creates a timestamped
    | backup of your views directory here (relative to the project root).
    | Set to null to disable backups (not recommended for production).
    */
    'backup_path' => null, // null = auto-generate: blade_backups_YYYYMMDD_His

    /*
    |--------------------------------------------------------------------------
    | Empty Template Filename  (translate:extract with no language argument)
    |--------------------------------------------------------------------------
    | When you run `translate:extract` without a language code, this is the
    | filename used for the blank template with all keys and empty values.
    */
    'template_filename' => 'template_empty.json',

    /*
    |--------------------------------------------------------------------------
    | Translation Source Language
    |--------------------------------------------------------------------------
    | The source language of the strings in your Blade files. Google Translate
    | uses this as the "from" language. Use null for auto-detection.
    */
    'source_language' => 'en',

];
