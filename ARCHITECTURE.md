## Backend Architecture (кратко)

- **Laravel 12** + Sanctum для SPA.
- **REST API** для Web/Android/Wear OS.
- **Покупки**: `watchface_sales` — единая точка учёта платных/бесплатных покупок.
- **Установки**: `watchface_installations` фиксирует статусы установки.
- **Авторизация часов**: link-code (`/device/auth/link-code`, `/device/auth/link`, `/device/auth/link/check`).
- **TC001 (debug)**: публичная ссылка `/api/tc001/{token}` для предпросмотра вывода.
- **AWTRIX MQTT**:
  - генерация MQTT creds в Dev Console,
  - пуш дохода каждые 10 минут (`watchapps:push-awtrix-income`),
  - сервис публикации в `<prefix>/notify`.
