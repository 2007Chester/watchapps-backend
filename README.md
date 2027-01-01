# WatchApps Backend (Laravel)

Backend API для платформы WatchApps, построенный на Laravel 12.

## 📋 Содержание

- [Описание](#описание)
- [Технологический стек](#технологический-стек)
- [Установка и настройка](#установка-и-настройка)
- [Структура проекта](#структура-проекта)
- [API эндпоинты](#api-эндпоинты)
- [Аутентификация](#аутентификация)
- [Роли и права доступа](#роли-и-права-доступа)
- [База данных](#база-данных)
- [Загрузка файлов](#загрузка-файлов)
- [Развертывание](#развертывание)

---

## Описание

WatchApps Backend — это REST API, который обеспечивает:

- **Аутентификацию и авторизацию** пользователей через Laravel Sanctum
- **Управление пользователями** с поддержкой многоролевой системы
- **Dev Console API** для разработчиков (управление циферблатами)
- **Публичный каталог** циферблатов
- **Загрузку и хранение файлов** (APK, изображения)
- **Статистику** просмотров и кликов
- **Email верификацию** и восстановление пароля
- **Telegram-боты**: отдельный бot для рассылок новинок/скидок и **sales-бот** для отчётов разработчикам о покупках. Уведомление о продаже ставится в очередь `watchapps` (`SendDeveloperSaleTelegramJob`, до 5 попыток с backoff); `developer_notified_at` проставляется **только после успешной** отправки в Telegram (иначе heal/resend досылает). В sales-боте строка «Баланс за месяц» — нарастающий доход разработчика на момент покупки. Время в сообщении берётся из хвоста `OrderId` (`WatchfaceSale::resolvePaymentAt`): старый формат — unix-секунды (10 цифр), новый — миллисекунды + 3 random-цифры (16). Публикация циферблата ставит `NotifyNewWatchfaceJob` в очередь (не ждёт Telegram в HTTP). Запросы к Telegram Bot API идут напрямую. Каждые 5 минут `watchapps:heal-telegram` проверяет API, webhook и досылает продажи без `developer_notified_at` (окно 7 дней). Вручную: `php artisan watchapps:heal-telegram` или `php artisan watchapps:resend-sale-telegram --from=YYYY-MM-DD`.
- **MAX sales-бот**: отдельный бот для отчётов разработчикам о покупках (аналог Telegram sales). Уведомление — `SendDeveloperSaleMaxJob` (очередь `watchapps`, до 5 попыток); `developer_max_notified_at` проставляется только после успешной отправки. Подключение разработчика: deep-link `https://max.ru/{bot}?start={payload}_{token}` из раздела «Статистика»; webhook `POST /api/max/sales-webhook` (типы: `message_created`, `bot_started`, `bot_stopped`, `bot_removed`, **`message_callback`** — модерация обзоров). Каждые 5 минут `watchapps:heal-max` проверяет webhook и досылает продажи без `developer_max_notified_at`. Вручную: `php artisan watchapps:resend-sale-max --from=YYYY-MM-DD`. **Модерация обзоров**: при создании обзора sales-бот MAX шлёт админам **фото или видео** (upload-token) с callback-кнопками «Одобрить»/«Отклонить»; после модерации сообщение удаляется. Обработка через `MaxBotService::handleShowcaseCallback` → `ShowcaseModerationService`.
- **AWTRIX (MQTT)**: пуш дохода разработчика на умные часы (TC001/AWTRIX 3)

### Текущее состояние и ключевые правила
- **Оплата (Тинькофф)**: `POST /purchase` для платных возвращает `payment_url` и `order_id` (Init Tinkoff, таймаут 15 с, `ignore_user_abort`). `OrderId` = `wf-{id}-user-{id}-{ms}{rnd}`. Повторный запрос той же пары user+циферблат+сумма в течение 30 мин отдаёт уже созданный `PaymentURL` (Redis/`tinkoff_callbacks`) без нового Init — чтобы старое Android (отмена HTTP → 499) всё равно открыло оплату со 2-го тапа. При duplicate OrderId у Тинькофф — тоже reuse. Успех/отмена: `/payments/tinkoff/callback`; ручная проверка — `GET /payments/tinkoff/status`, `POST /payments/tinkoff/confirm`. Бесплатные/уже купленные — сразу `apk_url`.
- **SSL к T‑Bank**: `securepay.tinkoff.ru` использует сертификат на цепочке **Russian Trusted Root CA** (Минцифры). В стандартном `ca-certificates` Linux его нет → cURL/Laravel дают `error 60: self-signed certificate in certificate chain`. На сервере нужен корневой CA: `sudo backend/ops/install-russian-trusted-ca.sh` (сертификат в `backend/ops/certs/`).
- **VIP конструктора**: тарифы **100 ₽/мес** и **840 ₽/год (−30% от 1200)**; `GET/POST /vip/subscription|subscribe|cancel|resume` (`plan=month|year`); родительский Init по [eacq API](https://developer.tbank.ru/eacq/api) с `Recurrent=Y`, `CustomerKey`, `OperationInitiatorType=1` (CIT CC); автопродление Init+`Charge` с `OperationInitiatorType=R` (MIT COF Recurring); callback `POST /payments/tinkoff/callback` отвечает телом `OK`; cron `vip:charge-due`. В Т‑Бизнес: Notification URL `https://watchapps.ru/api/payments/tinkoff/callback`, на терминале включены рекуррентные платежи.
- **Компилятор конструктора (заливка PNG)**: `fillOpacity` для стрелок (час/мин/сек/другая) и индексов **запекается в drawable** при сборке WFF (`applyFillOpacityTintToPng`), без `tintColor` в XML — иначе на часах заливка секундной стрелки (`SecondHand`+`Sweep`) часто не отображается. Стандартные (procedural) стрелки по-прежнему через `tintColor`.
- **Бонусная система**: работает через `BonusService` с idempotency-ключами (`purchase:{orderId}:spend`, `purchase:{orderId}:accrual`, `refund:{orderId}:*`, `expire:{batchId}`), FIFO-списанием по `bonus_batches`, возвратом списаний и реверсом начислений при refund.
- **Баланс бонусов**: наружу всегда возвращается `available_balance = max(0, raw_available_balance)`, даже если служебный баланс временно ушел в минус после refund.
- **Аудит бонусов**: backend пишет структурированные логи `bonus.*` (начисление, списание, refund, expire, обновление настроек) с `bonus_event_id`, `user_id`, `order_id`.
- **Deep-link после оплаты**: SuccessURL/FailURL теперь содержат `order_id`, `slug` и `status` в query (https://watchapps.ru/payments/success|fail), чтобы мобильный клиент мог обработать возврат и автоматически проверить статус.
- **Отзывы**: `can_review` и POST — только при активной записи в «Мои покупки» (`watchface_sales`) или факте скачивания пакета (`watchface_downloads`); правка уже оставленного своего отзыва допускается при наличии записи в `watchface_ratings`. Установка без покупки/скачивания не даёт право на новый отзыв. Оценка ниже 5★ принимается только с комментарием не короче 5 символов (после `trim`); оценка 5★ — комментарий по-прежнему необязателен. GET `/watchface/{id}/ratings` публичный, учитывает токен для `can_review` и `user_rating`. Разработчик может отправить жалобу на отзыв (`POST /dev/reviews/{ratingId}/complaint`): админам с включёнными отчётами уходит сообщение в Telegram и MAX с кнопками «Удалить отзыв» / «Оставить отзыв». Администратор рассматривает жалобу в панели или в боте (`POST /admin/review-complaints/{id}/resolve`); результат уходит разработчику в колокольчик, пуш и бот отчётов, ответ также виден в кабинете. Администратор может удалить отзыв напрямую (`DELETE /admin/ratings/{ratingId}`).
- **Установки → покупки**: `/device/install-status` при статусе `installed` или `installed_not_active` создаёт покупку, если её нет. Для проверки статуса доступен `GET /device/install-status/{installId}`.
- **WFF repackager (имя в списке на часах)**: при нормализации APK префикс `* ` добавляется к `android:label` у `service` циферблата (и у `application` как фолбэк), включая случаи `@string/...` через правку `res/values*/strings.xml`.
- **Категории витрины**: порядок категорий управляется в админ-панели (`/dev/admin/categories`). Можно создавать новые подборки (например, «Новогодние»), вручную прикреплять к ним циферблаты и сортировать их внутри категории. Backend выдаёт ручной порядок через `watchface_category.position`.
- **Рассылка при активации баннера**: `SendBannerActivationNotificationsJob` (таймаут 30 мин) шлёт push, Telegram и MAX; email уходит отдельным `SendBannerActivationEmailsJob` (таймаут 60 мин), чтобы мессенджеры не ждали письма. В админке `/dev/admin/banners` email сначала показывается как «в очереди».
- **Заявки в подборки**: разработчик подаёт циферблат в баннер с `accepts_applications=true` (`POST /api/dev/banner-applications`). Админам sales-ботов Telegram/MAX приходит сообщение с кнопками `banner_app:approve|reject:{id}`; то же в `/dev/admin/banner-applications`. Одобрение добавляет циферблат в `banner_watchface` и шлёт push/in-app разработчику. При создании баннера с галочкой приёма заявок можно указать `applications_until` (дата включительно, часовой пояс приложения); пустая дата — приём бессрочный, пока галочка включена. Сразу после создания, даже если баннер неактивен, разработчикам уходит `SendBannerApplicationsOpenNotificationsJob`: push, колокольчик, email и боты отчётов Telegram/MAX (`sales`, чаты с `sales_reports_enabled`). В тексте есть срок либо фраза «в любое время, пока висит баннер» и ссылка `https://dev.watchapps.ru/dev/banner-applications`. Рассылка уходит, когда включается галочка `notify_developers_on_applications`: при создании (если поле не передано — включена) или при сохранении уже существующего баннера, если приём заявок включён, а галочка до этого была выключена. `applications_per_developer` ограничивает число заявок одного разработчика (считаются только pending и approved; отклонённая слот освобождает, и вместо неё можно подать другую, в том числе тот же циферблат; пусто — без лимита). Поле `application_terms` показывается разработчику при выборе циферблата. Проверки при подаче и при одобрении: `applications_min_discount_percent` — действующая скидка не меньше процента; `applications_min_discount_days` — скидка длится не меньше стольких дней с сегодняшнего дня (по Москве); `applications_price_stable_hours` — обычная цена не менялась последние N часов (`watchface_price_baselines.changed_at`; саму скидку ставить можно); `applications_price_locked_since` — цена совпадает со снимком на дату. У подборки `rasprodaza-1111` («ЧЕРНАЯ ПЯТНИЦА»): скидка от 50% на 7 дней с сегодняшнего дня, обычная цена без изменений последние 24 часа. В `open-banners` для текущего разработчика отдаются `applications_used`, `applications_remaining` и `occupied_watchface_ids`. Повторное сохранение эту рассылку не повторяет. Просроченная дата убирает баннер из `open-banners` и отклоняет новую заявку.
- **Усложнение дохода на часах**: `GET /api/device/revenue-complication` (Sanctum). Одобренному разработчику (`developer`, `developer_verified_by_admin`, не заблокирован) отдаётся его `developer_revenue` за сегодня и за месяц; администратору — `platform_revenue` за те же окна. Иначе поле `null`. Возвраты и ручные выдачи не считаются.
- **Карточки в баннерах**: `BannerFormatter` подгружает `statsDownloads` / `purchases_users_count` (как каталог), иначе `downloads_count` в API всегда был 0.
- **Описание в письмах**: переносы строк в описании циферблата сохраняются в HTML-рассылках (новинка, скидка, лучший недели и месяца, выбор редакции).
- **Email-рассылки (HTML + plaintext)**: маркетинговые письма (`DiscountNotification`, `NewWatchfaceNotification`, `WeeklyBestWatchfaceNotification`, `MonthlyBestWatchfaceNotification`) уходят как multipart: HTML (`emails.*`) и текстовая копия (`emails.*-text` в `resources/views/emails/`). Laravel при `text:` в `Content` обязан найти Blade; если файла нет, очередь падает с `View [emails.xxx-text] not found` (так ломались скидки, новинки и «лучший недели»). `Mail::fake()` шаблоны не рендерит — наличие `*-text` проверяет `MarketingEmailTextTemplatesTest`.
- **Уведомления**: push-уведомления о новинках и скидках включают изображение циферблата. Параллельно с FCM запись уходит в **in-app колокольчик** (`user_notifications`, сервис `InAppNotificationService`): API `GET/POST/DELETE /api/notifications…` (список, unread-count, mark read / read-all, удаление одного, очистка прочитанных). **Политика хранения**: непрочитанные ≤ 30 дней; прочитанные — 7 дней после `read_at`; максимум 100 на пользователя (лишние — самые старые, сначала прочитанные). Очистка cron `watchapps:prune-user-notifications` (ежедневно 04:40 МСК). Сиротские файлы в `storage/app/public/uploads` (неиспользуемые APK после нормализации и т.п.) — `watchapps:prune-orphan-uploads --days=14` (еженедельно пн 03:40 МСК; `--dry-run` только считает). Файл на диске не удаляется, если то же имя ещё есть у другой строки `uploads`: повторная нормализация WFF пишет пакет в детерминированное имя и раньше оставляла старую строку-сироту с тем же именем — очистка стирала файл у опубликованного циферблата, установка отвечала 404 «Файл пакета отсутствует на сервере». Repackager теперь обновляет существующую строку с этим именем, а не создаёт дубль. Картинки баннеров, рассылок и in-app сообщений тоже не удаляются: они лежат в `uploads`, но в базе указаны URL-ом (`banners.image_url` и аналоги), без `upload_id`. В ответе списка есть `action` (куда вести по тапу: showcase / watchface / banner / developer / my_showcases). Админ → разработчику: `POST /api/admin/developers/{id}/message` (`title`, `body`) — запись `admin_message` + push. FCM: в `data.image` всегда; для JPEG/PNG дополнительно `notification.image` + `android.notification.image` (система показывает картинку в фоне); WebP — только data (клиент рисует BigPicture через Coil + `goAsync`). Если у циферблата нет файла `push_notification` (или файл удалён с диска / снят в редакторе и сохранён), система собирает баннер из шаблона `resources/images/push-notification-watch-banner.png` (исходник — `rew.png` в корне репозитория): иконка (или `watch_screenshot` / `screenshot`) вставляется в чёрный экран часов на баннере (`PushNotificationBannerComposer`) и уходит в push/email/Telegram/MAX/VK вместо сырой иконки. Если есть `push_notification` и файл реально лежит в `storage` — используется он. Снятие push-картинки в Dev Console (`×` + «Сохранить») удаляет запись через `DELETE /dev/watchfaces/{id}/files/{fileId}`. В Dev Console после загрузки/снятия push-картинки сбрасывается флаг сохранения (нужно снова «Сохранить» перед публикацией); в редакторе прикрепление идёт по `upload_id`. Telegram `sendPhoto` с локального файла — через `TelegramApiTransport::postMultipart` (proxy/direct + retries). При бане/разбане аккаунта разработчика или отдельного циферблата автоматически отправляются email-уведомления. При первой отметке выплаты дохода за месяц (`POST /admin/developers/{id}/revenue/paid`) разработчику на email аккаунта уходит письмо с напоминанием проверить поступление средств и при отсутствии платежа в течение суток обратиться к администратору; параллельно то же уведомление уходит в подключённые sales-боты **Telegram** и **MAX** (если разработчик их подключил).
- **Лучший циферблат недели**: каждое воскресенье в 12:00 МСК (`watchapps:send-weekly-best-watchface`) выбирается топовый циферблат за последние 7 суток (продажи → скачивания → рейтинг → просмотры; отдельная логика рассылки, не score каталога) и рассылается **всем** email, **всем** push-токенам, в **Telegram** и **MAX** (боты рассылки `broadcast`). В push, письме и мессенджерах обязательно изображение: `push_notification` → **баннер с иконкой в часах** → `icon` → `banner` → `screenshot`; URL для FCM всегда `https://watchapps.ru/storage/uploads/...` (из cron не подставляется localhost). Без валидной картинки push не уходит. Повтор: `php artisan watchapps:send-weekly-best-watchface --force` или админка `POST /api/admin/notifications/weekly-best-watchface` (`force: true`).
- **Лучший циферблат месяца**: каждое **5-е число** в 12:00 МСК (`watchapps:send-monthly-best-watchface`) — лучший циферблат за **прошлый календарный месяц** (подтверждённые продажи с выручкой → скачивания → рейтинг → просмотры), те же каналы и требование к изображению. Повтор: artisan `--force` или `POST /api/admin/notifications/monthly-best-watchface`.
- **Подборка «Лучшие циферблаты месяца»**: каждое **1-е число** в 00:00 МСК (`watchapps:refresh-monthly-banner`) обновляет баннер `lucsie-ciferblaty-mesiaca` (топ по выручке за прошлый месяц, до 2 циферблатов на разработчика, активность 7 дней) и рассылает push + email + **Telegram** + **MAX** (боты `broadcast`).
- **Рассылка «Сборка»**: `php artisan watchapps:broadcast-sborka --test` — тест админу (push + email; Telegram/MAX в тесте не шлются). Без `--test` — push/email подписчикам, **broadcast** Telegram и **broadcast** MAX. `--only-max` — дослать только в MAX. Картинка: `storage/uploads/broadcasts/sborka-promo-user-v2-20260722.jpg`.
- **Рассылка «Обзоры»**: `php artisan watchapps:broadcast-showcases --test` — тест админу (push + email). Без `--test` — всем подписчикам push и email (**без** Telegram/MAX). Картинка: `storage/uploads/broadcasts/showcases-promo-20260915.jpg`. Пуш: заголовок «Новый раздел «Обзоры»», текст про фото/видео на реальных часах.
- **Локализация карточек**: название, описание, скриншоты и картинка push задаются по языкам (`watchface_translations`, `watchface_files.locale`). Каталог отдаёт текст и картинки по `X-Locale`. Страны показа и продажи выбираются группами: Россия и СНГ, Германия, Италия, Великобритания, Испания, Франция, США, Другие (`watchface_countries`). Циферблат виден только в выбранных рынках: без США его нет в США, без Германии — нет в Германии, и так далее. Страна посетителя для авторизованных — `users.country_code`, если пользователь её сохранил в «Личной информации»; пока поле пустое (старые аккаунты), витрина берёт регион устройства (`X-Country`) или IP (`CF-IPCountry`). При регистрации `country_code` **временно необязателен** (`POST /auth/register`) — старые клиенты без поля страны; смена — `PUT /auth/profile`. Рынок «Россия и СНГ» совпадает с Россией: показ во всех странах СНГ, язык русский, цена в рублях. По умолчанию у нового циферблата выбран этот рынок. В форме разработчика сначала выбираются рынки, затем показываются только языки этих рынков. Для каждого выбранного рынка обязателен перевод на соответствующем языке (Россия и СНГ — русский, Германия — немецкий, Италия — итальянский, Великобритания и США и «Другие» — английский, Испания — испанский, Франция — французский). Код `XO` означает остальные страны вне этих рынков. Разработчик вводит одну цену в `RUB`, `USD` или `EUR`; система конвертирует её по курсу ЦБ РФ и сохраняет `price` (₽), `price_usd`, `price_eur`. В каталоге и при покупке отдаются `price`, `discount_price` и `currency`: рубли для России и СНГ, евро для Германии/Италии/Франции/Испании/Великобритании, доллары США для США и остальных стран. Без страны посетителя показываются рубли. Для «других» стран язык по умолчанию — английский.
- **Версии приложений (телефон и Wear)**: `GET /api/app/version/check?version_code=&wear_version_code=&platform=android` — сравнение с `app_latest_version_code` и `wear_latest_version_code` из админки (`PUT /api/admin/app-version`). Часы публикуют свой `version_code` в Data Layer (`/app/version`); телефон передаёт его в `wear_version_code` при проверке.
- **In-App Messages**: CRUD в админке (`/api/admin/in-app-messages`, UI `/dev/admin/in-app-messages`); аудитория `all` | `auth` | `vip` | `self` (только текущий админ для теста, `target_user_id`); публичный `GET /api/in-app-messages/active` (auth опционален) и `POST /api/in-app-messages/{id}/event` (`viewed`|`cta`|`closed`, заголовок `X-Client-Id` для гостей) / `POST .../dismiss` (auth). Статистика в админке: отправлено (`delivered`), просмотрено, перешло (CTA), закрыло — уникально на пользователя/устройство. Android показывает модальное окно при старте (после диалога обновления, одно сообщение за процесс).
- **Переходы по каталогу**: публичный `POST /api/track/transition` пишет клики/открытия баннеров (подборок), категорий, разделов, циферблатов и кнопок Google Play (`target_type=app_store`, `target_key=header|footer`) в `catalog_transition_events`; сайт и Android шлют события; админ-отчёт `GET /api/admin/transitions?platform=…` и UI `/dev/admin/transitions` с вкладками «Приложение» / «Сайт». В отчёте — покупки после перехода на циферблат (атрибуция: тот же `user_id`, окно 24 ч после клика; гости без `user_id` не попадают в конверсию) и клики по «Скачать в Google Play».
- **Рассылка из админки** (`/dev/admin/broadcast`, секция «Рассылка»): `POST /api/admin/notifications/audience` (`audience=all|developers`, `title`, `body`, необязательные `url` и `image_url`). Задача `SendAdminAudienceBroadcastJob` (очередь `watchapps`). `all` — push подписчикам push/both, email подписчикам email/both с подтверждённой почтой и без отписки, колокольчик всем не заблокированным, группы Telegram/MAX/VK (боты `broadcast` и стена VK). `developers` — push и email разработчикам (без бана, без отписки от писем), колокольчик тем же разработчикам и боты отчётов Telegram/MAX (`sales`, чаты с `sales_reports_enabled`). Группы рассылки при этом не отправляются. Ссылка открывается из колокольчика и из push (`type=admin_broadcast`).
- **Рассылка «Выбор редакции»**: админка `/dev/admin/broadcast` — выбор любого опубликованного циферблата и ручная рассылка всем (push + email + Telegram broadcast + MAX broadcast). API: `GET /api/admin/broadcast-campaigns`, `GET /api/admin/broadcast-campaigns/{id}`, `POST /api/admin/broadcast-campaigns/editor-choice` (`watchface_id`). Кампании и события в таблицах `broadcast_campaigns` / `broadcast_campaign_events`. **Рассылка выполняется в фоне** через `SendEditorChoiceBroadcastJob` (таймаут 60 мин, очередь `watchapps`); нужен воркер: `pm2 start backend/ecosystem.config.cjs` (`watchapps-queue`). Очередь `watchapps` отделена от `default`. На кампанию — блокировка job; push/Telegram/MAX и email (по user_id) идемпотентны — повторный job не дублирует каналы. Статистика: сколько push-токенов и email, число чатов Telegram/MAX, взаимодействия `opened`/`clicked` (уникально на актёра). Трекинг: `POST /api/broadcast-campaigns/{id}/event` (`event`, `channel`, `X-Client-Id`); веб с `?campaign_id=` на странице циферблата и Android при клике по push.
- **Восстановление продаж из отчёта Тинькофф**: `php artisan watchapps:restore-sales-from-tinkoff-report /path/to/report.xls --from=2026-07-12 --to=2026-07-15` (dry-run). С флагом `--apply` создаёт/обновляет `watchface_sales` по строкам со статусом `Confirmed` и проставляет `restored_at`. Флаг `--create-missing-stubs` создаёт служебные заглушки отсутствующих `users` (email `restored-user-{id}@internal.watchapps`) и `watchfaces` (`status=draft`, `restored_at`, не в витрине) для обхода FK. Переопределение владельца заглушек — `config/restore.php` (`stub_watchface_developers`: `#802` → GENOME `#392`, `#805` → VYRON `#2091`; значение `unknown` — служебный аккаунт). Переназначение вручную: `php artisan watchapps:reassign-watchface-developer {watchfaceId} {developerId|unknown} --apply`. Заглушки циферблатов **видны владельцу** в Dev Console (`/dev/dashboard`); после заполнения карточки и публикации `restored_at` сбрасывается и циферблат снова попадает в каталог. Требуется Python 3 + `xlrd` на сервере. В консоли разработчика (`GET /dev/statistics`) восстановленные суммы **не показываются отдельно** — только итоговый месячный доход; для админов — колонка «Восстановлено» в `/dev/admin/developers/{id}`.
- **Резервное копирование БД**: каждый день в 02:30 МСК (`watchapps:backup-database`) — сжатый дамп MySQL в `/var/backups/watchapps/db/watchapps-YYYY-MM-DD.sql.gz`, хранение **14 дней** (`WATCHAPPS_BACKUP_RETENTION_DAYS`). Ручной запуск: `php artisan watchapps:backup-database`. Лог: `storage/logs/backup-database.log`.
- **Очистка temp компилятора**: ежедневно в 04:15 МСК удаляются каталоги старше 3 суток в `storage/app/watchface-constructor/compiler` (uploads не затрагиваются). Лог: `storage/logs/cleanup-compiler.log`. Профилактика диска: см. `docs/ops-disk.md`.
- **Ручная выдача циферблата пользователю**: админ UI `/dev/admin/grant-purchase` и API `POST /admin/purchases/grant` (`user_id`, `watchface_id`, `reason`) добавляют запись в «Мои покупки» с `is_admin_grant=true` (без выручки разработчику). Отзыв: `POST /admin/purchases/{sale}/revoke-grant`.

---

## Технологический стек

- **Framework**: Laravel 12
- **PHP**: 8.2+
- **Database**: SQLite (разработка), PostgreSQL/MySQL (production)
- **Authentication**: Laravel Sanctum (SPA authentication)
- **File Storage**: Laravel Filesystem
- **Mail**: Laravel Mail (SMTP)

---

## Установка и настройка

### Требования

- PHP 8.2+
- Composer
- SQLite (или PostgreSQL/MySQL)
- Расширения PHP: `pdo_sqlite`, `mbstring`, `openssl`, `tokenizer`, `xml`, `ctype`, `json`

### Установка

```bash
cd /var/www/watchapps/backend

# Установка зависимостей
composer install

# Копирование файла окружения
cp .env.example .env

# Генерация ключа приложения
php artisan key:generate
```

### Настройка .env

```env
APP_NAME=WatchApps
APP_ENV=local
APP_KEY=base64:...
APP_DEBUG=true
APP_URL=http://localhost:8000

# База данных (SQLite для разработки)
DB_CONNECTION=sqlite
DB_DATABASE=/var/www/watchapps/backend/database/database.sqlite

# Или PostgreSQL/MySQL для production
# DB_CONNECTION=pgsql
# DB_HOST=127.0.0.1
# DB_PORT=5432
# DB_DATABASE=watchapps
# DB_USERNAME=...
# DB_PASSWORD=...

# Sanctum для SPA
SANCTUM_STATEFUL_DOMAINS=localhost:3000,dev.watchapps.ru,watchapps.ru
SESSION_DOMAIN=.watchapps.ru

# Mail (для верификации email и восстановления пароля)
MAIL_MAILER=smtp
MAIL_HOST=smtp.mailtrap.io
MAIL_PORT=2525
MAIL_USERNAME=...
MAIL_PASSWORD=...
MAIL_ENCRYPTION=tls
MAIL_FROM_ADDRESS=noreply@watchapps.ru
MAIL_FROM_NAME="${APP_NAME}"

# CORS
CORS_ALLOWED_ORIGINS=http://localhost:3000,https://dev.watchapps.ru,https://watchapps.ru

# Telegram боты
TELEGRAM_SALES_BOT_TOKEN=...
TELEGRAM_SALES_BOT_USERNAME=watchapps_sales_bot
TELEGRAM_BOT_TOKEN=...
TELEGRAM_BOT_USERNAME=watchapps_post_bot
TELEGRAM_BOT_START_PAYLOAD=verify

# MAX боты
MAX_BROADCAST_BOT_TOKEN=...
MAX_SALES_BOT_TOKEN=...
MAX_SALES_BOT_USERNAME=watchapps_sales_bot
MAX_BOT_START_PAYLOAD=verify
# AWTRIX MQTT (брокер)
AWTRIX_MQTT_BROKER=mqtt.watchapps.ru
AWTRIX_MQTT_PORT=8883
AWTRIX_MQTT_TLS=true
AWTRIX_MQTT_TLS_VERIFY=true
AWTRIX_MQTT_CLIENT_ID_PREFIX=watchapps_
```

### Telegram webhooks

- Отчёты разработчиков (sales-бот): `POST https://watchapps.ru/api/telegram/webhook`
- Рассылки новинок/скидок (broadcast-бот): `POST https://watchapps.ru/api/telegram/broadcast-webhook`

Рекомендуется настроить два отдельных webhook с `allowed_updates` под нужный тип бота.

### AWTRIX MQTT (TC001/AWTRIX 3)

- Dev Console → экран **AWTRIX (MQTT)** генерирует `username/password/prefix`.
- Часы подписываются на MQTT брокер и получают пуши дохода.
- Команда: `php artisan watchapps:push-awtrix-income` (запускается по расписанию каждые 10 минут).
- В `bootstrap/app.php` стоит `->everyTenMinutes()->withoutOverlapping()`.

Важно: для работы расписания нужен cron **от пользователя `www-data`** (не root — иначе суточный `laravel-YYYY-MM-DD.log` создаётся от root и PHP-FPM не может писать → 500 на логине и других запросах с `Log::`):
```
* * * * * cd /var/www/watchapps/backend && php artisan schedule:run >> /dev/null 2>&1
```
(в crontab пользователя `www-data`: `sudo crontab -u www-data -e`). На production: `APP_DEBUG=false`. Канал `daily` в `config/logging.php` создаёт файлы с `permission` 0664.
- **Скидки на циферблаты**: раздел `GET /catalog/discounts` (сайт и Android) сортирует по **`discount_start_at` DESC** (свежие акции сверху), затем по `id`. Даты начала/конца из формы (только день) сохраняются как начало и **конец календарного дня по Москве**, чтобы скидка действовала включительно до выбранного дня и корректно снималась после него. По расписанию каждые 5 минут выполняется `watchapps:expire-discounts` — снимает завершённые скидки в БД, выставляет `last_discount_end_at`, инкрементирует `catalog:data_version` (сброс Redis-кеша списков каталога). При открытии карточки в Dev Console при сбросе скидки версия кеша тоже поднимается. Ключи `Cache::remember` в `CatalogController` включают эту версию. `PUT /dev/watchfaces/{id}` при уже установленной (активной/запланированной) скидке позволяет сохранять метаданные и загружать обновление WFF/APK: повторная отправка тех же дат скидки не считается изменением; кулдаун 30 дней проверяется только при установке **новой** скидки (по `last_discount_end_at`, без подстановки текущего `discount_end_at`). На редактировании при установке скидки две галочки: `discount_notify_groups` (Telegram, MAX, VK) и `discount_notify_subscribers` (push и email подписчикам разработчика и пользователям с циферблатом в избранном). По умолчанию обе включены. Отложенная скидка использует тот же выбор, когда её отправит `watchapps:notify-active-discounts`. Рассылка о скидке (email/push/Telegram/MAX/VK) — один раз на активацию: `NotificationService::notifyDiscountIfNotSent()` атомарно выставляет `discount_notified_at` до отправки; персональные уведомления уходят подписчикам разработчика и пользователям с циферблатом в избранном (`favorites`, без дублей); повторное сохранение карточки с теми же датами скидки не сбрасывает флаг. На редактировании в Dev Console новая картинка `push_notification` прикрепляется **до** `PUT` карточки, чтобы рассылка не ушла со старым изображением. Рассылка в **MAX**: картинка загружается один раз на все чаты, таймаут API 30 с (upload до 45 с), ошибка одного чата не рвёт остальные.

### Миграции

```bash
# Создание базы данных (если используете SQLite)
touch database/database.sqlite

# Запуск миграций
php artisan migrate

# Заполнение тестовыми данными (опционально)
php artisan db:seed
```

### Запуск сервера разработки

```bash
php artisan serve
# Сервер будет доступен на http://localhost:8000
```

---

## Структура проекта

```
backend/
├── app/
│   ├── Http/
│   │   ├── Controllers/          # Контроллеры API
│   │   │   ├── AuthController.php              # Аутентификация
│   │   │   ├── CatalogController.php           # Публичный каталог
│   │   │   ├── DeveloperOnboardingController.php # Onboarding разработчика
│   │   │   ├── PurchaseController.php          # Покупки
│   │   │   ├── UploadController.php            # Загрузка файлов
│   │   │   ├── WatchfaceController.php         # CRUD циферблатов
│   │   │   └── WatchfaceStatsController.php     # Статистика
│   │   └── Middleware/
│   │       ├── RoleMiddleware.php               # Проверка ролей
│   │       └── VerifyEmailMiddleware.php       # Проверка верификации
│   ├── Models/                  # Eloquent модели
│   │   ├── User.php
│   │   ├── UserRole.php
│   │   ├── Watchface.php
│   │   ├── WatchfaceFile.php
│   │   ├── Category.php
│   │   ├── Upload.php
│   │   └── ...
│   └── Services/
│       └── WatchfaceService.php
├── database/
│   ├── migrations/              # Миграции БД
│   └── seeders/                # Сидеры
├── routes/
│   └── api.php                  # API маршруты
├── storage/
│   └── app/
│       └── public/
│           └── uploads/        # Загруженные файлы
└── config/
    ├── sanctum.php              # Конфигурация Sanctum
    └── cors.php                 # Конфигурация CORS
```

---

## API эндпоинты

### Базовый URL

- **Development**: `http://localhost:8000/api`
- **Production**: `https://dev.watchapps.ru/api`

### Публичные эндпоинты (без авторизации)

#### Аутентификация

```
GET  /sanctum/csrf-cookie          # Получить CSRF cookie для SPA
POST /auth/register                # Регистрация пользователя или разработчика (`country_code` ISO 3166-1 alpha-2 временно необязателен — совместимость со старыми клиентами)
POST /auth/login                   # Вход в систему
POST /auth/check-email             # Проверка email на уникальность
POST /auth/forgot-password         # Запрос восстановления пароля
POST /auth/reset-password          # Сброс пароля с токеном
GET  /auth/verify/{token}         # Подтверждение email (JSON при Accept: application/json; иначе 302 на /verify-email)
```

#### Каталог

```
GET /catalog/categories?type=watchface  # Категории витрины (type: watchface/app/game, type=all — все)
GET /catalog/home                  # Агрегат главной (?limit=): categories/top/new/discounts/free/developers/banners/showcases за один запрос (Redis, версия баннеров в ключе — порядок подборок обновляется сразу)
GET /catalog/top                   # Топ: purchase-score + на 1-й стр. слоты новизны (поз. 7,9);
                                   # категории: ?exclude_ids= для дедупа с топом на главной
                                   # баннеры: если у подборки включено shuffle_daily — порядок перемешивается раз в сутки
                                   # скидки: продажи во время акции + бонус свежей скидки
                                   # бесплатные: затухающие скачивания + новизна
                                   # homepage + popular(page1): 70/30 popular+latest, свежие вплетены равномерно

GET /catalog/new                   # Новые циферблаты (?page=&limit=, по умолчанию limit=200)
GET /catalog/discounts             # Циферблаты со скидкой (?page=&limit=)
GET /catalog/free                  # Бесплатные (?page=&limit=)
GET /catalog/category/{slug}       # Циферблаты по категории (?page=&limit=; free/top/new/discounts — те же хендлеры)
GET /catalog/banner/{slug}         # Подборка: ?page=&limit= (без limit — весь список; при shuffle_daily — суточное перемешивание; watchfaces_count — полный счётчик)
GET /watchface/{slug}              # Информация о циферблате (при открытии карточки просроченная скидка снимается в БД; раздел «Скидки» отдаёт только `hasActiveDiscount()`; поля `likes_count`, `liked`)
GET /watchfaces/{id}/likes         # Публичный счётчик лайков (`likes_count`; при Sanctum — ещё `liked`)
GET /developer/{id}/watchfaces     # Циферблаты разработчика + профиль (`subscribers_count` — число подписчиков)
```

Файлы циферблата: тип `aod_screenshot` — необязательные скриншоты Always On Display (до 6); reorder — `POST /dev/watchfaces/{id}/aod-screenshots/reorder`.

Извлечение медиа из пакета: `POST /upload/extract-watchface-assets` (`upload_id`) — достаёт из WFF/APK иконку (`preview_circular.png` / `preview.png` / `screenshot.png` → PNG 512×512) и лучший AOD-ассет (`*aod*` / `*ambient*`, без заглушек `aod_no` / `bgaod` → PNG 450×450). Dev Console при загрузке APK подставляет их, только если поля ещё пустые (можно заменить вручную).

#### Лайки циферблатов (auth:sanctum, кроме публичного счётчика)

```
GET    /watchfaces/{id}/like         # Статус: { liked, likes_count }
POST   /watchfaces/{id}/like         # Поставить лайк
DELETE /watchfaces/{id}/like         # Снять лайк
POST   /watchfaces/{id}/like/toggle  # Переключить лайк
```

#### Обзоры (UGC: фото/видео установленных циферблатов)

Публиковать может пользователь с активной покупкой (`WatchfaceSale::active`) или разработчик своих циферблатов (без покупки). Один файл: фото (JPEG/PNG/WebP) или видео ≤ 6 с без звука (MP4/WebM/MOV, до 20 МБ на загрузке). При создании обзора файл принимается быстро (`purpose=showcase` на `/upload` — без Intervention). Клиенты (Android 4.1.130+: сжатие видео ≤720p H.264 + mute/trim; 4.1.129+ фото JPEG ≤1080) нормализуют медиа до аплоада; на сервере `ShowcaseMediaOptimizeService` в лёгком режиме делает только превью/poster (JPEG 1200×630 `*_tg_share.jpg` в `/storage` для OG; шаринг `шаринг `/showcases/{id}` (OG краулерам); Для TelegramBot nginx отдаёт `/showcases/{id}` через Laravel OG (без `Cache-Control: no-store`); `og:image` — wsrv.nl.  алиасы `/t/{id}` остаются; `og:image` через `wsrv.nl` (Telegram не скачивает прямые URL watchapps.ru); OG как website+summary_large_image (не player); запасной `/api/showcases/{id}/og-image`), если файл уже готов. Иначе — полная optimize (trim по `trim_start`/`trim_end`, WebP/H.264, mute). Уведомления модерации + prune — в `ProcessShowcaseMediaJob`. При ошибке optimize обзор помечается `rejected`. Автору уходит FCM-push: `showcase_approved` (тап → `/showcases/{id}`) или `showcase_rejected` (тап → «Мои обзоры»). При лайке/комментарии автору обзора — `showcase_like` / `showcase_comment` (если `notify_showcase_engagement`); при **ответе на комментарий** автору родительского комментария — `showcase_comment_reply` (тап → обзор + комментарии с фокусом на ответ: `comment_id`, `parent_comment_id`, `open_comments=1`); при одобрении обзора разработчику циферблата — `watchface_showcase` (если `notify_watchface_showcase`, настройка только у developer/admin). Комментарии: корневые сверху вниз (старые→новые), ответы вложены так же (`parent_id`); если ответов больше 2 — на клиентах сворачиваются. Настройки: `GET/PUT /auth/notification-settings`. Статусы: `pending` → `approved` | `rejected`. В ленте только `approved`. Сортировка `sort=popular` — score: затухающие лайки (полураспад 36 ч) + бонус новизны `2/(age_h+12)^0.8` + `0.15*ln(1+likes_count)` (затем `id`); `latest` — по id. В ответе: `views_count` (уникальный просмотр раз в 6 ч на user/IP через `POST /showcases/{id}/view` и при `GET /showcases/{id}`). В `watchface` ответа: `icon`, `brand` (бренд разработчика). **Главная** и **Популярные** (1-я стр.): `GET /showcases/homepage` и `sort=popular` — 70% popular-score + 30% latest (≤14 дн.), без дублей, свежие вплетены равномерно; со 2-й страницы `sort=popular` идёт по popular-score и не повторяет обзоры первой страницы; флаг `homepage_showcases_enabled` в AppSetting, переключатель в `/dev/admin/showcases` (`GET/PUT /admin/showcases/settings`). Премодерация — sales-боты **MAX** и Telegram: админам уходит медиа (в MAX — фото/видео через upload-token) с кнопками «Одобрить» / «Отклонить»; после approve/reject сообщения в ботах удаляются (`showcase_moderation_messages`). В MAX — `message_callback` на `/api/max/sales-webhook`, в Telegram — polling/webhook. Также страница админки `/dev/admin/showcases`. Хранятся только последние 100 обзоров (`ShowcaseRetentionService`); записи `pending` на модерации не удаляются.

```
GET    /showcases                              # Лента approved (?sort=latest|popular, ?watchface_id=, пагинация)
                                               # popular = score: затухающие лайки (полураспад 36 ч)
                                               #          + бонус новизны + 0.15*ln(1+likes_count)
GET    /showcases/{id}                         # Карточка (pending/rejected — только автор/админ); засчитывает просмотр
POST   /showcases/{id}/view                    # Засчитать просмотр (debounce 6 ч на user/IP; ответ: views_count)
GET    /showcases/{id}/comments                # Корневые ASC + replies ASC (?per_page=)
POST   /showcases/{id}/comments                # Комментарий/ответ (body, parent_id?)
PUT    /showcases/{id}/comments/{commentId}    # Редактировать свой комментарий (body)
DELETE /showcases/{id}/comments/{commentId}    # Удалить (корень — вместе с ответами)

# admin (auth:sanctum + role:admin) — UI: /dev/admin/showcases
GET    /admin/showcases                        # Список (?status=pending|approved|rejected, пагинация, counts)
POST   /admin/showcases/{id}/approve           # Одобрить (pending)
POST   /admin/showcases/{id}/reject            # Отклонить (pending, body: reason?)
DELETE /admin/showcases/{id}                   # Удалить обзор
GET    /admin/showcases/{id}/comments          # Комментарии обзора
DELETE /admin/showcases/{id}/comments/{commentId} # Удалить комментарий
```

#### Статистика (публичное логирование)

```
POST /watchface/{id}/log/view      # Логирование просмотра
POST /watchface/{id}/log/click     # Логирование клика
POST /track/transition             # Переход по каталогу (click|open → banner|category|watchface|catalog_section|app_store|…)
```

Тело `POST /track/transition`: `event` (`click`|`open`), `target_type`, `target_id` и/или `target_key`, опционально `source_type`/`source_id`/`source_key`, `platform` (`web`|`android`). События в таблице `catalog_transition_events`. Админ-отчёт: `GET /admin/transitions?period_days=7|30|90|365` (UI `/dev/admin/transitions`).

#### Telegram webhooks

```
POST /telegram/webhook             # Бот отчётов разработчиков (sales)
POST /telegram/broadcast-webhook   # Бот рассылок (новинки/скидки)
```

### Защищенные эндпоинты (требуют авторизации)

#### Общие (для всех авторизованных)

```
GET  /auth/user                    # Информация о текущем пользователе (`country_code`)
PUT  /auth/profile                 # Имя, email, страна (`country_code`)
POST /auth/logout                  # Выход из системы
POST /auth/send-verification      # Отправить письмо верификации
```

#### Onboarding разработчика (требует роль `developer`)

```
GET  /dev/onboarding               # Получить данные onboarding (`country_code`)
PUT  /dev/onboarding               # Обновить данные onboarding (имя, email, страна, бренд)
POST /dev/onboarding/complete      # Завершить onboarding (страна обязательна)
POST /dev/onboarding/telegram/subscription    # Подписаться на отчёты в Telegram
DELETE /dev/onboarding/telegram/subscription  # Отписаться от отчётов в Telegram
```

### Эндпоинты для верифицированных пользователей

#### Загрузка файлов

```
POST /upload                       # Загрузить файл (конструктор: purpose=hand|hand_other → PNG 450/150; purpose=icon → PNG 50×50 transparent)
GET  /uploads                      # Список загруженных файлов
```

#### Конструктор циферблатов (личные сборки)

```
GET    /constructor/assets             # Каталог готовых ассетов (?type=)
GET    /constructor/works              # Список «Мои работы»
POST   /constructor/works              # Создать/обновить (id?, name, design)
GET    /constructor/works/{id}         # Загрузить работу с design
DELETE /constructor/works/{id}         # Удалить
POST   /constructor/works/{id}/compile # Собрать WFF/APK → watchface_id, wff_url
GET    /vip/subscription               # Статус VIP + plans (month 100 ₽, year 840 ₽ (−30% от 1200))
POST   /vip/subscribe                  # Init Recurrent (consent=true, plan=month|year) → payment_url
POST   /vip/cancel                     # Отмена автопродления в конце периода
POST   /vip/resume                     # Снять флаг отмены до конца периода
```

Админ CRUD ассетов: `GET/POST /admin/constructor-assets`, `PUT/DELETE /admin/constructor-assets/{id}` (`role:admin`). Поле `requires_vip` — доступ всем или только VIP.  
Документация: [docs/watchface-constructor.md](../docs/watchface-constructor.md).

#### Покупки

```
GET  /user/bonus                   # Текущий бонусный баланс и настройки программы
GET  /user/bonus/history           # История бонусных операций (ledger)
GET  /products/{id}/bonus-preview  # Превью списания бонусов для товара
POST /purchase                     # Покупка циферблата (поддерживает use_bonus_points)
POST /payments/tinkoff/confirm     # Подтверждение покупки по order_id (fallback)
POST /payments/tinkoff/refund      # Ручной возврат с запуском bonus-refund flow
```

### Dev Console (требует `verified` + `role:developer`)

#### Покупки разработчика

```
GET  /dev/purchases                      # Список продаж циферблатов разработчика (по месяцам)
POST /dev/purchases/{sale}/refund        # Возврат платной покупки (reason, confirm, confirm_phrase=ВОЗВРАТ)
```

`GET /dev/purchases` отдаёт все продажи сразу, сгруппированные по месяцам. В списке используется только сохранённый `order_id` (без LIKE по `tinkoff_callbacks`) — иначе у разработчиков с сотнями бесплатных покупок запрос уходит в таймаут. Подтягивание `order_id` из колбэков Тинькофф выполняется только при `refund`.

#### Управление циферблатами

```
GET    /dev/watchfaces             # Список циферблатов разработчика
POST   /dev/watchfaces             # Создать циферблат
GET    /dev/watchfaces/{id}        # Получить циферблат
PUT    /dev/watchfaces/{id}        # Обновить циферблат
DELETE /dev/watchfaces/{id}        # Удалить циферблат
GET    /dev/exchange-rates         # Курсы USD/EUR к рублю (ЦБ РФ)
POST   /dev/watchfaces/{id}/publish      # Опубликовать
POST   /dev/watchfaces/{id}/unpublish    # Снять с публикации
```

Ответ `GET /dev/watchfaces`: для каждого элемента добавляется `has_upcoming_or_active_discount` (true, если период скидки по Москве ещё не закончился — активная или запланированная; при загрузке списка просроченные скидки снимаются в БД). Ответ `GET /dev/watchfaces/{id}` дополнительно содержит `has_active_discount` (идёт ли скидка прямо сейчас) и `has_upcoming_or_active_discount`. На создании и редактировании можно задать `translations` (`ru|en|de|it|es|fr` → `title`, `description`), `countries` (рынки: Россия и СНГ, DE, IT, GB, ES, FR, US; `XO` = другие страны; пустой список = весь мир; по умолчанию при создании — СНГ). Для выбранных рынков обязательны название и описание на соответствующем языке. Курсы для превью: `GET /dev/exchange-rates` (ЦБ РФ, кеш 6 часов). Скриншоты и `push_notification` принимают `locale`. Публичный каталог читает язык из `X-Locale` / `Accept-Language` / `?lang=`, страну посетителя из `X-Country` (регион телефона/браузера), затем `CF-IPCountry` (IP, если клиент не прислал регион) и `?country=` (для отладки). Циферблат без выбранного рынка страны в этой стране не показывается. Без указанного языка показывается язык рынка (для «других» стран — английский, затем русский). Без стран в списке циферблат виден и продаётся везде. Посетитель видит цену в ₽ (Россия и СНГ), € (Германия, Италия, Франция, Испания, Великобритания) или $ (США и остальные страны). Без страны посетителя каталог и цена как у России и СНГ. Скидка в процентах применяется к локальной валюте. Бонусы списываются только при оплате в рублях. Для не-RUB Тинькофф Init получает `Currency` (ISO 4217 numeric) и сумму в минорных единицах валюты.

#### Управление файлами циферблатов

```
POST   /dev/watchfaces/{id}/files        # Прикрепить файлы
POST   /dev/watchfaces/{watchfaceId}/files/{fileId}/replace  # Заменить файл
DELETE /dev/watchfaces/{watchfaceId}/files/{fileId}        # Удалить файл
```

#### Статистика

```
GET /dev/watchfaces/{id}/stats     # Статистика циферблата
```

### Админ-панель (роль `admin`)

Административные эндпоинты позволяют модерировать контент платформы, статистику и вручную управлять подборками категорий.

```
GET    /admin/dashboard                    # Итоги, продажи текущего месяца против прошлого (`sales_comparison`; в подсказке графика — сумма с 1-го числа по выбранный день в обоих месяцах) и ряды за `period_days`: регистрации (`users_daily`), новые циферблаты (`watchfaces_daily`), активные пользователи (`active_users`: график по авторизованным переходам в каталоге и число устройств приложения за сутки / 7 / 30 дней)
GET    /admin/transitions                  # Статистика переходов (?period_days=7|30|90|365&platform=web|android|all): баннеры, категории, разделы, циферблаты, app_store (шапка/подвал)

GET    /admin/developers                   # Поиск и модерация разработчиков (в ответе есть country_code)
GET    /admin/developers/{id}              # Карточка разработчика (включая country_code из заявки)
POST   /admin/developers/{id}/verify       # Подтвердить разработчика
POST   /admin/developers/{id}/ban          # Заблокировать разработчика
POST   /admin/developers/{id}/unban        # Разблокировать
POST   /admin/developers/{id}/revenue/paid # Отметить выплату дохода за месяц (body: month_key YYYY-MM); при первой отметке за месяц — email + Telegram/MAX sales-боты

GET    /admin/users                        # Список пользователей (в т.ч. is_vip)
POST   /admin/users                        # Создать блогера
POST   /admin/users/{id}/ban               # Заблокировать пользователя
POST   /admin/users/{id}/unban             # Разблокировать
POST   /admin/users/{id}/vip               # Включить/выключить VIP (body: enabled)
POST   /admin/me/vip                       # Включить/выключить VIP у текущего админа (body: enabled); бессрочно при enabled=true
GET    /admin/vip-subscriptions            # Список VIP-оплат (месяцы, поиск); поля cancel_at_period_end, will_auto_renew, auto_renewal_label — видно, у кого включено автопродление
POST   /admin/vip-subscriptions/{id}/refund # Возврат VIP (T‑Bank) + немедленное отключение доступа
DELETE /admin/users/{id}                   # Удалить пользователя

GET    /admin/watchfaces                   # Просмотр/поиск циферблатов (при выдаче списка снимаются просроченные скидки в БД)
POST   /admin/watchfaces/{id}/approve      # Опубликовать/вернуть
POST   /admin/watchfaces/{id}/ban          # Заблокировать
POST   /admin/watchfaces/{id}/unban        # Снять блокировку
POST   /admin/watchfaces/{id}/grant-admin-purchase  # Добавить циферблат в «Мои покупки» текущего админа
DELETE /admin/watchfaces/{id}/grant-admin-purchase  # Убрать из «Моих покупок» текущего админа

GET    /admin/purchases                    # Список всех покупок (в т.ч. вручную выданных)
POST   /admin/purchases/grant              # Выдать циферблат пользователю в «Мои покупки» (body: user_id, watchface_id, reason); is_admin_grant, без выручки разработчику
POST   /admin/purchases/{sale}/revoke-grant # Отозвать вручную выданный доступ (body: reason)
POST   /admin/purchases/{sale}/refund      # Возврат платной покупки через Тинькофф

GET    /admin/categories                   # Список категорий с привязанными циферблатами
POST   /admin/categories                   # Создать категорию (name/slug/type)
PUT    /admin/categories/{id}              # Переименовать/изменить slug/type
DELETE /admin/categories/{id}              # Удалить пустую категорию
POST   /admin/categories/reorder           # Обновить порядок категорий
POST   /admin/categories/{id}/watchfaces   # Прикрепить циферблат к категории
POST   /admin/categories/{id}/watchfaces/reorder  # Изменить порядок внутри категории
DELETE /admin/categories/{id}/watchfaces/{watchfaceId} # Удалить привязку
```

---

## Аутентификация

### Laravel Sanctum SPA Authentication

Backend использует Laravel Sanctum для аутентификации SPA (Single Page Application).

#### Процесс аутентификации:

1. **Получение CSRF cookie** (перед первым запросом):
   ```
   GET /api/sanctum/csrf-cookie
   ```

2. **Вход в систему**:
   ```
   POST /api/auth/login
   Content-Type: application/json
   
   {
     "email": "user@example.com",
     "password": "password123",
     "remember": true
   }
   ```

   Ответ:
   ```json
   {
     "token": "1|abc123...",
     "user": {
       "id": 1,
       "name": "Иван Иванов",
       "email": "user@example.com",
       "roles": ["user", "developer"],
       "primary_role": "developer",
       "email_verified_at": "2025-01-01T00:00:00.000000Z",
       "onboarding_completed": true
     }
   }
   ```

3. **Использование токена**:
   Все последующие запросы должны включать токен в заголовке:
   ```
   Authorization: Bearer 1|abc123...
   ```

#### Выход из системы

```
POST /api/auth/logout
Authorization: Bearer {token}
```

### Email верификация

1. После регистрации пользователь получает письмо с токеном (`EmailVerificationService`; повторная отправка — не чаще 1 раза в 60 сек)
2. Если письмо не ушло (например, исчерпан дневной лимит SMTP reg.ru), API возвращает `verification_email_sent: false` и текст в `verification_email_message`
3. Переход по ссылке из письма ведёт на `/verify-email?token=...`; фронт вызывает `GET /api/auth/verify/{token}` с `Accept: application/json`
4. Успех: `{ "status": "success", "code": "verified" }` и запись `email_verified_at`; ошибка: HTTP 400 + `code=invalid_token|expired_token`
5. Прямой переход по API без JSON по-прежнему редиректит на `/verify-email?success=...` или `?error=...`
6. До верификации некоторые функции недоступны (покупки, загрузка файлов)

**Важно:** массовые рассылки (скидки, «Выбор редакции») и письма подтверждения идут через один SMTP `mail.hosting.reg.ru` с дневным лимитом (~3000–5000). Большая маркетинговая рассылка может временно блокировать verification-письма до сброса лимита.

**Доставляемость (Mail.ru):** исходящие письма дополняются заголовками `List-Id` / `List-Unsubscribe` / `Reply-To` (`ImproveOutboundMailHeaders`). Для попадания во «Входящие» на Mail.ru нужны строгий DMARC, корректный SPF и домен в [Postmaster](https://postmaster.mail.ru/) — см. `docs/mail-deliverability-mailru.md`.

### Восстановление пароля

1. Пользователь запрашивает восстановление:
   ```
   POST /api/auth/forgot-password
   {
     "email": "user@example.com"
   }
   ```

2. Получает письмо с токеном восстановления

3. Сбрасывает пароль:
   ```
   POST /api/auth/reset-password
   {
     "email": "user@example.com",
     "token": "reset-token",
     "password": "newpassword123",
     "password_confirmation": "newpassword123"
   }
   ```

---

## Роли и права доступа

### Роли пользователей

- **user** — обычный пользователь (может покупать циферблаты)
- **developer** — разработчик (может загружать и управлять циферблатами)
- **admin** — администратор (полный доступ)

### Многоролевая система

Один пользователь может иметь несколько ролей одновременно. Приоритет ролей: `admin` > `developer` > `user`.

### Middleware

#### `auth:sanctum`
Проверяет наличие валидного токена авторизации.

#### `verified`
Проверяет, что email пользователя верифицирован (`email_verified_at` не null).

#### `role:developer`
Проверяет, что у пользователя есть роль `developer`.

### Примеры использования

```php
// Требует авторизации
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/auth/user', [AuthController::class, 'user']);
});

// Требует авторизации + верификации
Route::middleware(['auth:sanctum', 'verified'])->group(function () {
    Route::post('/upload', [UploadController::class, 'store']);
});

// Требует авторизации + роль developer
Route::middleware(['auth:sanctum', 'role:developer'])->group(function () {
    Route::get('/dev/onboarding', [DeveloperOnboardingController::class, 'show']);
});

// Требует авторизации + верификации + роль developer
Route::middleware(['auth:sanctum', 'verified', 'role:developer'])->group(function () {
    Route::get('/dev/watchfaces', [WatchfaceController::class, 'index']);
});
```

---

## База данных

### Основные таблицы

#### `users`
Хранит информацию о пользователях.

**Поля**:
- `id` — ID пользователя
- `name` — Имя
- `email` — Email (уникальный)
- `password` — Хеш пароля
- `email_verified_at` — Дата верификации email
- `brand_name` — Название бренда (для разработчиков)
- `logo_upload_id` — ID загруженного логотипа
- `onboarding_completed` — Завершен ли onboarding
- `created_at`, `updated_at`

#### `user_roles`
Хранит роли пользователей (многоролевая система).

**Поля**:
- `id` — ID записи
- `user_id` — ID пользователя
- `role` — Роль (user, developer, admin)
- `created_at`, `updated_at`

#### `watchfaces`
Хранит информацию о циферблатах.

**Поля**:
- `id` — ID циферблата
- `developer_id` — ID разработчика
- `title` — Название (язык по умолчанию, обычно RU)
- `slug` — URL-friendly идентификатор
- `description` — Описание (язык по умолчанию)
- `price` — Цена в рублях (для витрины РФ/СНГ и внутренней логики)
- `price_currency` — Валюта, в которой разработчик ввёл цену (`RUB`, `USD`, `EUR`)
- `price_input` — Сумма, которую ввёл разработчик
- `price_usd`, `price_eur` — Сконвертированные цены для магазина
- `discount_price` — Цена со скидкой
- `discount_end_at` — Дата окончания скидки
- `is_free` — Бесплатный ли
- `version` — Версия
- `type` — Тип (watchface, app)
- `status` — Статус (draft, published)
- `created_at`, `updated_at`

#### `watchface_translations`
Переводы названия и описания циферблата.

**Поля**:
- `watchface_id` — ID циферблата
- `locale` — `ru`, `en`, `de`, `it`, `es`, `fr`
- `title`, `description`

#### `watchface_countries`
Страны показа и продажи. Пустая таблица для циферблата = виден и продаётся во всём мире. Форма разработчика сначала спрашивает рынки (по умолчанию «Россия и СНГ»), затем показывает только соответствующие языки карточки; сохраняются коды СНГ (`RU`, `BY`, `KZ` и др.), `DE`, `IT`, `GB`, `ES`, `FR`, `US` и служебный `XO` («другие» страны вне этих рынков). Рынок «Россия и СНГ» — это один рынок с Россией: показ в странах СНГ, русский язык и рубли.

**Поля**:
- `watchface_id` — ID циферблата
- `country_code` — ISO 3166-1 alpha-2

#### `watchface_prices`
Устаревшая таблица ручных цен по странам. Новые сохранения её больше не заполняют: витрина берёт `watchfaces.price` / `price_usd` / `price_eur`.

#### `watchface_files`
Связывает циферблаты с загруженными файлами (APK).

**Поля**:
- `id` — ID файла
- `watchface_id` — ID циферблата
- `upload_id` — ID загруженного файла
- `type` — Тип файла (`icon`, `screenshot`, `push_notification`, `wff`, …)
- `locale` — Язык для `screenshot` и `push_notification` (nullable = запасной вариант)
- `sort_order` — Порядок

#### `uploads`
Хранит информацию о загруженных файлах.

**Поля**:
- `id` — ID загрузки
- `filename` — Имя файла на диске
- `original_name` — Оригинальное имя файла
- `mime` — MIME тип
- `size` — Размер файла
- `user_id` — ID пользователя, загрузившего файл
- `created_at`, `updated_at`

#### `watchface_views`
Логирует просмотры циферблатов.

**Поля**:
- `id` — ID записи
- `watchface_id` — ID циферблата
- `ip_address` — IP адрес
- `user_agent` — User Agent
- `created_at`

#### `watchface_clicks`
Логирует клики по циферблатам.

**Поля**:
- `id` — ID записи
- `watchface_id` — ID циферблата
- `ip_address` — IP адрес
- `user_agent` — User Agent
- `created_at`

#### `watchface_sales`
Хранит информацию о покупках.

**Поля**:
- `id` — ID продажи
- `watchface_id` — ID циферблата
- `user_id` — ID покупателя
- `price` — Цена покупки
- `created_at`

#### `categories`
Категории циферблатов.

**Поля**:
- `id` — ID категории
- `name` — Название
- `slug` — URL-friendly идентификатор
- `type` — Тип витрины (`watchface`, `app`, `game`)
- `sort_order` — Порядок сортировки
- `created_at`, `updated_at`

#### `watchface_category`
Промежуточная таблица для связи «многие-ко-многим» между категориями и циферблатами.

**Поля**:
- `id`
- `watchface_id`
- `category_id`
- `position` — ручной порядок внутри категории (используется витриной и админкой)

#### `email_verification_tokens`
Токены для верификации email.

**Поля**:
- `id` — ID токена
- `user_id` — ID пользователя
- `token` — Токен верификации
- `expires_at` — Дата истечения
- `created_at`

### Связи

- `User` → `UserRole` (один ко многим)
- `User` → `Watchface` (один ко многим, через `developer_id`)
- `User` → `Upload` (один ко многим)
- `Watchface` → `WatchfaceFile` (один ко многим)
- `Watchface` → `Category` (многие ко многим)
- `Watchface` → `WatchfaceView` (один ко многим)
- `Watchface` → `WatchfaceClick` (один ко многим)
- `Watchface` → `WatchfaceSale` (один ко многим)

---

## Загрузка файлов

### Хранение файлов

Файлы хранятся в `storage/app/public/uploads/`. Для доступа к файлам через HTTP используется симлинк:

```bash
php artisan storage:link
```

Это создаст симлинк `public/storage` → `storage/app/public`.

### URL файлов

URL файлов генерируются динамически с учетом окружения:

- **Development**: `http://localhost:8000/storage/uploads/{filename}`
- **Production**: `https://dev.watchapps.ru/storage/uploads/{filename}`

Контроллеры (`UploadController`, `DeveloperOnboardingController`) автоматически определяют правильный протокол и домен на основе заголовков запроса.

### Загрузка файла

```
POST /api/upload
Authorization: Bearer {token}
Content-Type: multipart/form-data

file: [binary]
```

Ответ:
```json
{
  "id": 1,
  "filename": "abc123.jpg",
  "original_name": "logo.jpg",
  "mime": "image/jpeg",
  "size": 12345,
  "url": "https://dev.watchapps.ru/storage/uploads/abc123.jpg",
  "created_at": "2025-01-01T00:00:00.000000Z"
}
```

---

## Развертывание

### Production окружение

#### 1. Настройка .env

```env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://dev.watchapps.ru

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=watchapps
DB_USERNAME=...
DB_PASSWORD=...

SANCTUM_STATEFUL_DOMAINS=dev.watchapps.ru,watchapps.ru
SESSION_DOMAIN=.watchapps.ru

MAIL_MAILER=smtp
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_USERNAME=...
MAIL_PASSWORD=...
MAIL_FROM_ADDRESS=noreply@watchapps.ru
MAIL_FROM_NAME="WatchApps"
```

#### 2. Оптимизация

```bash
# Кэширование конфигурации
php artisan config:cache

# Кэширование маршрутов
php artisan route:cache

# Кэширование представлений
php artisan view:cache

# Оптимизация автозагрузки
composer install --optimize-autoloader --no-dev
```

#### 3. Запуск сервера

```bash
# Через systemd service (рекомендуется)
# Создать файл /etc/systemd/system/watchapps-backend.service
```

Пример systemd service:

```ini
[Unit]
Description=WatchApps Laravel Backend
After=network.target

[Service]
Type=simple
User=www-data
WorkingDirectory=/var/www/watchapps/backend
ExecStart=/usr/bin/php artisan serve --host=127.0.0.1 --port=8000
Restart=always

[Install]
WantedBy=multi-user.target
```

#### 4. Nginx конфигурация

На проде `/api` идёт в php-fpm (не в `artisan serve`). Обязательно задайте лимит тела запроса — иначе загрузки обзоров/WFF получают **HTTP 413** (дефолт nginx ≈ 1M):

```nginx
# /etc/nginx/conf.d/watchapps.conf и api.watchapps.ru.conf
client_max_body_size 100M;

location ^~ /api {
    client_max_body_size 100M;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME /var/www/watchapps/backend/public/index.php;
    fastcgi_param SCRIPT_NAME /index.php;
    fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    fastcgi_read_timeout 300;
    fastcgi_send_timeout 300;
}
```

PHP уже допускает до 100M (`upload_max_filesize` / `post_max_size`). Лимит приложения для видео обзора — 20 МБ / 6 сек.

**Telegram sales-бот и кнопки модерации обзоров:** если сервер может обратиться к Bot API напрямую, а входящий webhook от Telegram даёт `Connection timed out`, включите polling:

```
TELEGRAM_SALES_USE_POLLING=true
```

Тогда `watchapps:heal-telegram` снимает webhook, а каждую минуту `watchapps:poll-telegram-sales` забирает `callback_query` (Одобрить/Отклонить) через Bot API.

---

## Полезные команды

### Миграции

```bash
# Создать новую миграцию
php artisan make:migration create_example_table

# Запустить миграции
php artisan migrate

# Откатить последнюю миграцию
php artisan migrate:rollback

# Откатить все миграции
php artisan migrate:reset

# Пересоздать базу данных
php artisan migrate:fresh
```

### Очистка кэша

```bash
# Очистить все кэши
php artisan optimize:clear

# Или по отдельности
php artisan config:clear
php artisan cache:clear
php artisan route:clear
php artisan view:clear
```

### Работа с пользователями

```bash
# Создать пользователя через tinker
php artisan tinker
>>> User::create([
    'name' => 'Test User',
    'email' => 'test@example.com',
    'password' => Hash::make('password123')
]);

# Добавить роль пользователю
>>> $user = User::find(1);
>>> $user->roles()->create(['role' => 'developer']);

# Удалить всех пользователей
php artisan tinker --execute="DB::table('user_roles')->delete(); DB::table('users')->delete();"
```

### Логи

```bash
# Просмотр логов в реальном времени
php artisan pail

# Или через tail
tail -f storage/logs/laravel.log
```

---

## Troubleshooting

### Проблемы с аутентификацией

1. **401 Unauthorized на всех запросах**
   - Проверьте, что токен отправляется в заголовке `Authorization: Bearer {token}`
   - Проверьте, что CSRF cookie получена перед первым запросом
   - Проверьте настройки `SANCTUM_STATEFUL_DOMAINS` в `.env`

2. **CORS ошибки**
   - Проверьте настройки в `config/cors.php`
   - Убедитесь, что домен фронтенда добавлен в `CORS_ALLOWED_ORIGINS`

### Проблемы с загрузкой файлов

1. **403 Forbidden при загрузке**
   - Проверьте, что пользователь верифицирован (`verified` middleware)
   - Проверьте права доступа к директории `storage/app/public/uploads`

2. **Файлы не доступны через HTTP**
   - Убедитесь, что создан симлинк: `php artisan storage:link`
   - Проверьте права доступа к `public/storage`

### Проблемы с базой данных

1. **SQLite: database is locked**
   - Убедитесь, что только один процесс использует базу данных
   - Проверьте права доступа к файлу базы данных

2. **Миграции не применяются**
   - Проверьте подключение к базе данных в `.env`
   - Убедитесь, что файл базы данных существует (для SQLite)

---

## Дополнительная документация

- [ARCHITECTURE.md](./ARCHITECTURE.md) — Архитектура backend
- [BACKEND_API.md](./BACKEND_API.md) — Подробная документация API
- [DATABASE_SCHEMA.md](./DATABASE_SCHEMA.md) — Схема базы данных
- [INSTALLATION.md](./INSTALLATION.md) — Детальная инструкция по установке
- [ROADMAP.md](./ROADMAP.md) — План развития

---

**Последнее обновление**: 2026-03-07
