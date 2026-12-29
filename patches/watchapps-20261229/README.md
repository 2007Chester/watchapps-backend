# Изображения для пушей и WFF 1.1.1

Изменения относительно московской версии API от 29 декабря 2026 года. Ветка main отдельного репозитория API содержит старую версию без NotificationService и WFF. Применяйте патч только к совместимой копии исходников до обновления. На рабочем сервере изменения уже применены.

В каталоге backend проверьте патч командой `git apply --check /path/to/push-and-wff.patch`. Установите обработчик версии 1.1.1 из `2007Chester/watchapps/tools/wff-renderer` по его README в /opt/watchapps-wff/1.1.1. После применения патча поместите PushUploadTest.php в tests/Feature. На стенде с отдельной тестовой БД запустите `php vendor/bin/phpunit --filter 'PushUpload|PushImage|PushNotificationBannerComposer'`. При развёртывании обновите кэш конфигурации Laravel и перезапустите обработчики очередей.

После обновления до 1.1.1 установите проверенный обработчик 1.1.2 в /opt/watchapps-wff/1.1.2 и примените wff-1.1.2.patch к конфигурации московского API. Обновите кэш конфигурации и перезапустите watchapps-wff-icons.
