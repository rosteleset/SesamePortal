# SesamePortal Internal HTML Endpoints

Внутренний документ для сопровождения browser UI. Эти routes существуют в
Portal, но не считаются публичным API для внешних интеграций. Для внешних
клиентов использовать `SESAME-PORTAL-API.ru.md`.

## Общие правила UI

Базовый URL в примерах:

```text
https://portal.example.com
```

HTML UI использует session cookie `sesame_portal`.

Все `POST` endpoints HTML UI, кроме `POST /login`, требуют CSRF поле:

```text
csrf=<token из текущей HTML-формы>
```

Если CSRF token отсутствует или не совпадает на защищённом endpoint, Portal
возвращает HTTP `419` и текст `CSRF token mismatch`.

Глобальный query-параметр `lang=<code>` может применяться к HTML endpoints для
смены языка интерфейса.

## Роли и доступ

`admin`:

- видит все камеры и все группы;
- управляет пользователями, группами, DVR-серверами, камерами и edge agents;
- имеет доступ ко всем `/admin/*` endpoints.

`user`:

- видит только незаблокированные камеры из своих незаблокированных групп;
- может открывать mosaic/map/player/preview;
- может переключать избранное для доступных камер;
- не имеет доступа к `/admin/*`.

Если endpoint требует login, но сессии нет, Portal перенаправляет на `/login`.
Если endpoint требует администратора, но пользователь не admin, Portal
возвращает HTTP `403`.

## Auth/session endpoints

### Видеостены и переименование списка

Бывший пункт «Мозаика» в «Просмотре» теперь называется «Список»; его URL `/`,
query-параметры и ключи настроек `mosaic_*` сохранены для совместимости.
Административный пункт «Камеры» не менялся.

| Метод | Route | Назначение |
| --- | --- | --- |
| `GET` | `/video-walls?page=1` | Персональные видеостены; администратор видит все |
| `GET` | `/video-walls/edit[?id=...]` | Создание/редактирование, дерево камер и порядок |
| `POST` | `/video-walls` | Сохранение: `csrf`, `id` (0 для новой), `name`, `rows`, `columns`, `camera_ids` (JSON-массив); без JS принимается `cameraIds[]` |
| `GET` | `/video-walls/view?id=...` | Сетка плееров, watermark и общая панель архива с учётом `hide_archive` |
| `GET` | `/video-walls/stream?id=...&camera_id=...` | Проверка владельца/состава/прав/блокировки DVR, redirect на embed с актуальным token; `Cache-Control: no-store`. Опциональный `economy=idr` включает ECO, другие значения дают 400; без параметра полный поток |
| `GET` | `/video-walls?delete=...` | Форма подтверждения удаления |
| `POST` | `/video-walls` | Удаление: `csrf`, `id`, `action=delete`, `confirm_delete=1` |

Во всех routes обязательна сессия. Чужая видеостена возвращает `404`.
Недоступная камера на stream endpoint возвращает `403`. Только `POST` меняет
состояние. JSON API вынесен отдельно, см. `/api/portal/v1/video-walls`.
Реализация: `VideoWalls.php` (данные), `VideoWallPages.php` (UI/API),
`VideoWallTranslations.php` (14 локализаций), `video-walls.js/css`,
`video-wall-playback.js` (общий UTC clock, postMessage, timeline).
Stream endpoint принимает необязательный `controller_id` (32 строчные hex-цифры;
невалидный формат даёт `400`). Portal сам добавляет `controller_version=1` и
`controller_origin` из своего базового URL, а `dvr` зависит от `hide_archive`.
При reverse proxy `SESAME_PORTAL_BASE_URL` должен соответствовать внешнему origin.
[Контракт взаимодействия с DVR](VIDEO-WALL-PLAYBACK.md).

Проверки: `php tests/video_walls.php` (изолированная SQLite, права, валидация,
backup/restore, локализации); `bash tests/http_smoke.sh` (включает JSON API и
HTML-сценарии видеостен). Браузерный тест: `node tests/video_walls_browser.cjs`,
требует PHP, FFmpeg, Playwright с установленным Chromium и переменную
`SESAME_DVR_PLAYER_DIR=/path/to/updated-dvr/priv/player`. Он сам создаёт и
удаляет временную БД, PHP-сервер и отдельный HTTP origin с настоящими asset-файлами
DVR, проверяет синтетический HLS, общий seek/pause/rate/LIVE, разрывы, запрет
архива, старый DVR, порядок камер, поиск, fullscreen и mobile. HLS.js 1.6.7
загружается с указанного в плеере CDN; рабочие DVR не используются.
Unit-тест общего clock: `node --test tests/video_wall_playback.cjs`.

Проверки: `php tests/video_walls.php` и `bash tests/http_smoke.sh` (включая
`tests/video_walls_http.php`). Новая таблица включена в CLI backup/restore.

### GET /login

Показывает форму входа.

Ответ: HTML.

### POST /login

Проверяет логин/пароль и создаёт session cookie.

Form fields:

| Поле | Обязательно | Описание |
| --- | --- | --- |
| `login` | да | Логин пользователя |
| `password` | да | Пароль пользователя |

Поведение:

- при успехе: `302` redirect на `/`;
- при ошибке: HTML страницы входа с сообщением об ошибке.
- CSRF для `POST /login` не проверяется, чтобы устаревшая форма входа или
  сменившаяся session cookie не блокировали авторизацию.

### GET /logout

Сбрасывает сессию и перенаправляет на `/login`.

Ответ: `302`.

## Viewer endpoints

### GET /

Главная страница mosaic viewer.

Требует login.

Query parameters:

| Параметр | Описание |
| --- | --- |
| `filter` | `all`, `favorites` или `group:<id>`. По умолчанию `all`. |
| `q` | Регистронезависимый поиск по названию камеры, `dvr_stream_name` или IP/URL источника. Максимально используется 120 символов. |
| `page` | Номер страницы. Размер страницы зависит от `cols`: `2` -> 4 камеры, `3` -> 6, `4` -> 12, `5` -> 15, `6` -> 18. |
| `cols` | Количество камер в ряду, от `2` до `6`. По умолчанию `3`. |
| `refresh` | Устаревший параметр, игнорируется. Используется личный интервал пользователя или общий интервал Portal. |

Ответ: HTML.

Личный интервал обновления превью хранится в `users.mosaic_preview_refresh`.
Допустимые значения: `off`, `10`, `30`, `60`, `300`. Значение `NULL` означает
использование общего интервала под ключом `mosaic_preview_refresh` в таблице
`portal_settings` (изначально `30` секунд). Новые и существующие пользователи
без личного выбора наследуют общий интервал. Поиск, пагинация, смена плотности и возврат из плеера не меняют
настройку. В фильтрах мозаики отдельного выбора интервала больше нет.

Доступные камеры фильтруются по группам пользователя. Для admin фильтр групп
может ссылаться на любую группу. Для обычного пользователя `group:<id>` работает
только если пользователь входит в эту активную группу или её активного предка.
Фильтр по группе включает камеры выбранной группы и её активных подгрупп.

### GET /settings

Личные настройки текущего пользователя. Требует login, доступно всем ролям.
Не содержит настроек карты и обновления Portal.

### POST /settings

Требует login и CSRF. Поддерживается только `action=save_mosaic_settings`.
Поле `mosaic_preview_refresh` принимает `off`, `10`, `30`, `60`, `300` или
`default`. Вариант `default` сохраняет `NULL` и возвращает наследование общего
интервала. Некорректный интервал не изменяет настройку; неизвестный action
возвращает `400`. ID пользователя берётся только из текущей сессии, поля ID
из запроса не используются. Настройки других пользователей и Portal не меняются.

В audit записывается `user.preferences.save` с интервалом и IP; actor —
текущий пользователь. Изменение применяется при следующем открытии мозаики,
в том числе в другой сессии этого пользователя.

### GET /viewer/map

Карта камер.

Требует login.

Query parameters:

| Параметр | Описание |
| --- | --- |
| `filter` | `all`, `favorites` или `group:<id>`. |
| `q` | Регистронезависимый поиск по названию камеры, `dvr_stream_name` или IP/URL источника. |

Ответ: HTML. Список камер для карты встраивается в страницу как
`window.SESAME_CAMERAS`, а выбранный провайдер и его клиентская конфигурация —
как `window.SESAME_MAP_CONFIG`.

### GET /viewer/map/google-session

Создаёт или возвращает кэшированную сессию Google Map Tiles API для текущей
локали. Ответ содержит tile URL и не должен кэшироваться браузером. Требует
login и выбранный в настройках провайдер `google` с настроенным API key.

### GET /viewer/map/google-attribution

Возвращает обязательную строку copyright Google для текущего viewport.
Параметры: `north`, `south`, `east`, `west`, `zoom`. Требует login и выбранный
провайдер `google`.

### GET /viewer/player

Страница embedded player для одной камеры.

Требует login и доступ к камере.

Query parameters:

| Параметр | Обязательно | Описание |
| --- | --- | --- |
| `id` | да | ID камеры в Portal. |
| `back` | нет | Внутренний path возврата. Внешние URL нормализуются до path. |

Ответ:

- `200` HTML с iframe на SesameDVR `/<stream>/embed.html?...`;
- `403` `Forbidden`, если камера недоступна пользователю;
- `404` `Camera not found`, если камера не найдена или заблокирована.

В iframe передаётся daily playback token текущего пользователя. При наличии
`back` Portal передаёт в DVR absolute `back_url` и `back_label`.

Если у камеры включён `watermark_enabled`, Portal поверх iframe добавляет
HTML/CSS watermark с login текущего пользователя. Overlay ограничен верхней
video-зоной player и не должен заходить на нижнюю панель controls. Интенсивность
задаётся через `watermark_intensity`. Поток при этом не транскодируется.

### GET /viewer/preview

Прокси/redirect для preview выбранной камеры.

Требует login и доступ к камере.

Query parameters:

| Параметр | Обязательно | Описание |
| --- | --- | --- |
| `id` | да | ID камеры в Portal. |
| `_` | нет | Cache-busting значение, прокидывается в DVR preview URL. |

Ответ:

- `302` redirect на SesameDVR `/<stream>/preview.mp4?token=<daily-token>`;
- `403` `Forbidden`, если камера недоступна;
- `403` `Token missing`, если у пользователя нет playback token;
- `404` `Preview not found`, если камера не имеет DVR server/stream.

Endpoint специально не вшивает token в HTML надолго: при каждом запросе берётся
актуальный daily token текущей сессии.

Мозаика и popup карты декодируют однокадровый MP4 во временном видеоэлементе
и рисуют готовый кадр на canvas, без воспроизведения, звука и контролов.
Личный интервал регулирует частоту запросов, а не длительность MP4. Запросы
паусятся в скрытой вкладке и для невидимых карточек; старый кадр сохраняется
до успешного декодирования нового. `off` отключает только периодические запросы.
На новых DVR однокадровый MP4 создаётся по запросу и кешируется в native RAM-кеше;
ограничение фоновой генерации JPEG не задаёт частоту обновления этого MP4.

Скачивание MP4 архива не идёт через отдельный HTML endpoint Portal: DVR
вызывает `/api/sesamedvr/auth` для URL вида
`/<stream>/archive-<from>-<duration>.mp4`, а Portal пишет событие
`archive.download` в audit после успешной проверки token и доступа.
Если у пользователя включён флаг `hide_archive`, Portal разрешает player
metadata-запросы JSON capability Flussonic `allowed_dvr_ranges=[]`, чтобы DVR
вернул пустой архивный таймлайн, но запрещает прямой archive media/export
доступ ответом `403 archive_denied`.

### POST /favorite/toggle

Добавляет или удаляет камеру из избранного текущего пользователя.

Требует login, CSRF и доступ к камере.

Form fields:

| Поле | Обязательно | Описание |
| --- | --- | --- |
| `csrf` | да | CSRF token |
| `camera_id` | да | ID камеры |

Ответ:

- `302` redirect на `Referer` или `/`;
- `403` `Forbidden`, если камера недоступна.

## Admin dashboard

### GET /admin/dashboard

Dashboard администратора: счётчики пользователей/групп/камер/DVR-серверов,
карточки серверов, последняя синхронизация камер.

Требует admin.

Ответ: HTML.

### POST /admin/dashboard

Выполняет refresh статистики DVR-серверов.

Требует admin и CSRF.

Actions:

| `action` | Поля | Описание |
| --- | --- | --- |
| `refresh_all` | - | Обновить метрики всех незаблокированных DVR-серверов. |
| `refresh_server` | `id` | Обновить метрики одного DVR-сервера. |

При refresh Portal обращается к выбранному SesameDVR server management API:
`GET /api/system/version`, `GET /api/system/status`, `GET /api/streams`.

Ответ: HTML dashboard с notice о результате.

## Admin settings

### GET /admin/settings

Страница настроек Portal. Содержит:

- начальные широту и долготу карты для формы добавления камеры;
- блок `Обновления Portal`:

  - текущая версия из `RELEASE.json` или fallback из локального Git checkout;
  - доступная версия на GitHub по `portal_update_github_repo` /
    `portal_update_github_ref`;
  - время последней проверки;
  - состояние support tool `/usr/local/sbin/sesame-portal-update`;
  - кнопки `Проверить обновления` и `Обновить Portal`.

Начальные координаты только центрируют карту при добавлении камеры без заданного
положения. Они не записываются в поля координат новой камеры автоматически.

Требует admin.

Ответ: HTML.

### POST /admin/settings

Сохраняет настройки мозаики и карты, управляет проверкой и установкой обновления Portal.

Требует admin и CSRF.

Actions:

| `action` | Поля | Описание |
| --- | --- | --- |
| `save_mosaic_settings` | `mosaic_preview_refresh` | Общий интервал обновления превью: `off`, `10`, `30`, `60`, `300`. Применяется только к пользователям без личного интервала, при следующем открытии мозаики. Некорректное значение не изменяет настройку. |
| `save_map_settings` | `map_provider`, `map_default_latitude`, `map_default_longitude`, `map_default_zoom`, `map_yandex_api_key`, `map_google_api_key` | Сохранить провайдера, начальный центр и масштаб карты. Масштаб — целое число `0-19`. Допустимые провайдеры: `osm`, `yandex`, `google`. Для Yandex/Google соответствующий API key обязателен; пустое поле сохраняет ранее настроенный ключ. |
| `save_map_center` | `map_default_latitude`, `map_default_longitude` | Legacy-совместимое сохранение только центра карты без смены провайдера и масштаба. |
| `check_update` | - | Принудительно проверить последний commit на GitHub и обновить cache `/var/lib/sesame-portal/portal-update-status.json`. |
| `run_update` | - | Запустить configured update command, по умолчанию `sudo -n /usr/local/sbin/sesame-portal-update`. |

`run_update` скачивает выбранную ветку GitHub, устанавливает новый release,
запускает миграции из нового каталога и переключает ссылку `/opt/sesame-portal/current`
без reload PHP-FPM. Для существующих установок см. раздел об обновлении в README.ru.md.
Web-процесс не пишет напрямую в `/opt`: installer выдаёт пользователю
`www-data` sudoers-право только на точный запуск
`/usr/local/sbin/sesame-portal-update` без произвольных аргументов. Параметры
updater-а для production установки хранятся в root-owned
`/etc/sesame-portal-update.conf`.

Audit actions:

- `settings.mosaic.save` (интервал обновления превью и IP администратора);
- `settings.map.save`;
- `portal.update.start`;
- `portal.update.complete`;
- `portal.update.failed`.

API keys шифруются через `Crypto` перед записью в `portal_settings` и не
выводятся обратно в форме настроек. Tile API являются браузерными API, поэтому
ключ выбранного провайдера всё равно доступен клиенту в tile-запросах; ключи
нужно ограничивать доменом Portal в кабинете провайдера.

В audit пишутся repo, ref, return code и IP. Полный stdout/stderr updater-а
показывается только в HTML notice/details текущему admin.

## Admin users

### GET /admin/users

Список пользователей и форма создания/редактирования.
В таблице показывается статус `Static token`: `есть` или `нет`. Сам token
после выпуска повторно не отображается, потому что в базе хранится только hash.
В форме пользователя отображается дерево групп с множественным выбором,
кнопками `Выбрать все` / `Снять все` и раскрытием подгрупп через `+` / `-`.

Требует admin.

Query parameters:

| Параметр | Описание |
| --- | --- |
| `q` | Поиск по `login`, `role` или комментарию администратора. |
| `group_id` | ID группы. Фильтр включает пользователей выбранной группы и всех её подгрупп. |
| `page` | Номер страницы. |
| `edit` | ID пользователя для заполнения формы редактирования. |

Ответ: HTML.

### POST /admin/users

Создаёт, обновляет, удаляет пользователя или управляет static token.

Требует admin и CSRF.

Actions:

| `action` | Поля | Описание |
| --- | --- | --- |
| `save` | `id`, `login`, `password`, `role`, `blocked`, `hide_archive`, `admin_comment`, `group_ids_json` / `group_ids[]` | Создать или обновить пользователя. Для нового пользователя пароль должен быть не короче 6 символов. При редактировании пустой `password` означает "не менять". `role`: `admin` или `user`. `hide_archive` хранит настройку “Скрывать архив” и заставляет Auth Backend скрывать архивный таймлайн/metadata для пользователя. `admin_comment` хранит комментарий, видимый только администраторам. `group_ids_json` полностью заменяет membership пользователя в группах; `group_ids[]` поддерживается как fallback. |
| `delete` | `id` | Удалить пользователя. |
| `issue_static` | `id` | Выпустить static token. Если token уже был, действие заменяет его, старый token сразу перестаёт работать. Новый token показывается один раз в HTML notice. |
| `revoke_static` | `id` | Отозвать static playback token. |

`ptz_allowed` задаёт флаг «Разрешить PTZ», по умолчанию выключенный у новых и
существующих пользователей. Роль `admin` разрешает PTZ независимо от этого флага;
блокировки и доступ к камере по-прежнему проверяются.

`blocked`, `hide_archive` и `ptz_allowed` передаются как checkbox: присутствует = `1`,
отсутствует = `0`.

UI показывает кнопку `Выпустить статический токен`, если token отсутствует, и
`Заменить статический токен`, если token уже есть. Замена требует browser confirm.
Кнопка `Отозвать` показывается только при наличии token.

Audit actions: `user.static_token.issue` для первого выпуска,
`user.static_token.replace` для замены существующего token и
`user.static_token.revoke` для отзыва. Значение token в audit не пишется.

Ответ: HTML.

## Admin groups

### GET /admin/groups

Список групп и форма создания/редактирования. Группа может иметь
`parent_group_id`, то есть быть подгруппой другой группы.

Требует admin.

Таблица групп показывает DB `id` группы отдельной колонкой `ID`, а также
родительскую группу. Этот ID используется публичным JSON API для
`/api/portal/v1/groups/{id}`.

Query parameters:

| Параметр | Описание |
| --- | --- |
| `q` | Поиск по `name` или `description`. |
| `page` | Номер страницы. |
| `edit` | ID группы для заполнения формы редактирования. |

Ответ: HTML.

### POST /admin/groups

Создаёт, обновляет или удаляет группу. Также полностью заменяет membership
пользователь-группа и камера-группа для этой группы.

Поле `parent_group_id` задаёт родительскую группу. Пустое значение делает
группу корневой. UI не должен разрешать выбрать родителем саму группу или её
подгруппу. При удалении группы её прямые подгруппы переводятся в корневые, а не
удаляются вместе с родителем.

Требует admin и CSRF.

Actions:

| `action` | Поля | Описание |
| --- | --- | --- |
| `save` | `id`, `name`, `description`, `blocked`, `user_ids[]`, `camera_ids[]` | Создать или обновить группу. Если `id=0` или пустой, создаётся новая группа. |
| `delete` | `id` | Удалить группу. Связи `user_groups` и `camera_groups` удаляются каскадно. |

Ответ: HTML.

## Admin DVR servers

### GET /admin/servers

Список SesameDVR-серверов и форма создания/редактирования.

Требует admin.

Query parameters:

| Параметр | Описание |
| --- | --- |
| `q` | Поиск по `name`, `base_url`, `last_check_result`. |
| `page` | Номер страницы. |
| `edit` | ID сервера для заполнения формы редактирования. |

Ответ: HTML.

### POST /admin/servers

Создаёт, обновляет, удаляет или проверяет DVR server.

Требует admin и CSRF.

Actions:

| `action` | Поля | Описание |
| --- | --- | --- |
| `save` | `id`, `name`, `base_url`, `management_token`, `blocked` | Создать или обновить сервер. `base_url` сохраняется без завершающего `/`. При редактировании пустой `management_token` оставляет старый token. |
| `delete` | `id` | Удалить сервер. |
| `check` | `id` | Проверить сервер через SesameDVR `GET /api/system/version`. |

Ответ: HTML.

## Admin cameras

### GET /admin/cameras

Список камер и форма создания/редактирования.

Требует admin.

Query parameters:

| Параметр | Описание |
| --- | --- |
| `q` | Регистронезависимый поиск по имени камеры, source URL, имени сервера или `dvr_stream_name`. |
| `page` | Номер страницы. |
| `edit` | ID камеры для заполнения формы редактирования. |
| `delete` | ID камеры для показа панели подтверждения удаления. |

Форма создания также может быть предзаполнена query-параметрами:

| Параметр | Описание |
| --- | --- |
| `display_name` / `displayName` / `name` | Название потока. Используется как имя камеры в Portal. |
| `stream` / `dvr_stream_name` / `dvrStreamName` | Техническое имя потока SesameDVR: только `A-Z`, `a-z`, `0-9`, `.`, `-` и `_`, максимум 128 символов. |
| `source_url` | URL источника. |
| `server_id` | ID DVR-сервера. |
| `retention_days` | Глубина архива, например `7d`. |
| `archive_enabled` | Непустое значение включает запись архива на SesameDVR при синхронизации. По умолчанию включено. |
| `webrtc_fast_start` | Непустое значение включает WebRTC FastStart при синхронизации с SesameDVR. |
| `event_archive_retention_enabled` | Непустое значение включает сохранение архива по событиям. |
| `event_archive_max_mb` | Лимит размера event-архива в MB. Пусто - без override. |
| `event_archive_max_bytes` | Старое имя для лимита размера event-архива в bytes; поддерживается для совместимости. |
| `event_archive_max_duration` | Максимальная длительность event-архива, например `6h`. |
| `event_archive_max_age` | Срок хранения event-архива, например `30d`. |
| `timelapse_enabled` | Непустое значение включает запись timelapse. |
| `timelapse_frames_per_hour` | Кадров в час для timelapse, по умолчанию `60`. |
| `timelapse_retention_days` | Хранение timelapse, например `30d`. |
| `timelapse_playback_fps` | FPS воспроизведения timelapse, по умолчанию `25`. |
| `direct_archive_video_timeline_repair_mode` | `auto`, `always`, `off` или пусто для стандартного поведения DVR. |
| `audio_codec` | `copy` или `aac`. |
| `mode` / `dvr_control_mode` | `managed`, `edge_agent` или `read_only`. |
| `agent_id` | Edge Agent ID. |
| `agent_camera_id` | ID камеры внутри агента. |
| `onvif_events_requested` | Непустое значение включает ONVIF events через агента. |
| `watermark_enabled` | Непустое значение включает watermark с login пользователя в player. |
| `watermark_intensity` | Интенсивность watermark в процентах, по умолчанию `16`. |

Ответ: HTML.

UI details:

- если открыт `edit=<id>`, заголовок формы показывает режим редактирования и
  ссылку `Новая камера`; ссылка убирает `edit`, но сохраняет текущие `q` и
  `page`, чтобы не терять контекст списка;
- действия строк таблицы (`edit`, `delete`, `sync`) сохраняют текущие `q` и
  `page`;
- действия в строках таблицы отображаются icon-only кнопками с `title` и
  `aria-label`;
- колонка `Результат` (`last_sync_message`) отображает только цветной статус:
  зелёный - успешная синхронизация, красный - ошибка, оранжевый - read-only
  режим. Полный текст хранится в tooltip/`aria-label`.
- после сохранения камеры верхний notice показывает только короткий
  пользовательский статус; полный HTTP/JSON ответ DVR остаётся в
  `last_sync_message`, tooltip результата и audit.

### GET /admin/cameras/import

Страница массового импорта уже существующих потоков SesameDVR в Portal.

Требует admin.

Query parameters:

| Параметр | Описание |
| --- | --- |
| `server_id` | ID выбранного DVR-сервера. Portal вызывает его `GET /api/streams` с сохранённым management token. |

Из ответа исключаются потоки, для которых в Portal уже существует камера с той
же парой `server_id + dvr_stream_name`. Потоки с техническими именами, не
соответствующими правилам Portal, не предлагаются для импорта и учитываются в
отдельном предупреждении.

UI поддерживает поиск по названию/техническому имени, выбор одного, нескольких
или всех потоков и назначение общего набора групп.

### POST /admin/cameras/import

Массово создаёт камеры Portal из выбранных потоков DVR.

Требует admin и CSRF.

| Поле | Описание |
| --- | --- |
| `action` | `import`. |
| `server_id` | ID DVR-сервера. Перед вставкой Portal повторно загружает актуальный `GET /api/streams`. |
| `stream_names[]` | Один или несколько точных технических имён потоков из актуального ответа DVR. |
| `group_ids[]` | Необязательный общий набор групп для всех импортируемых камер. |

Portal повторно проверяет отсутствие каждой пары `server_id + stream name` и
создаёт камеры с `server_selection=manual`, `dvr_control_mode=read_only`. В DVR
не отправляются `PUT`/`POST` запросы, то есть существующая конфигурация потоков
не меняется. `displayName` используется как имя камеры, `name` - как
`dvr_stream_name`; при конфликте отображаемых имён Portal добавляет к имени
название DVR-сервера. Основные DVR-поля архива, timelapse, FastStart, audio codec
и timeline repair копируются в локальную запись. Операция фиксируется в audit
как `camera.import`.

### POST /admin/cameras

Создаёт, обновляет, синхронизирует или удаляет камеру.

Требует admin и CSRF.

Actions:

| `action` | Поля | Описание |
| --- | --- | --- |
| `save` | см. ниже | Создать или обновить камеру, заменить связи `camera_groups`, затем синхронизировать stream на DVR, если режим это требует. |
| `sync` | `id` | Повторно синхронизировать камеру с DVR. |
| `delete` | `id`, `confirm_delete`, `delete_dvr_stream` | Удалить камеру из Portal. Если `delete_dvr_stream` включён и это разрешено режимом/сервером, Portal также вызывает SesameDVR `DELETE /api/streams/<name>?purge=true`. |

Поля `save`:

| Поле | Описание |
| --- | --- |
| `id` | ID камеры. `0` или пустое значение создаёт новую камеру. |
| `display_name` | Название потока. Используется как имя камеры в Portal. Старое поле `name` продолжает приниматься как alias. |
| `source_url` | URL источника. Обязателен для `managed`. |
| `server_id` | ID DVR-сервера. Может быть пустым, если `server_selection=auto`. |
| `server_selection` | `manual` или `auto`. Для `edge_agent` принудительно используется `manual`. |
| `dvr_control_mode` | `managed`, `edge_agent`, `read_only`. |
| `dvr_stream_name` | URL-safe техническое имя stream. Если пусто, строится из `display_name`/`name`. Если `display_name` пустое, имя камеры берётся из `dvr_stream_name`. |
| `agent_id` | Edge Agent ID. Обязателен для `edge_agent`. |
| `agent_camera_id` | ID камеры на стороне агента. Обязателен для `edge_agent`. |
| `onvif_events_requested` | Checkbox для ONVIF events через агента. |
| `watermark_enabled` | Checkbox для watermark с login пользователя поверх player. |
| `watermark_intensity` | Интенсивность watermark в процентах, `1`-`100`. |
| `latitude`, `longitude` | Координаты камеры. Пустые значения сохраняются как `NULL`. |
| `direction_deg` | Направление камеры, градусы. |
| `view_angle_deg` | Угол обзора, градусы. |
| `retention_days` | Глубина архива. |
| `archive_enabled` | Checkbox “Пишет архив”; пробрасывается в SesameDVR как `archiveEnabled`. |
| `webrtc_fast_start` | Checkbox `WebRTC FastStart`; пробрасывается как `webrtcFastStart`. |
| `event_archive_retention_enabled` | Checkbox “Сохранять архив по событиям”; пробрасывается как `eventArchiveRetentionEnabled`. |
| `event_archive_max_mb` | Лимит размера event-архива в MB; сохраняется в Portal как bytes и пробрасывается как `eventArchiveMaxBytes`. |
| `event_archive_max_bytes` | Старое имя для лимита размера event-архива в bytes; поддерживается для совместимости. |
| `event_archive_max_duration` | Максимальная длительность event-архива; пробрасывается как `eventArchiveMaxDuration`. |
| `event_archive_max_age` | Срок хранения event-архива; пробрасывается как `eventArchiveMaxAge`. |
| `timelapse_enabled` | Checkbox “Писать timelapse”; пробрасывается как `timelapseEnabled`. |
| `timelapse_frames_per_hour` | Кадров в час; пробрасывается как `timelapseFramesPerHour`. |
| `timelapse_retention_days` | Хранение timelapse; пробрасывается как `timelapseRetentionDays`. |
| `timelapse_playback_fps` | FPS воспроизведения timelapse; пробрасывается как `timelapsePlaybackFps`. |
| `direct_archive_video_timeline_repair_mode` | Режим MP4 timeline repair: `auto`, `always`, `off` или пусто. |
| `audio_codec` | Аудиокодек: `copy` или `aac`. |
| `blocked` | Checkbox блокировки камеры. |
| `group_ids[]` | Полный набор групп камеры. |

Режимы камеры:

- `managed`: Portal пишет stream в SesameDVR через `PUT /api/streams/<name>`
  или `POST /api/streams`, если stream ещё не существует.
- `edge_agent`: Portal пишет push stream с `publisherKind=agent`.
- `read_only`: Portal не меняет DVR-конфигурацию, использует сохранённый
  `dvr_stream_name` только для preview/playback/auth.

Ответ: HTML.

## Admin edge agents

Portal не хранит edge agents локально. `/admin/agents` является UI-прокси к
management API выбранного SesameDVR-сервера.

### GET /admin/agents

Список агентов выбранного DVR-сервера, камеры выбранного агента, последние
команды и журнал.

Требует admin.

Query parameters:

| Параметр | Описание |
| --- | --- |
| `server_id` | ID DVR-сервера. Если не указан, выбирается первый незаблокированный сервер. |
| `agent_id` | ID выбранного агента. Если не указан, выбирается первый агент из списка. |

Portal вызывает на SesameDVR:

- `GET /api/agents`;
- `GET /api/agents/<id>/cameras`;
- `GET /api/agents/<id>/commands`;
- `GET /api/agents/<id>/logs`.

Ответ: HTML.

### POST /admin/agents

Выполняет действие над агентом выбранного DVR-сервера.

Требует admin и CSRF.

Общие поля:

| Поле | Описание |
| --- | --- |
| `server_id` | ID DVR-сервера. |
| `agent_id` | ID агента. Требуется для всех действий, кроме `create`, где это ID нового агента. |

Actions:

| `action` | Поля | SesameDVR call |
| --- | --- | --- |
| `create` | `agent_id`, `name`, `enabled`, `capabilities`, `password` | `POST /api/agents` |
| `update` | `agent_id`, `name`, `enabled`, `capabilities` | `PATCH /api/agents/<id>` |
| `delete` | `agent_id` | `DELETE /api/agents/<id>` |
| `password` | `agent_id`, `password` | `POST /api/agents/<id>/enrollment-password` |
| `revoke` | `agent_id` | `POST /api/agents/<id>/revoke` |
| `rotate` | `agent_id` | `POST /api/agents/<id>/rotate-secret` |
| `scan` | `agent_id` | `POST /api/agents/<id>/cameras/scan` |
| `diagnostics` | `agent_id` | `POST /api/agents/<id>/diagnostics` |
| `command` | `agent_id`, `command`, `payload`, `agent_camera_id`, `timeout_ms` | `POST /api/agents/<id>/commands` |

Особенности:

- `capabilities` передаётся как строка, разделённая запятыми или пробелами,
  и преобразуется в массив.
- Для `command` поле `payload` должно быть JSON object. Если указан
  `agent_camera_id`, Portal добавляет в payload `agentCameraId` и `cameraId`.
- `timeout_ms` передаётся в SesameDVR как `timeoutMs`, если значение больше 0.

Ответ: HTML.

### GET /admin/agents/snapshot

Проксирует JPEG/PNG snapshot камеры агента через выбранный SesameDVR.

Требует admin.

Query parameters:

| Параметр | Обязательно | Описание |
| --- | --- | --- |
| `server_id` | да | ID DVR-сервера. |
| `agent_id` | да | ID агента. |
| `camera_id` | да | ID камеры агента. |
| `fresh` | нет | Если непустой, Portal добавляет `fresh=true` к DVR-запросу. |

Portal вызывает:

```text
GET /api/agents/<agent_id>/cameras/<camera_id>/snapshot.jpg?timeoutMs=2500[&fresh=true]
```

Ответ:

- `200` image content с `Cache-Control: no-store`;
- `400` `missing snapshot parameters`;
- HTTP status от SesameDVR или `502` при ошибке proxy.

## Admin audit

### GET /admin/audit

Журнал действий Portal.

Требует admin.

В журнал попадают, среди прочего:

- `auth.login` / `auth.login_failed` с login и IP входа в UI;
- `archive.download` с user, IP, camera/stream и диапазоном MP4 архива после
  успешной проверки `/api/sesamedvr/auth`.

Query parameters:

| Параметр | Описание |
| --- | --- |
| `q` | Поиск по action, actor login или details. |
| `action` | Фильтр по конкретному action. |
| `actor` | ID пользователя-актора. |
| `page` | Номер страницы. Размер страницы: 50 записей. |

Ответ: HTML.
