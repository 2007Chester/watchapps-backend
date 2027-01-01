# Backend API (кратко)

## Базовый URL
- Development: `http://localhost:8000/api`
- Production: `https://dev.watchapps.ru/api`

## Auth
```
POST /auth/register
POST /auth/login
GET  /auth/user
POST /auth/logout
POST /auth/send-verification
POST /auth/forgot-password
POST /auth/reset-password
```

## Публичные каталоги
```
GET /catalog/top
GET /catalog/new
GET /catalog/discounts
GET /catalog/category/{slug}
GET /catalog/categories
GET /catalog/search
GET /watchface/{slug}
GET /watchfaces/{id}/likes
GET /watchface/{id}/ratings
POST /watchface/{id}/log/view
POST /watchface/{id}/log/click
```

## Лайки циферблатов
```
GET  /watchfaces/{id}/likes          # публичный счётчик; при Sanctum — ещё liked
GET  /watchfaces/{id}/like           # auth: { liked, likes_count }
POST /watchfaces/{id}/like           # auth: поставить лайк
DELETE /watchfaces/{id}/like         # auth: снять лайк
POST /watchfaces/{id}/like/toggle    # auth: переключить
```
Ответ toggle/store/destroy: `{ liked: bool, likes_count: int, message }`.
В `GET /watchface/{slug}` также приходят `likes_count` и `liked`.

## Авторизация по коду-связке (public)
```
POST /device/auth/link-code
POST /device/auth/link
GET  /device/auth/link/check
```

## Устройства и покупки (auth)
```
GET  /my/purchases
GET  /my/installations
GET  /my/favorites
GET  /my/devices
POST /device/register
POST /device/install-request
POST /device/install-status
GET  /device/install-status/{installId}
GET  /device/purchases
POST /purchase
GET  /watchfaces/{id}/apk
```

## Dev Console (developer)
```
GET    /dev/watchfaces
POST   /dev/watchfaces
GET    /dev/watchfaces/{id}
PUT    /dev/watchfaces/{id}
DELETE /dev/watchfaces/{id}
POST   /dev/watchfaces/{id}/publish
POST   /dev/watchfaces/{id}/unpublish
POST   /dev/watchfaces/{id}/files
POST   /dev/watchfaces/{watchfaceId}/files/{fileId}/replace
DELETE /dev/watchfaces/{watchfaceId}/files/{fileId}
GET    /dev/watchfaces/{id}/stats
GET    /dev/categories
```

## TC001 (debug/preview)
```
GET    /tc001/{token}
GET    /dev/tc001/link
POST   /dev/tc001/link
DELETE /dev/tc001/link
```

## AWTRIX MQTT (Dev Console)
```
GET  /dev/awtrix
PUT  /dev/awtrix
POST /dev/awtrix/generate
POST /dev/awtrix/test
```
