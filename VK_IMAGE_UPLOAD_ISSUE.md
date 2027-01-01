# Проблема с загрузкой изображений в VK API

## Текущая ситуация

✅ **Что работает:**
- Публикация текстовых постов в ВК работает корректно
- API запросы идут на правильный URL: `https://api.vk.ru/method`
- Версия API: `5.199`
- Формат запросов: POST с `application/x-www-form-urlencoded`

❌ **Что не работает:**
- Загрузка изображений к постам не работает
- Посты публикуются, но без картинок

## Технические детали

### Ошибка в логах

```
[2026-01-27 23:24:32] production.WARNING: VK: photos.getWallUploadServer unavailable, trying alternative method  
[2026-01-27 23:24:32] production.WARNING: VK: photos.getUploadServer failed, trying direct URL upload {"error":{"error_code":27,"error_msg":"Group authorization failed: method is unavailable with group auth.","request_params":[{"key":"method","value":"photos.getUploadServer"},{"key":"oauth","value":"1"},{"key":"album_id","value":"0"},{"key":"group_id","value":"235301507"},{"key":"v","value":"5.199"}]}} 
[2026-01-27 23:24:32] production.ERROR: VK: Cannot get upload server for URL upload {"error":{"error_code":27,"error_msg":"Group authorization failed: method is unavailable with group auth.","request_params":[{"key":"method","value":"photos.getUploadServer"},{"key":"oauth","value":"1"},{"key":"album_id","value":"0"},{"key":"group_id","value":"235301507"},{"key":"v","value":"5.199"}]}} 
[2026-01-27 23:24:33] production.INFO: VK: Post published successfully {"post_id":12}
```

### JSON-ответ от photos.getWallUploadServer

**Запрос:**
```
POST https://api.vk.ru/method/photos.getWallUploadServer
group_id=235301507
access_token=***ЗАМАЗАН***
v=5.199
```

**Ответ (с токеном группы):**
```json
{
    "error": {
        "error_code": 27,
        "error_msg": "Group authorization failed: method is unavailable with group auth.",
        "request_params": [
            {
                "key": "method",
                "value": "photos.getWallUploadServer"
            },
            {
                "key": "oauth",
                "value": "1"
            },
            {
                "key": "group_id",
                "value": "235301507"
            },
            {
                "key": "v",
                "value": "5.199"
            }
        ]
    }
}
```

**Ожидаемый успешный ответ (с токеном пользователя):**
```json
{
    "response": {
        "album_id": -14,
        "upload_url": "https://pu.vk.com/c856312/ss2152/upload.php?act=do_add&mid=743784474&aid=-14&gid=0&hash=bd9a7f37b8af6c5e486a3762a4c7b797&rhash=f4c2595ded6f9b3e8954567d4f8eae57&swfupload=1&api=1&wallphoto=1",
        "user_id": 743784474
    }
}
```

### Причина проблемы

Согласно документации VK API:
- Метод `photos.getWallUploadServer` **требует токен пользователя** (не группы)
- Токен группы не может использовать методы загрузки фото (ошибка 27: "Group authorization failed")
- Текущий токен в `.env` - это токен группы

### Текущая конфигурация

**Файл:** `/var/www/watchapps/backend/.env`
```env
VK_ACCESS_TOKEN=your_vk_access_token
VK_GROUP_ID=235301507
```

**Проблема:** Используется токен группы, а нужен токен пользователя-администратора.

## Что нужно сделать

### 1. Получить токен пользователя-администратора

Токен должен быть получен от пользователя, который является администратором группы с ID `235301507`.

**Шаги:**
1. Открыть в браузере (заменить `YOUR_APP_ID` на ID приложения ВК):
```
https://oauth.vk.com/authorize?client_id=YOUR_APP_ID&display=page&redirect_uri=https://oauth.vk.com/blank.html&scope=wall,photos,groups,offline&response_type=token&v=5.199
```

2. **Важно:** Добавить `offline` в scope для получения долгоживущего токена
3. Разрешить доступ приложению
4. Скопировать `access_token` из URL после редиректа
5. Обновить `VK_ACCESS_TOKEN` в `.env`

### 2. Проверить права токена

Токен должен иметь права:
- `wall` - публикация постов
- `photos` - загрузка фотографий (обязательно!)
- `groups` - управление группами
- `offline` - долгоживущий токен (рекомендуется)

### 3. Протестировать

После обновления токена выполнить:
```bash
cd /var/www/watchapps/backend
php artisan watchapps:post-to-vk "Тест с картинкой" --photo=storage/app/public/uploads/1764790086_icon.png --from-group
```

## Файлы кода

**Основной сервис:** `/var/www/watchapps/backend/app/Services/VkService.php`
- Метод `uploadPhoto()` - загрузка фото (строки 75-187)
- Метод `postWithPhoto()` - публикация поста с фото (строки 408-438)

**Документация:** `/var/www/watchapps/backend/VK_AUTOPOST_SETUP.md`
- Раздел "Вариант 1: Токен пользователя-администратора" содержит инструкции

## Дополнительная информация

### Процесс загрузки фото (из кода)

1. Вызов `photos.getWallUploadServer` с `group_id` и токеном
2. Получение `upload_url` от VK
3. Загрузка файла через cURL с `CURLFile` на `upload_url`
4. Получение `server`, `photo`, `hash` из ответа
5. Вызов `photos.saveWallPhoto` с полученными данными
6. Формирование attachment: `photo{owner_id}_{id}`
7. Публикация поста через `wall.post` с attachment

### Проблемный момент

Шаг 1 и 5 требуют токен пользователя, а не группы. Текущий токен - группы, поэтому методы возвращают ошибку 27.

## Ожидаемый результат

После получения правильного токена:
- ✅ `photos.getWallUploadServer` вернет `upload_url`
- ✅ Файл успешно загрузится на сервер VK
- ✅ `photos.saveWallPhoto` вернет данные фото
- ✅ Пост будет опубликован с картинкой

## Команда для тестирования

```bash
cd /var/www/watchapps/backend
php artisan watchapps:post-to-vk "🧪 Тест загрузки картинки" --photo=storage/app/public/uploads/1764790086_icon.png --from-group
```

**Ожидаемый вывод при успехе:**
```
Публикация поста в ВК...
VK: Photo uploaded successfully {"attachment":"photo-235301507_123456789",...}
Пост успешно опубликован!
Post ID: XX
```

**Текущий вывод (проблема):**
```
Публикация поста в ВК...
VK: photos.getWallUploadServer unavailable, trying alternative method
VK: photos.getUploadServer failed, trying direct URL upload
VK: Cannot get upload server for URL upload
Пост успешно опубликован!
Post ID: XX
(но без картинки)
```
