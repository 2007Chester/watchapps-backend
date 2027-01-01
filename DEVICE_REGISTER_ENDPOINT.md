# Endpoint для регистрации устройств

## POST /api/device/register

Endpoint для регистрации или обновления информации об устройстве в БД.

### Требования

- **Авторизация**: Требуется Bearer token (middleware `auth:sanctum`)
- **Метод**: POST
- **Content-Type**: application/json

### Заголовки запроса

Обязательные:
- `Authorization: Bearer {token}` - токен авторизации пользователя

Опциональные (информация об устройстве):
- `X-Device-Type` - тип устройства: `wear` или `phone` (по умолчанию: `wear`)
- `X-Device-Model` - модель устройства (например, "samsung SM-R920")
- `X-Device-Os-Version` - версия ОС (например, "16")
- `X-Device-Sdk` - версия SDK (например, "36")

**Примечание**: Заголовки поддерживают оба регистра (`X-Device-Model` и `x-device-model`).

### Тело запроса (опционально)

```json
{
  "device_type": "wear"
}
```

Если `device_type` не указан в заголовках, можно передать в body. По умолчанию используется `wear`.

### Ответ при успехе

```json
{
  "success": true,
  "message": "Device registered"
}
```

### Ответ при ошибке авторизации

```json
{
  "success": false,
  "message": "Unauthorized"
}
```

Статус код: `401`

### Логика работы

1. Извлекает `user_id` из токена авторизации
2. Извлекает информацию об устройстве из заголовков:
   - `X-Device-Type` (или `x-device-type`)
   - `X-Device-Model` (или `x-device-model`)
   - `X-Device-Os-Version` (или `x-device-os-version`)
   - `X-Device-Sdk` (или `x-device-sdk`)
3. Ищет существующее устройство по:
   - `user_id`
   - `device_type`
   - `device_model` (если указан)
4. Если устройство найдено:
   - Обновляет информацию (модель, версия ОС, SDK)
   - Обновляет `last_seen_at`
5. Если устройство не найдено:
   - Создает новую запись в таблице `user_devices`
   - Устанавливает `first_seen_at` и `last_seen_at`

### Обработка ошибок

- Если устройство уже существует (нарушение уникальности), система автоматически найдет и обновит существующую запись
- Все ошибки логируются, но не прерывают выполнение запроса
- Логи доступны в `storage/logs/laravel.log` с префиксом `Registering device via /api/device/register`

### Пример использования

```bash
curl -X POST https://api.example.com/api/device/register \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "X-Device-Type: wear" \
  -H "X-Device-Model: samsung SM-R920" \
  -H "X-Device-Os-Version: 16" \
  -H "X-Device-Sdk: 36" \
  -H "Content-Type: application/json"
```

### Логирование

Все операции логируются в `storage/logs/laravel.log`:

- `Registering device via /api/device/register` - начало регистрации
- `Device registered via /api/device/register` - успешное создание
- `Device updated via /api/device/register` - успешное обновление
- `Device updated after duplicate key error` - обновление после ошибки уникальности
- `Failed to register device via /api/device/register` - ошибки

### Использование в Android/Wear OS

- На телефоне авторизация идет через email/password.
- На часах используется авторизация по коду.

После получения токена можно вызвать этот endpoint для регистрации устройства:

```kotlin
// После получения токена
val response = apiClient.post("/api/device/register") {
    header("Authorization", "Bearer $token")
    header("X-Device-Type", "wear")
    header("X-Device-Model", Build.MODEL)
    header("X-Device-Os-Version", Build.VERSION.RELEASE)
    header("X-Device-Sdk", Build.VERSION.SDK_INT.toString())
}
```

### Примечания

- Endpoint использует ту же логику регистрации, что и `AuthController::registerDevice()` и `LinkCodeController::registerDevice()`
- Устройство будет автоматически регистрироваться при авторизации через `/api/auth/login` и `/api/device/auth/link`, если переданы соответствующие заголовки
- Этот endpoint полезен для явной регистрации устройства, например, при синхронизации через Data Layer
