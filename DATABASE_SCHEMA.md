## Database Schema (кратко)

### users
- основные поля: `id`, `name`, `email`, `password`, `email_verified_at`
- роли и профиль: `brand_name`, `logo_upload_id`, `onboarding_completed`, `payment_details`, `developer_verified_by_admin`
- уведомления: `notification_subscription_method`
- TC001: `tc001_token_hash`, `tc001_token_created_at`, `tc001_token_revoked_at`, `tc001_last_used_at`, `tc001_last_used_ip`, `tc001_last_used_user_agent`
- AWTRIX MQTT: `awtrix_mqtt_username`, `awtrix_mqtt_password` (шифр.), `awtrix_mqtt_prefix`, `awtrix_mqtt_enabled`, `awtrix_mqtt_last_pushed_at`, `awtrix_mqtt_last_error`
- Legacy AWTRIX HTTP: `awtrix_host`, `awtrix_app_id`, `awtrix_enabled`, `awtrix_username`, `awtrix_password` (шифр.), `awtrix_last_pushed_at`, `awtrix_last_status_code`, `awtrix_last_error`

### user_roles
- `user_id`, `role`

### watchfaces / watchface_files
- метаданные приложений/циферблатов и связка файлов (иконка/скриншоты/APK)

### watchface_sales
- факт покупки (платной или бесплатной), используется для дохода и доступа

### watchface_installations
- статусы установки на устройства
  - `downloading`, `installing`, `installed`, `installed_not_active`, `failed`

### favorites / subscriptions
- избранное и подписки пользователей
- при активации скидки на циферблат персональные уведомления (email/push по `notification_subscription_method`) уходят подписчикам разработчика и пользователям с этим циферблатом в `favorites`

### broadcast_campaigns / broadcast_campaign_events
- ручные рассылки из админки (тип `editor_choice`): `watchface_id`, `title`, `status`, `stats` (JSON: push/email/telegram/max), `sent_at`, `created_by_admin_id`
- события взаимодействий: `opened` / `clicked`, `channel`, `actor_key` (уникально на кампанию+событие+актёра)

### user_devices
- авторизованные устройства пользователя (phone/wear)

### link_codes
- коды авторизации для входа с часов

### email_verification_tokens
- токены подтверждения email
