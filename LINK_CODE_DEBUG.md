# Отладка Link Code авторизации

## Проблема: 422 при использовании кода на часах

## Исправления

1. ✅ Улучшена валидация кода (regex для 6 цифр)
2. ✅ Добавлено детальное логирование всех этапов
3. ✅ Исправлен throttle (теперь возвращает response вместо abort)
4. ✅ Улучшена обработка ошибок валидации (422 с деталями)
5. ✅ Добавлен тестовый endpoint

## Endpoints

### Генерация кода (требует авторизацию)
```bash
POST /api/auth/link-code
Authorization: Bearer {token}

Ответ:
{
  "code": "123456",
  "expires_at": "2025-12-13T20:00:00+00:00",
  "ttl_seconds": 300,
  "poll_interval_seconds": 5
}
```

### Использование кода (публичный)
```bash
POST /api/device/auth/link
Content-Type: application/json

{
  "code": "123456",
  "device_type": "wear"  // опционально, по умолчанию "wear"
}

Успешный ответ (200):
{
  "access_token": "...",
  "refresh_token": null,
  "expires_in": null,
  "token_type": "Bearer",
  "user": { ... }
}

Ошибки:
- 400 code_invalid - код не найден или неверный формат
- 400 code_used - код уже использован
- 400 code_expired - код истек
- 422 validation_failed - ошибка валидации (неверный формат запроса)
- 429 too_many_attempts - превышен лимит попыток
```

### Тестовый endpoint
```bash
GET /api/device/auth/link/test

Ответ:
{
  "status": "ok",
  "message": "Link code endpoint is working",
  "ip": "...",
  "user_agent": "...",
  "timestamp": "..."
}
```

## Проверка логов

Логи находятся в: `storage/logs/laravel.log`

Ключевые сообщения:
- `Link code redeem attempt` - входящий запрос
- `Link code validation failed` - ошибка валидации (422)
- `Link code lookup` - поиск кода в БД
- `Link code login success` - успешный вход
- `Link code generated` - создание нового кода

## Типичные проблемы

### 422 Validation Failed
**Причина:** Неверный формат данных в запросе
**Решение:** 
- `code` должен быть строкой из 6 цифр: `"123456"`
- `device_type` должен быть `"wear"` или `"phone"` (строка)

**Пример правильного запроса:**
```json
{
  "code": "123456",
  "device_type": "wear"
}
```

### 400 code_invalid
**Причина:** Код не найден в БД
**Проверка:**
```sql
SELECT * FROM link_codes WHERE code = '123456';
```

### 400 code_expired
**Причина:** Код истек (TTL = 300 секунд)
**Решение:** Сгенерировать новый код

### 400 code_used
**Причина:** Код уже использован
**Решение:** Сгенерировать новый код

## Тестирование

1. Сгенерировать код:
```bash
curl -X POST https://watchapps.ru/api/auth/link-code \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Content-Type: application/json"
```

2. Использовать код:
```bash
curl -X POST https://watchapps.ru/api/device/auth/link \
  -H "Content-Type: application/json" \
  -d '{"code":"123456","device_type":"wear"}'
```

3. Проверить тестовый endpoint:
```bash
curl https://watchapps.ru/api/device/auth/link/test
```

## Проверка БД

```sql
-- Посмотреть все активные коды
SELECT id, user_id, code, expires_at, used_at, created_at 
FROM link_codes 
WHERE used_at IS NULL 
ORDER BY created_at DESC;

-- Посмотреть последние использованные коды
SELECT id, user_id, code, used_at, used_device_type, used_ip 
FROM link_codes 
WHERE used_at IS NOT NULL 
ORDER BY used_at DESC 
LIMIT 10;
```

