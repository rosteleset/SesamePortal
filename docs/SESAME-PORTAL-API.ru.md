# Внешний API SesamePortal

[English](SESAME-PORTAL-API.en.md) · [API SesameDVR](sesame-dvr-api.ru.md) · [Руководство пользователя](user-manual/index.html) · [OpenAPI](openapi/sesame-portal.ru.openapi.yaml) · [Swagger UI](https://rosteleset.github.io/SesamePortal/api/portal/swagger.html)

Через SesamePortal приложение получает доступные пользователю камеры и ссылки на видео, управляет группами, серверами и правами. Плеер, кадры и записи отдаёт SesameDVR. Для просмотра достаточно учётной записи Portal с доступом к нужным камерам.

[Быстрый старт](#быстрый-старт) · [Права](#роли-и-доступ) · [Камеры и запись](#управление-камерами) · [Пользователи и группы](#пользователи-и-группы) · [Видеостены](#персональные-настройки) · [Мониторинг](#мониторинг-и-аудит) · [Ошибки](#ошибки) · [Указатель методов](#указатель-методов)

## Быстрый старт

### GET /api/portal/v1/me

Задайте адрес портала и передайте статический токен пользователя в переменной окружения `PORTAL_TOKEN`. Его [выдаёт администратор](#статический-токен). Для запросов просмотра используйте токен пользователя с минимально необходимыми правами.

```bash
PORTAL_URL='https://portal.example.org'
API="$PORTAL_URL/api/portal/v1"
curl --fail-with-body --silent --show-error \
  -H "Authorization: Bearer $PORTAL_TOKEN" "$API/me"
```

При `200 OK` проверьте логин, роль и доступ к архиву. В примерах ответов показаны только значимые поля, токены заменены демонстрационными значениями.

```json
{
  "user": {
    "id": 42, "login": "demo.viewer", "role": "user",
    "blocked": false, "hideArchive": false, "ptzAllowed": true,
    "hasStaticToken": true, "groupIds": [7]
  }
}
```

### /api/portal/v1/cameras

Найдите нужную камеру по имени потока. Параметр `scope=accessible` выбирает камеры, которые можно смотреть, в том числе при запросе от администратора.

```bash
curl --fail-with-body --silent --show-error --get \
  -H "Authorization: Bearer $PORTAL_TOKEN" \
  --data-urlencode "scope=accessible" --data-urlencode "q=entrance-01" \
  "$API/cameras"
```

```json
{
  "cameras": [
    {"id": 133, "displayName": "Main entrance", "dvrStreamName": "entrance-01", "serverId": 1}
  ],
  "pagination": {"page": 1, "pageSize": 25, "total": 1}
}
```

Сохраните **числовой ID камеры в Portal** (`133`). У потока на DVR своё имя (`entrance-01`). При пустом списке снимите фильтры и проверьте доступ через группы.

| Параметр `GET /cameras` | Что выбрать |
| --- | --- |
| `q` | Название камеры, имя потока или часть адреса источника. Регистр не учитывается. |
| `filter` | `all`, `favorites` или `group:7`. Для группы можно передать только число. В выборку входят подгруппы. |
| `groupId` | Одна группа. Приоритет выше `filter`. Допустимы `groupID` и `group_id`. |
| `groupIds` | Камеры хотя бы одной из групп и их подгрупп, например `7,9`. Приоритет выше `groupId`. Допустимы `groupIDs` и `group_ids`. |
| `page`, `pageSize` | Первая страница — 1. По умолчанию 25 камер, не более 500. |

В полном списке администратора (`filter=all` без `scope=accessible` и без выбора групп) доступны фильтры по серверу `server_id` (ID DVR или `none`), режиму `mode` (`managed`, `read_only`), записи `archive` (`on`, `off`) и синхронизации `sync` (`ok`, `bad`, `empty`, `readonly`). Например, `GET /cameras?server_id=1&mode=managed&archive=on&sync=bad` найдёт на DVR с ID 1 управляемые камеры с включённой записью, которые Portal не смог синхронизировать. Для сортировки используйте `sort` (`name`, `stream`, `server`, `mode`, `archive`, `retention`, `sync`, `updated`, `created`) и `dir` (`asc`, `desc`).

### GET /api/portal/v1/cameras/{id}/playback

Отправьте запрос в **SesamePortal**. Вместо `{id}` подставьте положительный числовой ID из `cameras[].id`. В ответе `dvrStreamName` содержит имя потока, а `urls` — готовые ссылки на **SesameDVR**. Открывайте их без добавления адреса портала или префикса `/api/portal/v1`.

```bash
curl --fail-with-body --silent --show-error \
  -H "Authorization: Bearer $PORTAL_TOKEN" "$API/cameras/133/playback"
```

```json
{
  "cameraId": 133,
  "serverId": 1,
  "dvrStreamName": "entrance-01",
  "urls": {
    "embed": "https://dvr.example.org/entrance-01/embed.html?dvr=true&token=DEMO",
    "hls": "https://dvr.example.org/entrance-01/index.m3u8?token=DEMO",
    "hlsFmp4": "https://dvr.example.org/entrance-01/index.fmp4.m3u8?token=DEMO",
    "hlsMpegTs": "https://dvr.example.org/entrance-01/index.ts.m3u8?token=DEMO",
    "llHls": "https://dvr.example.org/entrance-01/llhls.m3u8?token=DEMO",
    "whep": "https://dvr.example.org/entrance-01/whep?token=DEMO",
    "previewMp4": "https://dvr.example.org/entrance-01/preview.mp4?token=DEMO"
  }
}
```

| Поле `urls` | Использование |
| --- | --- |
| `embed` | Назначьте ссылку атрибуту `src` элемента `iframe`. При скрытом архиве в ней будет `dvr=false`. |
| `hls`, `hlsFmp4`, `hlsMpegTs` | Откройте HLS в подходящем плеере. Для явного выбора контейнера используйте fMP4 или MPEG-TS. |
| `llHls` | Прямой эфир по Low-Latency HLS. |
| `whep` | Для WebRTC отправьте `POST` с предложением SDP и `Content-Type: application/sdp`. |
| `previewMp4` | [Однокадровое MP4-превью](sesame-dvr-api.ru.md#как-получить-один-кадр-из-архива). Без указания времени DVR выбирает последний доступный сегмент. |

Наличие ссылки не гарантирует, что DVR выдаёт этот формат. Проверьте настройки потока, доступность сервера из сети зрителя и [способы просмотра в API DVR](sesame-dvr-api.ru.md#как-выбрать-способ-просмотра).

**Ссылки содержат секретный токен.** При обращении со статическим токеном в ссылки попадает этот же токен со всеми его правами. При входе через браузер действует токен данного сеанса. Не записывайте ссылки в журналы и не выдавайте зрителю ссылки с токеном администратора.

### Кадр и запись на выбранное время

Предположим, что зрителю разрешён архив и нужна запись за 1 июня 2026 года, 08:02 UTC. В примере `playback` — ответ предыдущего запроса. Используйте секунды Unix. Сохраняйте имеющиеся параметры ссылок.

```js
const time = 1780300920
const player = new URL(playback.urls.embed)
const preview = new URL(playback.urls.previewMp4)

if (player.searchParams.get("dvr") === "true") {
  player.searchParams.set("from", String(time))
  preview.searchParams.set("time", String(time))
  document.querySelector("#camera-player").src = player.href
  document.querySelector("#camera-preview").src = preview.href
}
```

Используйте `iframe` с `id="camera-player"` и `video` с `id="camera-preview"`. Кадр берётся из ближайшего архивного сегмента в пределах ±10 минут. Для проверки наличия записи в конкретную секунду запросите `recording_status.json` на DVR. При запрете архива оставьте `dvr=false` и открывайте эфир.

Если `/me` работает, а `/playback` возвращает `403 session_required`, у пользователя действует лимит сеансов. Войдите в Portal и запросите ссылку в этом сеансе без статического токена. При `403 ip_denied` проверьте разрешённые сети. [Другие ошибки](#ошибки).

## Общие правила

Для JSON API все сокращённые пути отсчитываются от `/api/portal/v1`. Для отдельной [проверки прав со стороны DVR](#авторизация-запросов-sesamedvr) указан полный путь.

- Используйте HTTPS. Передавайте один из заголовков `Authorization: Bearer <token>`, `X-Portal-Token: <token>` или `X-Api-Token: <token>`. Для браузера доступна сессионная cookie `sesame_portal`. При наличии статического токена Portal проверяет его в первую очередь. Суточные токены просмотра для JSON API не подходят.
- Для записи передавайте `Content-Type: application/json` и JSON-объект с полями. Если метод не требует параметров, отправьте запрос без тела. Пустой объект `{}` может вызвать `400 invalid_json`. Для изменения видеостен из браузера нужен также [токен CSRF](#персональные-настройки).
- Ответы JSON содержат `Content-Type: application/json; charset=utf-8` и `Cache-Control: no-store`. При `204 No Content` тело отсутствует.
- В списках смотрите `pagination.page`, `pageSize` и `total`. Запрашивайте следующую страницу, пока `page × pageSize < total`. Вместо `pageSize` допустим `page_size`. Для пользователей, групп и серверов значение по умолчанию 25, максимум 200.

## Роли и доступ

| Роль | Разрешения |
| --- | --- |
| `user` | Просмотр доступных незаблокированных камер, избранное и собственные видеостены. Доступ наследуется через активные подгруппы. |
| `admin` | Управление пользователями, группами, серверами и камерами, просмотр всех видеостен, мониторинг и аудит. Заблокированную камеру можно редактировать, но смотреть её через Portal нельзя. |

## JSON API v1

### GET /api/portal/v1

Без авторизации возвращает `name`, `version` и массив `resources`. Для проверки конкретной учётной записи используйте `GET /me`.

## Управление камерами

Для изменения настроек нужен `admin`. В примерах ниже `ADMIN_TOKEN` — статический токен администратора **портала**. Токен управления DVR указывают отдельно при регистрации сервера.

### /api/portal/v1/servers

| Метод | Путь | Результат |
| --- | --- | --- |
| `GET` | `/servers` | Список `servers`. Поиск `q` по названию, адресу или результату проверки. |
| `POST` | `/servers` | Зарегистрировать DVR. Возвращает `201` и `server`. |
| `GET` | `/servers/{id}` | Карточка `server` с `lastMetrics` и временем последнего обновления `lastMetricsAt`. |
| `PATCH`, `PUT` | `/servers/{id}` | Изменить переданные поля. Возвращает `server`. |
| `POST` | `/servers/{id}/check` | Проверить доступность API версии DVR. Проверяйте `ok` и `message`. |
| `POST` | `/servers/{id}/refresh` | Обновить версию, состояние и список потоков. Ответ содержит `ok`, `message` и при наличии `metrics`. |
| `DELETE` | `/servers/{id}` | Удалить сервер из Portal. Предварительно проверьте привязки камер. |

Пример тела `POST /servers`. Подставьте токен управления DVR из защищённого хранилища. Адрес `baseUrl` должен быть доступен порталу и зрителям.

```json
{
  "name": "North DVR",
  "baseUrl": "https://dvr.example.org",
  "managementToken": "<DVR_MANAGEMENT_TOKEN>",
  "blocked": false
}
```

Сохраните `server.id`. Поле `hasManagementToken` сообщает, настроен ли токен. При обновлении пропустите `managementToken`, чтобы оставить прежнее значение. Пустая строка удалит токен.

### Привязка и изменение камеры

| Метод | Путь | Результат |
| --- | --- | --- |
| `GET` | `/cameras` | [Список и фильтры](#apiportalv1cameras). |
| `GET` | `/cameras/{camera}` | Камера в `camera` с `groupIds`. Пользователь видит доступные ему камеры. |
| `GET` | `/cameras/{id}/playback` | Ссылки для просмотра. Требуется числовой ID. |
| `POST` | `/cameras` | Создать карточку. Возвращает `201`, `camera` и `sync`. |
| `PATCH`, `PUT` | `/cameras/{camera}` | Обновить переданные поля. Возвращает `200`, `camera` и `sync`. |
| `POST` | `/cameras/{camera}/sync` | Запустить полную синхронизацию с DVR. Проверьте `ok` и `message`. |
| `DELETE` | `/cameras/{camera}` | Удалить карточку из Portal. По умолчанию поток и записи остаются на DVR. |

Вместо `{camera}` подставьте ID или имя камеры. Portal сначала ищет совпадение по положительному числовому ID, затем по точному `dvrStreamName`, затем по `displayName`. Если на разных серверах потоки названы одинаково, используйте ID. Кодируйте имя как один сегмент URL.

**Подключить существующий поток.** Если поток уже настроен на DVR, укажите `read_only`, его точное имя и ID сервера. Portal сохраняет карточку и права просмотра, оставляя настройки источника на DVR.

```bash
curl --fail-with-body --silent --show-error \
  -H "Authorization: Bearer $ADMIN_TOKEN" -H "Content-Type: application/json" \
  --data '{"displayName":"Main entrance","serverId":1,"dvrControlMode":"read_only","dvrStreamName":"entrance-01","groupIds":[7]}' \
  "$API/cameras"
```

**Создать поток через Portal.** Режим `managed` применяется по умолчанию и требует `sourceUrl`. Пример тела `POST /cameras` для второй камеры.

```json
{
  "displayName": "Loading dock",
  "dvrStreamName": "dock-02",
  "serverId": 1,
  "serverSelection": "manual",
  "dvrControlMode": "managed",
  "sourceUrl": "rtsp://192.0.2.42/live",
  "archiveEnabled": true,
  "retentionDays": "14d",
  "eventArchiveRetentionEnabled": true,
  "eventArchiveMaxAge": "7d",
  "watermarkEnabled": true,
  "watermarkIntensity": 16,
  "groupIds": [7],
  "sync": true
}
```

- `displayName` — уникальное название в Portal. Допустимы `display_name` и `name`. Если название не задано при создании, используется имя потока.
- `dvrStreamName` — техническое имя длиной до 128 символов. Первый символ — латинская буква или цифра. Далее допустимы также `.`, `-` и `_`. При создании без этого поля Portal формирует имя из названия. Проверьте результат в `camera.dvrStreamName`.
- Для привязки к определённому серверу используйте `serverId` и `serverSelection: "manual"`. Если при создании пропустить ID, Portal выбирает один из незаблокированных серверов в режиме `auto`. Проверьте `camera.serverId`. Если такого сервера нет в Portal, запрос вернёт `422 validation_failed` с `error.field`, равным `serverId`. Проверьте ID через `GET /servers`.
- `groupIds` заменяет группы камеры. При обновлении пропустите поле, чтобы сохранить группы, или передайте `[]`, чтобы снять все привязки. Если в списке есть неверный ID, Portal вернёт `422` и сохранит прежние настройки камеры.

**Блокировка камеры может остановить запись.** При `blocked=true` Portal закрывает доступ к камере. В режиме `managed` успешная синхронизация также отключает поток на DVR и прерывает запись. В режиме `read_only` настройки потока и запись на DVR остаются без изменений. Чтобы ограничить просмотр отдельным пользователям и сохранить запись, измените их права через группы.

### Параметры записи и просмотра

При изменении камеры передавайте только нужные поля. В примере для `dock-02` непрерывная запись хранится 14 суток. Фрагменты с движением можно хранить ещё 7 суток при наличии событий и достаточного места.

| Поле | Допустимое имя | Назначение |
| --- | --- | --- |
| `archiveEnabled` | `archive_enabled` | `false` отключает длительную запись потока при синхронизации с DVR. |
| `retentionDays` | `retention_days` | Основной срок хранения, например `14d`. |
| `eventArchiveRetentionEnabled` | `event_archive_retention_enabled` | Дополнительное хранение фрагментов с событиями. |
| `eventArchiveMaxAge` | `event_archive_max_age` | Дополнительный срок, например `7d`. |
| `eventArchiveMaxDuration` | `event_archive_max_duration` | Для совместимости с прежними версиями. DVR сохраняет значение, но не ограничивает суммарную длительность записей событий. Для ограничения по сроку используйте `eventArchiveMaxAge`, по объёму — `eventArchiveMaxBytes` или `eventArchiveMaxMb`. |
| `eventArchiveMaxMb` | `event_archive_max_mb` | Лимит в МиБ. Допустимы дробные значения, например `2.5` (2 621 440 байт). Для снятия лимита передайте `null` или пустую строку. |
| `eventArchiveMaxBytes` | `event_archive_max_bytes` | Тот же лимит в целых байтах. Укажите один из двух параметров. Если передать оба, Portal использует `eventArchiveMaxMb`. В ответе лимит указан в байтах. |
| `webrtcFastStart` | `webrtc_fast_start` | Быстрый запуск WebRTC. |
| `timelapseEnabled` | `timelapse_enabled` | Запись таймлапса. |
| `timelapseFramesPerHour` | `timelapse_frames_per_hour` | Кадров в час, по умолчанию 60. |
| `timelapseRetentionDays` | `timelapse_retention_days` | Срок хранения таймлапса, например `30d`. Пустое значение использует срок DVR. |
| `timelapsePlaybackFps` | `timelapse_playback_fps` | Кадров в секунду при просмотре, по умолчанию 25. |
| `audioCodec` | `audio_codec` | `copy` сохраняет исходный звук, `aac` включает преобразование в AAC. |
| `directArchiveVideoTimelineRepairMode` | `direct_archive_video_timeline_repair_mode` | Коррекция временных меток видео. `auto`, `always`, `off` или `null` для настройки DVR. |

Положение на карте задают `latitude` и `longitude`, направление и угол обзора в градусах — `directionDeg` и `viewAngleDeg`. Для [водяного знака](#маркировка-mp4) включите `watermarkEnabled` и задайте `watermarkIntensity` от 1 до 100 процентов. По умолчанию интенсивность 16.

### Как проверить синхронизацию

**Ответ `201` или `200` подтверждает сохранение карточки.** Проверьте `sync.ok` и `sync.message` в том же ответе. Пример частичного успеха при создании камеры.

```json
{
  "camera": {"id": 134, "dvrStreamName": "dock-02", "lastSyncOk": false},
  "sync": {"ok": false, "message": "SesameDVR management token is missing"}
}
```

Проверьте сервер, токен управления и доступность DVR. После исправления выполните полную синхронизацию существующей камеры. Для `managed` это может создать отсутствующий поток.

```bash
curl --fail-with-body --silent --show-error -X POST \
  -H "Authorization: Bearer $ADMIN_TOKEN" "$API/cameras/134/sync"
```

В отдельном ответе `/sync` поля `ok` и `message` находятся в корне. Для отложенной синхронизации передайте `sync=false` или `skipSync=true` при сохранении. При пропуске синхронизации или в режиме `read_only` возможно `ok=true` без изменения DVR. Проверьте также `lastSyncAt`, `lastSyncOk`, `lastSyncMessage` и доступность видео.

**Удаление с архивом необратимо.** Только если требуется удалить и поток с записями на DVR, для `managed` передайте `DELETE /cameras/{camera}?purge=true`. Ответ `502 dvr_delete_failed` означает, что Portal не получил подтверждение и сохранил карточку. Проверьте состояние на DVR до повтора. Для `read_only` удаление потока через Portal недоступно.

## Пользователи и группы

Эти методы доступны администраторам. Для выдачи доступа добавьте камеру и пользователя в одну группу. Проверьте результат через `GET /cameras?scope=accessible` с учётными данными пользователя.

### /api/portal/v1/users

| Метод | Путь | Результат |
| --- | --- | --- |
| `GET` | `/users` | Список `users`. Параметр `q` ищет по логину, роли и комментарию. `groupId`, `groupID` или `group_id` включает подгруппы. |
| `POST` | `/users` | Создать пользователя. Ответ `201` с объектом `user`. |
| `GET` | `/users/{id}` | Получить `user` со списком `groupIds`. |
| `PATCH`, `PUT` | `/users/{id}` | Обновить переданные поля. |
| `DELETE` | `/users/{id}` | Удалить учётную запись. Для временного запрета доступа используйте `blocked`. |

Пример `POST /users`. Замените значение `password` уникальным паролем. Укажите ID существующих групп.

```json
{
  "login": "demo.viewer",
  "password": "<NEW_PASSWORD>",
  "role": "user",
  "blocked": false,
  "hideArchive": false,
  "ptzAllowed": true,
  "skipMp4Watermark": false,
  "playbackIpRanges": "",
  "maxSessions": 0,
  "adminComment": "Entrance cameras",
  "groupIds": [7]
}
```

| Поле | Поведение |
| --- | --- |
| `login`, `password` | Уникальный логин и пароль длиной от 6 символов Unicode. При обновлении пропустите `password` или передайте пустую строку, чтобы сохранить прежний пароль. |
| `role`, `blocked` | Роль `user` или `admin`. Для блокировки учётной записи передайте `blocked=true`. |
| `groupIds` | Список ID групп пользователя. Пропустите поле, чтобы сохранить группы, или передайте `[]`, чтобы исключить пользователя из всех групп. |
| `hideArchive` | Скрывает архив, сохраняет эфир и запрещает экспорт записей через Portal. |
| `ptzAllowed` | Разрешает управление совместимыми камерами. Для `user` по умолчанию `false`. Администратору PTZ разрешён на доступных камерах. |
| `skipMp4Watermark` | Исключение из маркировки экспортируемых файлов для данного пользователя. По умолчанию `false`. |
| `adminComment` | Комментарий для администратора. В `/me` отсутствует. |

Также принимаются `group_ids`, `hide_archive`, `ptz_allowed`, `skip_mp4_watermark` и `admin_comment`. При `PUT` и `PATCH` пропущенные флаги сохраняются.

#### Статический токен

- `POST /users/{id}/static-token` возвращает поле `token` только при выпуске. **Повторный выпуск заменяет предыдущий токен.** Обновите его во всех интеграциях этого пользователя.
- `DELETE /users/{id}/static-token` отзывает токен. Проверить его наличие можно по `hasStaticToken` в карточке пользователя.
- В журнал попадают события `user.static_token.issue`, `user.static_token.replace` и `user.static_token.revoke` без значения токена. При переносе портала сохраните исходный `app_secret` для проверки выданных токенов.

#### Ограничения по IP и числу сеансов

`playbackIpRanges` действует для входа в Portal, API и просмотра. Передайте строку из адресов IPv4, IPv6 или сетей CIDR, например `192.0.2.0/24, 2001:db8::/32`. Разделители — запятая, пробел и перевод строки. Пустая строка снимает ограничение. Перед применением проверьте адрес, который видит портал за обратным прокси.

`maxSessions` — целое число одновременных входов. Значение `0` по умолчанию снимает лимит. Вкладки одного профиля используют общий сеанс. Снижение лимита не завершает открытые сеансы. После 30 минут бездействия место освобождается. Закрытие вкладки само по себе сеанс не завершает. [Управление сеансами](user-manual/index.html#portal-sessions).

Запросы к JSON API со статическим токеном не занимают место, но при `maxSessions > 0` для просмотра нужен активный сеанс. При выходе или отзыве сеанса отменяется сохранённый вход на этом устройстве. После смены пароля или блокировки это относится ко всем устройствам.

### /api/portal/v1/groups

| Метод | Путь | Результат |
| --- | --- | --- |
| `GET` | `/groups` | Список `groups`. `q` ищет в названии и описании. |
| `POST` | `/groups` | Создать группу. Ответ `201` с объектом `group`. |
| `GET` | `/groups/{id}` | Подробности, включая `childGroupIds`, `children`, `userIds` и `cameraIds`. |
| `PATCH`, `PUT` | `/groups/{id}` | Изменить переданные поля. |
| `DELETE` | `/groups/{id}` | Удалить группу. Её прямые подгруппы станут корневыми. |
| `GET` | `/groups/{id}/children` | Родитель `group`, `childGroupIds` и массив прямых подгрупп `children`. |
| `POST` | `/groups/{id}/children` | Создать подгруппу. В пути укажите ID родителя. Если переданный в теле `id` уже занят, Portal вернёт `409 group_id_exists`. |

Тело `POST /groups`. Укажите `id`, если нужно сохранить идентификатор из внешней системы. Если пропустить `id`, Portal назначит его сам.

```json
{
  "id": 7,
  "name": "North building",
  "parentGroupId": null,
  "description": "Entrance cameras",
  "blocked": false
}
```

Используйте положительный уникальный `id`. После создания его нельзя изменить. Названия групп могут совпадать. Чтобы перенести группу на верхний уровень, передайте `parentGroupId: null`, `0` или пустую строку. Нельзя назначить родителем саму группу или её потомка.

#### Пользователи и камеры группы

Методы работают с двумя путями. Для `/groups/{id}/users` укажите `userIds`. Для `/groups/{id}/cameras` укажите `cameraIds`. Общее имя `ids` работает для обоих путей. Укажите только одно имя поля. Для `POST` и `DELETE` нужен непустой список.

| Метод | Что происходит со списком |
| --- | --- |
| `GET` | Получить текущий состав и карточку группы. |
| `POST` | Добавить перечисленные ID. |
| `DELETE` | Удалить только перечисленные связи. |
| `PUT`, `PATCH` | **Полностью заменить список.** Пустой массив снимает все связи этого типа. |

Перед заменой получите текущий список через `GET`. Передайте весь новый список в одном поле, например `{"cameraIds":[12,133]}`. Чтобы убрать из группы все камеры, явно передайте `{"cameraIds":[]}`. Пользователи группы при этом сохранятся.

Если тело отсутствует, имя поля указано неверно или в списке есть недопустимый ID, Portal вернёт `422 validation_failed` и сохранит прежний состав. Пустой объект `{}` вернёт `400 invalid_json`. При изменении самой группы через `PATCH /groups/{id}` можно пропустить оба списка, чтобы оставить связи без изменений.

При сохранении пользователя, камеры или группы передавайте ID в виде массива положительных целых чисел. Portal проверяет весь список до сохранения. Например, `{"groupIds":[7,0]}` или `{"groupIds":null}` вернёт `422` без изменения карточки и её связей.

Пример добавления камеры без изменения остальных связей.

```bash
curl --fail-with-body --silent --show-error \
  -H "Authorization: Bearer $ADMIN_TOKEN" -H "Content-Type: application/json" \
  --data '{"cameraIds":[133]}' "$API/groups/7/cameras"
```

Ответ содержит `group`, `cameraIds` и `cameras`. Для пользователей возвращаются `group`, `userIds` и `users`. Это прямые связи. Фильтры списков по группе могут дополнительно включать её подгруппы. При записи самой группы переданные `userIds` или `cameraIds` также полностью заменяют соответствующие связи.

## Персональные настройки

### /api/portal/v1/favorites

Избранное принадлежит текущему пользователю. Добавить камеру можно только при наличии доступа.

| Метод | Путь | Результат |
| --- | --- | --- |
| `GET` | `/favorites` | `cameraIds`, `cameras`, `pagination`. Параметры `q`, `page`, `pageSize` как у списка камер. |
| `PUT`, `POST` | `/favorites/{cameraId}` | Добавить камеру. Ответ `{"ok":true,"favorite":true}`. |
| `DELETE` | `/favorites/{cameraId}` | Удалить из избранного. Поле `favorite` станет `false`. |

### Видеостены: /api/portal/v1/video-walls

Эти методы сохраняют раскладку. Для общей шкалы, паузы, скорости и возврата в эфир используйте [браузерный протокол видеостен](VIDEO-WALL-PLAYBACK.md). При скрытом архиве управление записью недоступно.

Владелец новой видеостены — текущий пользователь. Передать владение нельзя. Пользователь управляет своими видеостенами, администратор — всеми. При изменении раскладки камеры должны быть доступны и владельцу, и автору запроса. Для записи через сессионную cookie передайте `X-CSRF-Token` из текущего сеанса или поле `csrf` в JSON. При статическом токене эта проверка не требуется.

| Метод | Путь | Результат |
| --- | --- | --- |
| `GET` | `/video-walls` | Массив `data` и `pagination`. По умолчанию 25, максимум 100 записей на страницу. |
| `POST` | `/video-walls` | `201` с объектом `data`. |
| `GET` | `/video-walls/{id}` | Одна видеостена в `data`. |
| `PATCH`, `PUT` | `/video-walls/{id}` | Изменить переданные поля. Ответ `200` с `data`. |
| `DELETE` | `/video-walls/{id}` | `204` без тела. |

```bash
curl --fail-with-body --silent --show-error \
  -H "Authorization: Bearer $PORTAL_TOKEN" -H "Content-Type: application/json" \
  --data '{"name":"North building","rows":1,"columns":2,"cameraIds":[133,134]}' \
  "$API/video-walls"
```

Укажите `name` от 1 до 255 символов, `rows` и `columns` от 1 до 6, по умолчанию 3. Массив `cameraIds` задаёт порядок камер. Нужен хотя бы один положительный ID, без повторов. Допускается до `rows × columns` камер, максимум 36.

Помимо полей раскладки, `data` содержит `id`, `userId`, `ownerLogin`, `createdAt`, `updatedAt`. Если доступ к камере отозвали, её ID может остаться в раскладке. Перед сохранением удалите недоступные камеры и камеры заблокированных DVR.

## Мониторинг и аудит

Доступно администраторам.

### GET /api/portal/v1/dashboard

Возвращает `counts` с числом пользователей, групп, камер и серверов и массив `servers`. Для каждого DVR сравните `lastMetricsAt` с текущим временем. Метрики в `lastMetrics` отражают последнее обновление.

### POST /api/portal/v1/dashboard

Чтобы обновить данные одного сервера, передайте `{"serverId":1}`. Ответ содержит `ok` и `message`. Для всех незаблокированных DVR отправьте запрос без тела и проверьте `results[].ok` у каждого `serverId`.

### GET /api/portal/v1/audit

Ответ содержит `events` и `pagination`. У события есть `id`, `actorUserId`, `actorLogin`, `action`, `details` и `createdAt`. Параметр `q` ищет по действию, подробностям и логину. Для точного отбора используйте `action` и числовой ID пользователя в `actor`. По умолчанию выводится 50 событий на страницу, максимум 500. При запросе со статическим токеном автором изменения считается владелец токена.

### Примеры

Узнать, разрешал ли Portal пользователю 42 скачивание архива камеры `entrance-01`.

```bash
curl --fail-with-body --silent --show-error --get \
  -H "Authorization: Bearer $ADMIN_TOKEN" \
  --data-urlencode "action=archive.download" --data-urlencode "actor=42" \
  --data-urlencode "q=entrance-01" "$API/audit"
```

Запрос с `q=entrance-01` найдёт и `entrance-010`. В строке `events[].details` каждого события проверьте `camera_id` или полное имя потока `stream=entrance-01`. В той же строке `from` задаёт начало запрошенного интервала в секундах Unix, а `duration` — длительность в секундах. IP-адрес может принадлежать DVR или прокси.

Событие `archive.download` подтверждает, что Portal разрешил выгрузку обычного архивного MP4. Передача файла может завершиться ошибкой и после этого. Для таймлапса и токена клиента RBT такое событие не создаётся. [Проверка выгрузки](user-manual/index.html#export-watermark).

Для входов используйте `auth.login` и `auth.login_failed`. Для видеостен — `video_wall.create`, `video_wall.update` и `video_wall.delete`.

## Авторизация запросов SesameDVR

### GET /api/sesamedvr/auth

Перед выдачей видео, превью или доступа к PTZ **SesameDVR** отправляет этот запрос в **SesamePortal**. Чтобы открыть камеру от имени пользователя, приложению достаточно [запросить ссылки на просмотр](#get-apiportalv1camerasidplayback).

Укажите в настройках авторизации DVR адрес `https://portal.example.org/api/sesamedvr/auth`. Для проверки передаётся токен просмотра в строке запроса. Исключите строку запроса из журналов и передавайте запросы по HTTPS.

| Параметр | Назначение |
| --- | --- |
| `token` | Токен просмотра. Допустимы `auth_token` и `playback_token`. Portal также ищет эти поля в `qs` и строке запроса исходного URI. |
| `name` | Техническое имя потока или название камеры. Допустимы `camera` и `stream`. Если они отсутствуют, используется первая часть пути исходного URI. |
| `uri` | Исходный адрес запроса. Допустимы `path`, `request_uri`, `original_uri` или заголовок `X-Original-URI`. Нужен для распознавания пути `/{name}/archive-{from}-{duration}.mp4` при аудите. |
| `ip` | IP зрителя отдельным параметром. При ограничении по IP отсутствие корректного адреса приводит к отказу. |
| `proto`, `dvr` | Протокол или тип запроса, например `hls`, `webrtc`, `rtsp`, `ptz` или `player`. `dvr=true` указывает на запрос архива. |

Пример проверки разрешения на прямой эфир HLS для пользователя без ограничений по IP.

```bash
curl --fail-with-body --silent --show-error --get \
  --data-urlencode "name=entrance-01" --data-urlencode "proto=hls" \
  --data-urlencode "token=$VIEW_TOKEN" "$PORTAL_URL/api/sesamedvr/auth"
```

Portal проверяет пользователя, ограничения сеанса и доступ к камере. При лимите сеансов обязателен действующий токен сеанса. Без лимита поддерживаются также статический и суточный токены просмотра. С 00:00 до 05:59 по времени Portal действует и предыдущий суточный токен. У статического токена администратора шире права, включая авторизацию потоков, ещё не зарегистрированных в Portal. Для просмотра выдавайте пользователю его собственный токен.

| HTTP | Тело ответа | Что означает |
| --- | --- | --- |
| `200` | `ok` | Просмотр разрешён. |
| `200` | `{"allowed_dvr_ranges":[]}` | Разрешён только эфир. Плеер скрывает архив и его шкалу. |
| `200` | `{"ptz_allowed":true,"user_id":"42"}` | Проверяйте `ptz_allowed` даже при `200`. `user_id` идентифицирует пользователя в очереди управления. |
| `200` | `{"session_recheck":true}` | DVR должен периодически проверять сеанс. |
| `403` | `denied` | Проверьте токен, имя потока, IP, сеанс, блокировки и доступ к камере. |
| `403` | `archive_denied` | Запрошено запрещённое архивное видео или выгрузка. |
| `403` | `protected_segments_required` | Для HLS с ограничением по IP требуется защита сегментов. |
| `403` | `session_recheck_required` | Требуется поддержка повторной проверки WebRTC или RTSP. |

#### Права во время просмотра

- **HLS.** При ограничении по IP включите `segmentTokenAuthEnabled` и проверку сегментов на DVR. Для `hls` и `failover` Portal ожидает подтверждение `protected_segments=1`. Один лишь лимит сеансов при пустом списке IP этого не требует. Учитывайте [кеширование разрешений HLS](sesame-dvr-api.ru.md#доступ-к-сегментам-hls).
- **WebRTC и RTSP.** При ограничениях по IP или сеансам DVR должен передавать `supports_session_recheck=1`. Без ограничений старые серверы могут проверять доступ только при подключении. Если повторная проверка отклонена, DVR закрывает соединение. Уже загруженное видео остаётся у клиента.
- **PTZ.** Для `proto=ptz` Portal возвращает разрешение и стабильный ID пользователя. При `hideArchive=true` также передаётся `allowed_dvr_ranges: []`. Поддержку PTZ на камере, настройки потока, лицензию и очередь проверяет DVR.
- **Скрытый архив.** DVR может вернуть `200` для `playback_info.json`, `recording_status.json`, `timeline_ranges.json`, `motion_events.json` и `timelapse_segments.json`. В ответе архив будет отмечен как отключённый или список интервалов будет пустым. При прямом запросе архивного HLS или экспорте MP4 DVR вернёт `403`.

#### Ссылка поверх видео

Для пользователя со скрытым архивом Portal может вернуть `playerOverlays` при `proto=player`. Для этого в конфигурации Portal задайте `hidden_archive_player_overlays`. По умолчанию элементы отсутствуют. Размеры и отступы в процентах отсчитываются от границ видеокадра.

```php
'hidden_archive_player_overlays' => [[
    'type' => 'imageLink',
    'href' => 'https://video.example.org',
    'imageUrl' => 'https://video.example.org/player/logo.png',
    'target' => '_blank',
    'alt' => 'Video',
    'position' => ['top' => '0%', 'right' => '10%', 'width' => '20%', 'maxWidth' => '500px'],
]],
```

### Маркировка MP4

Для каждой выгрузки записи или таймлапса совместимый DVR отдельно запрашивает разрешение с `operation=archive_mp4_export`, `proto=hls`, `dvr=true` и `uri` без строки запроса. Кешированное разрешение HLS для этого не используется.

Если у камеры `watermarkEnabled=true` и пользователь не освобождён от маркировки, Portal возвращает логин для встраивания в кадры.

```json
{"export_watermark":{"login":"demo.viewer","intensity":16}}
```

Чтобы [освободить одного пользователя от маркировки MP4](user-manual/index.html#watermark-exemption), администратор может передать `PATCH /users/42` с телом `{"skipMp4Watermark":true}`. Исключение действует для архива и таймлапса всех доступных камер. Оно не открывает архив и не скрывает надпись в плеере или на видеостене.

Если маркировка выключена или пользователь освобождён от неё, обычный разрешённый экспорт получает `ok`. При скрытом архиве возвращается `403 archive_denied`. Когда для маркировки нужен логин Portal, а используется токен клиента RBT, возможен `403 watermark_identity_required`.

## Как Portal обращается к DVR

Следующие запросы отправляет **SesamePortal на сервер SesameDVR**. Портал передаёт токен управления DVR в заголовке `X-Management-Token`. Для управления через Portal используйте [методы портала](#управление-камерами) и токен пользователя с соответствующими правами.

| Задача | Методы на DVR |
| --- | --- |
| Проверка сервера и обновление показателей | `GET /api/system/version`, `GET /api/system/status`, `GET /api/streams` |
| Просмотр и синхронизация настроек потока | `GET /api/streams/{name}`, `POST /api/streams`, `PUT /api/streams/{name}` |
| Удаление потока вместе с записью по явному запросу | `DELETE /api/streams/{name}?purge=true` |

## Ошибки

В JSON API проверяйте HTTP-статус и `error.code`. Текст `message` поясняет причину. Для `/api/sesamedvr/auth` используйте отдельную [таблицу ответов](#авторизация-запросов-sesamedvr).

```json
{"error":{"code":"validation_failed","message":"name is required"}}
```

| HTTP | `error.code` | Что проверить |
| --- | --- | --- |
| `400` | `invalid_json` | Проверьте синтаксис. Передайте JSON-объект с полями. |
| `401` | `unauthorized` | Проверьте статический токен или сеанс и состояние учётной записи. |
| `403` | `forbidden` | Требуется роль администратора. |
| `403` | `ip_denied` | Проверьте IP клиента и разрешённые сети. |
| `403` | `session_required` | При лимите сеансов запрашивайте `/playback` в активном сеансе. |
| `404` | `not_found` | Проверьте путь, ID и доступ. Чужая видеостена или недоступная камера также возвращает `404`. |
| `405` | `method_not_allowed` | Сверьте метод с таблицей операций. |
| `409` | `playback_unavailable` | Проверьте адрес и блокировку DVR, а также имя потока. |
| `409` | `login_exists`, `camera_name_exists`, `group_id_exists` | Проверьте конфликт логина, названия камеры или заданного ID группы. |
| `419` | `csrf_mismatch` | Обновите токен CSRF для текущего сеанса. |
| `422` | `validation_failed`, `invalid_stream_name` | Проверьте обязательные поля, формат имени и существование указанных ID. Если есть `field` и `missingIds`, исправьте эту связь. |
| `422` | `invalid_video_wall` | Смотрите `error.reason`. Возможны `wall.invalidName`, `wall.invalidGrid`, `wall.invalidSelection` и `wall.cameraUnavailable`. |
| `502` | `dvr_delete_failed` | Проверьте режим камеры и состояние потока на DVR перед повтором. |
| `500` | `internal_error` | Сохраните время запроса, метод и статус для диагностики, исключив токены и пароли. |

## Указатель методов

В указателе приведены полные пути. Запрос проверки прав к Portal выполняет SesameDVR.

| Путь | Методы | Раздел |
| --- | --- | --- |
| `/api/portal/v1` | GET | [GET /api/portal/v1](#get-apiportalv1) |
| `/api/portal/v1/audit` | GET | [GET /api/portal/v1/audit](#get-apiportalv1audit) |
| `/api/portal/v1/cameras` | GET, POST | [/api/portal/v1/cameras](#apiportalv1cameras) |
| `/api/portal/v1/cameras/{camera}` | GET, PUT, PATCH, DELETE | [Привязка и изменение камеры](#привязка-и-изменение-камеры) |
| `/api/portal/v1/cameras/{camera}/sync` | POST | [Как проверить синхронизацию](#как-проверить-синхронизацию) |
| `/api/portal/v1/cameras/{id}/playback` | GET | [GET /api/portal/v1/cameras/{id}/playback](#get-apiportalv1camerasidplayback) |
| `/api/portal/v1/dashboard` | GET, POST | [Мониторинг и аудит](#мониторинг-и-аудит) |
| `/api/portal/v1/favorites` | GET | [/api/portal/v1/favorites](#apiportalv1favorites) |
| `/api/portal/v1/favorites/{cameraId}` | PUT, POST, DELETE | [/api/portal/v1/favorites](#apiportalv1favorites) |
| `/api/portal/v1/groups` | GET, POST | [/api/portal/v1/groups](#apiportalv1groups) |
| `/api/portal/v1/groups/{id}` | GET, PATCH, PUT, DELETE | [/api/portal/v1/groups](#apiportalv1groups) |
| `/api/portal/v1/groups/{id}/cameras` | GET, PUT, PATCH, POST, DELETE | [Пользователи и камеры группы](#пользователи-и-камеры-группы) |
| `/api/portal/v1/groups/{id}/children` | GET, POST | [Пользователи и камеры группы](#пользователи-и-камеры-группы) |
| `/api/portal/v1/groups/{id}/users` | GET, PUT, PATCH, POST, DELETE | [Пользователи и камеры группы](#пользователи-и-камеры-группы) |
| `/api/portal/v1/me` | GET | [GET /api/portal/v1/me](#get-apiportalv1me) |
| `/api/portal/v1/servers` | GET, POST | [/api/portal/v1/servers](#apiportalv1servers) |
| `/api/portal/v1/servers/{id}` | GET, PATCH, PUT, DELETE | [/api/portal/v1/servers](#apiportalv1servers) |
| `/api/portal/v1/servers/{id}/check` | POST | [/api/portal/v1/servers](#apiportalv1servers) |
| `/api/portal/v1/servers/{id}/refresh` | POST | [/api/portal/v1/servers](#apiportalv1servers) |
| `/api/portal/v1/users` | GET, POST | [/api/portal/v1/users](#apiportalv1users) |
| `/api/portal/v1/users/{id}` | GET, PATCH, PUT, DELETE | [/api/portal/v1/users](#apiportalv1users) |
| `/api/portal/v1/users/{id}/static-token` | POST, DELETE | [Статический токен](#статический-токен) |
| `/api/portal/v1/video-walls` | GET, POST | [Видеостены: /api/portal/v1/video-walls](#видеостены-apiportalv1video-walls) |
| `/api/portal/v1/video-walls/{id}` | GET, PUT, PATCH, DELETE | [Видеостены: /api/portal/v1/video-walls](#видеостены-apiportalv1video-walls) |
| `/api/sesamedvr/auth` | GET | [GET /api/sesamedvr/auth](#get-apisesamedvrauth) |
