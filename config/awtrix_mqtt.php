<?php

return [
    'broker' => env('AWTRIX_MQTT_BROKER', 'mqtt.watchapps.ru'),
    'port' => (int) env('AWTRIX_MQTT_PORT', 8883),
    'tls' => env('AWTRIX_MQTT_TLS', true),
    'tls_verify' => env('AWTRIX_MQTT_TLS_VERIFY', true),
    'client_id_prefix' => env('AWTRIX_MQTT_CLIENT_ID_PREFIX', 'watchapps_'),
];
