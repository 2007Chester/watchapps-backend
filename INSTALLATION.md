## Установка Backend (кратко)

1. Установите зависимости:
```
composer install
```

2. Настройте `.env` и ключ:
```
cp .env.example .env
php artisan key:generate
```

3. Миграции и сиды:
```
php artisan migrate
php artisan db:seed
```

4. AWTRIX MQTT (если используете часы):
```
AWTRIX_MQTT_BROKER=mqtt.watchapps.ru
AWTRIX_MQTT_PORT=8883
AWTRIX_MQTT_TLS=true
AWTRIX_MQTT_TLS_VERIFY=true
```

5. Планировщик:
```
* * * * * php /var/www/watchapps/backend/artisan schedule:run >> /dev/null 2>&1
```
