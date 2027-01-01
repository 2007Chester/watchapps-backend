<?php

return [
    'enabled' => env('WFF_VALIDATOR_ENABLED', false),
    'validator_jar' => env('WFF_VALIDATOR_JAR'),
    'validator_version' => env('WFF_VALIDATOR_VERSION'),
    'client_package' => env('WFF_VALIDATOR_CLIENT_PACKAGE', 'com.watchapps.app'),
    'client_packages_extra' => array_values(array_filter(array_unique(array_merge(
        array_map(static fn ($p) => trim($p), explode(',', (string) env('WFF_VALIDATOR_CLIENT_PACKAGES_EXTRA', ''))),
        // По умолчанию добавляем debug-версию (com.watchapps.app.debug) для поддержки debug-сборок
        [rtrim((string) (env('WFF_VALIDATOR_CLIENT_PACKAGE', 'com.watchapps.app')), '.').'.debug'],
    )))),
    'timeout' => env('WFF_VALIDATOR_TIMEOUT', 120),
    'repackage' => [
        'enabled' => env('WFF_REPACKAGE_ENABLED', false),
        'apktool_jar' => env('WFF_REPACKAGE_APKTOOL_JAR'),
        'zipalign_path' => env('WFF_REPACKAGE_ZIPALIGN_PATH'),
        'apksigner_path' => env('WFF_REPACKAGE_APKSIGNER_PATH'),
        'keystore_path' => env('WFF_REPACKAGE_KEYSTORE_PATH'),
        'keystore_password' => env('WFF_REPACKAGE_KEYSTORE_PASSWORD'),
        'key_alias' => env('WFF_REPACKAGE_KEY_ALIAS'),
        'key_password' => env('WFF_REPACKAGE_KEY_PASSWORD'),
        'aapt_path' => env('WFF_REPACKAGE_AAPT_PATH', '/usr/bin/aapt'),
        'slot_mode' => env('WFF_REPACKAGE_SLOT_MODE', false),
        'slot_suffix' => env('WFF_REPACKAGE_SLOT_SUFFIX', 'slot'),
    ],
];
