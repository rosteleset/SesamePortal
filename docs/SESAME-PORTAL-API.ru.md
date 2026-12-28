# SesamePortal External API

Этот документ описывает публичный HTTP API SesamePortal для внешних
интеграций. Основной namespace:

```text
/api/portal/v1
```

Для интеграций используйте методы из этого справочника. Адреса HTML-страниц
и обработчики форм веб-интерфейса могут меняться между версиями.

## Общие правила

Базовый URL в примерах:

```text
https://portal.example.com
```

JSON API принимает один из способов аутентификации:

```text
Authorization: Bearer <static-token>
```

Также поддерживаются headers:

```text
X-Portal-Token: <static-token>
X-Api-Token: <static-token>
```

Для запросов из браузера можно использовать session cookie `sesame_portal`.
Для внешних интеграций рекомендуется static token пользователя.

После обновления ранее выданные ссылки продолжают работать. Первый запрос
со старым статическим токеном может занять больше времени. При переносе или
восстановлении базы сохраните исходное значение `app_secret` из конфигурации
Portal. Оно необходимо для проверки токенов.

Daily playback tokens намеренно не принимаются JSON API. Они остаются только
для playback/auth-backend сценариев SesameDVR.

Для `video-walls` операции записи с session cookie требуют `X-CSRF-Token`
(или JSON-поле `csrf`) из текущей HTML-сессии. При аутентификации static token
CSRF не требуется. Остальные существующие JSON endpoints не используют CSRF.
Все ответы JSON API возвращаются с:

```text
Content-Type: application/json; charset=utf-8
Cache-Control: no-store
```

Формат ошибок единый:

```json
{
  "error": {
    "code": "validation_failed",
    "message": "name is required"
  }
}
```

## Роли и доступ

`admin`:

- видит все камеры и все группы;
- управляет пользователями, группами, DVR-серверами и камерами;
- имеет доступ ко всем административным JSON endpoints.

`user`:

- видит только незаблокированные камеры из своих незаблокированных групп;
- может читать доступные камеры и управлять своим избранным;
- не может менять административные сущности.

Ошибки доступа:

| Условие | HTTP | `error.code` |
| --- | --- | --- |
| Нет session/static token | `401` | `unauthorized` |
| Недостаточно прав | `403` | `forbidden` |
| Сущность не найдена | `404` | `not_found` |
| Конфликт с существующей сущностью | `409` | зависит от endpoint |
| Невалидный JSON | `400` | `invalid_json` |
| Ошибка валидации | `422` | `validation_failed` |
| Метод не поддержан | `405` | `method_not_allowed` |

## JSON API v1

### Видеостены: /api/portal/v1/video-walls

Эти JSON endpoints сохраняют раскладки, но не содержат команд активного
воспроизведения. Общие seek/pause/speed/LIVE передаются открытым embed-плеерам
через отдельный [браузерный протокол v1](VIDEO-WALL-PLAYBACK.md), без передачи
токенов в сообщениях. При `hide_archive=1` архивное управление недоступно.

Именованные персональные наборы камер. Все вошедшие пользователи могут создавать
свои видеостены. Обычный пользователь читает/меняет только свои; администратор
видит все. Чужой ID для обычного пользователя возвращает `404`, не раскрывая
существование объекта. Владелец неизменяемый; создание всегда от имени текущего
пользователя. Права камер определяются существующим наследованием групп.

| Метод | Endpoint | Результат |
| --- | --- | --- |
| `GET` | `/video-walls` | `data: [...]`, `pagination`; параметры `page`, `pageSize` (1–100) |
| `POST` | `/video-walls` | Создание, `201`, `data: {...}` |
| `GET` | `/video-walls/{id}` | Одна видеостена, `200`, `data: {...}` |
| `PUT`, `PATCH` | `/video-walls/{id}` | Обновление переданных полей, `200`, `data: {...}` |
| `DELETE` | `/video-walls/{id}` | Удаление, `204`, без тела |

В таблице endpoints указаны относительно `/api/portal/v1`.

```bash
curl -X POST 'https://portal.example.com/api/portal/v1/video-walls' \
  -H 'Authorization: Bearer <static-token>' \
  -H 'Content-Type: application/json' \
  -d '{"name":"Входы и парковка","rows":2,"columns":2,"cameraIds":[17,42,105]}'
```

Поля: `name` (1–255 символов), `rows` и `columns` (целые 1–6, по умолчанию 3),
`cameraIds` (упорядоченный непустой массив положительных ID без повторов).
Число камер не должно превышать `rows * columns`, максимум 36.
При обновлении пропущенные поля сохраняются. Все выбранные камеры должны быть
доступны и выполняющему запрос, и владельцу видеостены, включая редактирование
администратором. Блокированный DVR не может использоваться.

Ответ содержит `id`, `userId`, `ownerLogin`, `name`, `rows`, `columns`,
`cameraIds`, `createdAt`, `updatedAt`. `cameraIds` описывает сохранённые места:
после удаления камеры или отзыва прав ID остаётся в раскладке, но UI не отдаёт
плеер или название недоступной камеры. При сохранении такую камеру нужно убрать.
Токены, RTSP URL и management credentials в ответ не включаются.

Ошибки: `422 invalid_video_wall` с `reason` (`wall.invalidName`,
`wall.invalidGrid`, `wall.invalidSelection`, `wall.cameraUnavailable`),
`419 csrf_mismatch`, стандартные `401`, `404`, `405`.
Создание, изменение и удаление записываются в audit как `video_wall.create`,
`video_wall.update`, `video_wall.delete` с ID пользователя и IP.

Для списков поддерживаются `q`, `page`, `pageSize`/`page_size`, если это
применимо. `pageSize` ограничивается сервером, чтобы интеграция не могла
случайно забрать слишком большой объём данных одним запросом.

### GET /api/portal/v1

Возвращает краткое описание API и список ресурсов. Не требует auth.

### GET /api/portal/v1/me

Возвращает текущего пользователя.

Ответ:

```json
{
  "user": {
    "id": 1,
    "login": "admin",
    "role": "admin",
    "blocked": false,
    "hideArchive": false,
    "hasStaticToken": true,
    "groupIds": [1]
  }
}
```

### GET /api/portal/v1/dashboard

Admin only. Возвращает счётчики и настроенные SesameDVR servers вместе с
последними сохранёнными метриками.

### POST /api/portal/v1/dashboard

Admin only. Обновляет метрики DVR-серверов. Если передать `serverId`, обновляет
один сервер, иначе все незаблокированные.

Payload:

```json
{ "serverId": 1 }
```

### /api/portal/v1/users

Admin only.

| Method | Endpoint | Описание |
| --- | --- | --- |
| `GET` | `/users` | Список пользователей. Query: `q`, `groupId` / `groupID` / `group_id`, `page`, `pageSize`. |
| `POST` | `/users` | Создать пользователя. |
| `GET` | `/users/{id}` | Получить пользователя с `groupIds`. |
| `PATCH`/`PUT` | `/users/{id}` | Обновить пользователя. |
| `DELETE` | `/users/{id}` | Удалить пользователя. |
| `POST` | `/users/{id}/static-token` | Выпустить static token. Token показывается один раз. Если token уже был, он заменяется. |
| `DELETE` | `/users/{id}/static-token` | Отозвать static token. |

Query для списка:

| Параметр | Описание |
| --- | --- |
| `q` | Регистронезависимый поиск по `login`, `role` или `adminComment`. |
| `groupId`, `groupID`, `group_id` | Фильтрация пользователей по группе. Включает пользователей выбранной группы и всех её подгрупп. |
| `page`, `pageSize` | Пагинация. |

Операции со static token пишутся в audit: первый выпуск -
`user.static_token.issue`, замена существующего token -
`user.static_token.replace`, отзыв - `user.static_token.revoke`. Сам token в
журнал не записывается.

Payload создания/обновления:

```json
{
  "login": "operator",
  "password": "secret123",
  "role": "user",
  "blocked": false,
  "hideArchive": false,
  "skipMp4Watermark": false,
  "ptzAllowed": false,
  "playbackIpRanges": "",
  "maxSessions": 0,
  "adminComment": "видно только администраторам",
  "groupIds": [1, 2, 3]
}
```

При обновлении пустой или отсутствующий `password` оставляет текущий пароль.
`adminComment` сохраняет внутренний комментарий администратора и возвращается
только из admin-only endpoints `/api/portal/v1/users`.
`playbackIpRanges` задаёт разрешённые для портала, API и просмотра адреса IPv4/IPv6 или сети CIDR
строкой через пробел, запятую или перевод строки. Пустая строка снимает ограничение.
При авторизации потока Portal сравнивает с этим списком верхнеуровневый параметр
`ip` от DVR. При заданном списке отсутствующий или некорректный адрес даёт `403`.
Для входа, восстановления cookie и защищённых запросов портал берёт `REMOTE_ADDR`.
За обратным прокси нормализуйте его в nginx только для доверенных прокси.
Клиентские заголовки не являются источником адреса для этой проверки.

`maxSessions` задаёт число одновременных входов в браузере. Принимает
целое число от 0. Значение по умолчанию `0` снимает ограничение. Вкладки
одного профиля с общим сеансом занимают одно место.

Уменьшение лимита оставляет действующие сеансы в силе. Например, при
смене `2` на `1` можно [завершить один сеанс в карточке пользователя](user-manual/index.html#portal-sessions)
и оставить второй. Новый вход с третьего устройства потребует завершить
оба активных сеанса. Закрытие вкладки само по себе не освобождает место.
Активность в Portal и разрешённые запросы просмотра продлевают сеанс.
После 30 минут простоя место освобождается. Сохранённый вход может занять
свободное место при следующем обращении.

Выход и отзыв отдельного сеанса отменяют сохранённый вход на этом устройстве.
Смена пароля и блокировка учётной записи затрагивают все устройства.
Bearer для служебного API не занимает места, но подчиняется IP-списку. При
ненулевом лимите для просмотра требуется действующий сеансовый токен.

Для HLS (включая failover) при пустом IP-списке лимит сессий сам по себе
не требует `segmentTokenAuthEnabled`: портал проверяет сессионный токен при
авторизации плейлиста как для live, так и для архива. Если защита сегментов
выключена, после отзыва сессии уже выданный плейлист может продолжать играть.
При непустом IP-списке DVR должен подтвердить `protected_segments=1`; иначе
портал отвечает `403 protected_segments_required`. Перед включением IP-списка
обновите DVR и nginx-шаблон, настройте для камер `authBackend` портала и
включите `segmentTokenAuthEnabled`.

Для WebRTC/RTSP при пустом IP-списке и `maxSessions=0` старый DVR передаёт сессионный токен порталу
без признака `supports_session_recheck` и получает прежний ответ `200 ok`.
Это разрешение только при подключении: после выхода или отзыва уже открытый поток
может продолжаться до разрыва. Новый DVR передаёт `supports_session_recheck=1`
и получает разрешение с периодической перепроверкой, даже для пользователя без
ограничений. Portal не выдаёт браузеру общий суточный токен в качестве замены.

Для WebRTC/RTSP при заданном лимите сессий или IP-списке DVR должен
поддерживать повторную проверку сеанса. Проверяется исходный IP запроса
HTTP/RTSP. Адрес ICE-кандидата для этой проверки не используется.
При `maxSessions=0` и пустом IP-списке для **статического** токена Portal
не запрашивает периодическую проверку соединения.

Portal применяет изменённые права при следующем запросе авторизации от DVR.
Для HLS учитывайте [срок кеширования разрешений и проверку сегментов](sesame-dvr-api.ru.md#доступ-к-сегментам-hls).
При отказе в продлении сеанса DVR закрывает соответствующее соединение
WebRTC/RTSP. Уже загруженные данные остаются у клиента.

`hideArchive=true` сохраняет доступ к эфиру. При авторизации через Portal
DVR показывает архив как отключённый. Запросы архива по HLS и выгрузки
MP4 запрещены. Для каждой новой выгрузки DVR запрашивает отдельное разрешение.

`skipMp4Watermark=true` (alias `skip_mp4_watermark`) соответствует флажку
«Не встраивать водяной знак при скачивании MP4» в настройках пользователя.
Исключение действует для MP4 из архива и таймлапса со всех доступных пользователю
камер. Оно не открывает доступ к архиву и не скрывает знак в плеере или на
видеостене. По умолчанию `false` для новых и существующих пользователей.
Если поле не передано при PATCH/PUT, значение сохраняется.

Если передан `groupIds`, Portal полностью заменяет список групп пользователя
указанным массивом id. Если `groupIds` отсутствует, членство пользователя в
группах не меняется.

`ptzAllowed` (alias `ptz_allowed`) задаёт разрешение PTZ. По умолчанию false
для новых и существующих пользователей. Отсутствующее поле при PATCH/PUT
сохраняет прежнее значение. Для роли `admin` PTZ разрешён независимо от флага,
но блокировки пользователя/камеры и проверки доступа продолжают действовать.

### /api/portal/v1/groups

Admin only.

| Method | Endpoint | Описание |
| --- | --- | --- |
| `GET` | `/groups` | Список групп. Query: `q`, `page`, `pageSize`. |
| `POST` | `/groups` | Создать группу. |
| `GET` | `/groups/{id}` | Получить группу с `userIds` и `cameraIds`. |
| `PATCH`/`PUT` | `/groups/{id}` | Обновить группу. |
| `DELETE` | `/groups/{id}` | Удалить группу. |
| `GET` | `/groups/{id}/children` | Получить прямые подгруппы группы по group id. |
| `POST` | `/groups/{id}/children` | Создать подгруппу внутри группы по group id. |
| `GET` | `/groups/{id}/users` | Получить пользователей группы по group id. |
| `PUT`/`PATCH` | `/groups/{id}/users` | Полностью заменить список пользователей группы. |
| `POST` | `/groups/{id}/users` | Добавить пользователей в группу. |
| `DELETE` | `/groups/{id}/users` | Удалить пользователей из группы. |
| `GET` | `/groups/{id}/cameras` | Получить камеры группы по group id. |
| `PUT`/`PATCH` | `/groups/{id}/cameras` | Полностью заменить список камер группы. |
| `POST` | `/groups/{id}/cameras` | Добавить камеры в группу. |
| `DELETE` | `/groups/{id}/cameras` | Удалить камеры из группы. |

Payload создания/обновления:

```json
{
  "id": 1001,
  "name": "Operators",
  "parentGroupId": null,
  "description": "Main operator group",
  "blocked": false,
  "userIds": [2, 3],
  "cameraIds": [10, 11]
}
```

`id` в объекте группы - это стабильный group id из Portal DB. Его нужно
использовать в endpoints `/groups/{id}` и `/groups/{id}/...`.

`name` - отображаемое название группы, а не уникальный идентификатор.
Одинаковые названия групп разрешены, в том числе на одном уровне дерева.
Внешние интеграции должны различать группы только по `id`; для отображения
человеку можно дополнительно использовать `parentGroupId`, путь группы или
собственный внешний mapping.

При создании группы `id` можно явно передать в payload. Это полезно для внешних
интеграций, которые синхронизируют группы из своей системы. Если `id` не
передан, Portal сгенерирует его автоматически. Явный `id` должен быть
положительным integer и не должен уже существовать; при конфликте Portal
вернёт `409 group_id_exists`. При обновлении группы менять `id` нельзя:
`PATCH`/`PUT /groups/{id}` с другим `id` вернёт `422 validation_failed`.

`parentGroupId` задаёт родительскую группу. `null`, `0` или пустое значение
делают группу корневой. Portal не позволит назначить родителем саму группу или
её подгруппу, чтобы не создать цикл.

`userIds` и `cameraIds` заменяют связи только если ключ передан в payload.
Membership, выданный пользователю на группу, распространяется на активные
подгруппы этой группы. Фильтр камер `filter=group:{id}` также включает камеры
из всех подгрупп выбранной группы.

Пример объекта группы в ответе:

```json
{
  "id": 1,
  "parentGroupId": null,
  "parentGroupName": null,
  "name": "Operators",
  "description": "Main operator group",
  "blocked": false,
  "createdAt": "2026-05-26T12:00:00+00:00",
  "childGroupIds": [4],
  "children": [
    {
      "id": 4,
      "parentGroupId": 1,
      "parentGroupName": "Operators",
      "name": "Night shift",
      "description": "",
      "blocked": false,
      "createdAt": "2026-05-26T12:10:00+00:00"
    }
  ],
  "userIds": [2, 3],
  "cameraIds": [10, 11]
}
```

Membership endpoints принимают `userIds`, `cameraIds` или универсальный ключ
`ids`. `PUT`/`PATCH` заменяет весь список, `POST` добавляет переданные ID,
`DELETE` удаляет только переданные ID. Для полной очистки передайте пустой
список через `PUT`/`PATCH`.

Примеры:

```http
GET /api/portal/v1/groups/1/users
PUT /api/portal/v1/groups/1/users
Content-Type: application/json

{ "userIds": [2, 3] }
```

```http
GET /api/portal/v1/groups/1/cameras
POST /api/portal/v1/groups/1/cameras
Content-Type: application/json

{ "cameraIds": [10, 11] }
```

Ответ `/groups/{id}/children`:

```json
{
  "group": {
    "id": 1,
    "parentGroupId": null,
    "parentGroupName": null,
    "name": "Operators",
    "description": "Main operator group",
    "blocked": false,
    "createdAt": "2026-05-26T12:00:00+00:00"
  },
  "childGroupIds": [4],
  "children": [
    {
      "id": 4,
      "parentGroupId": 1,
      "parentGroupName": "Operators",
      "name": "Night shift",
      "description": "",
      "blocked": false,
      "createdAt": "2026-05-26T12:10:00+00:00"
    }
  ]
}
```

`POST /groups/{id}/children` принимает тот же payload, что и создание группы,
включая опциональный явный `id`, но `parentGroupId` принудительно
устанавливается в `{id}`.

Ответ `/groups/{id}/users`:

```json
{
  "group": {
    "id": 1,
    "name": "Operators",
    "description": "Main operator group",
    "blocked": false,
    "userIds": [2, 3],
    "cameraIds": [10, 11]
  },
  "userIds": [2, 3],
  "users": [
    { "id": 2, "login": "operator", "role": "user", "blocked": false }
  ]
}
```

### /api/portal/v1/servers

Admin only. Управление SesameDVR-серверами, которые Portal использует для
preview/playback/sync.

| Method | Endpoint | Описание |
| --- | --- | --- |
| `GET` | `/servers` | Список серверов. |
| `POST` | `/servers` | Создать сервер. |
| `GET` | `/servers/{id}` | Детали сервера с `lastMetrics`. |
| `PATCH`/`PUT` | `/servers/{id}` | Обновить сервер. |
| `DELETE` | `/servers/{id}` | Удалить сервер. |
| `POST` | `/servers/{id}/check` | Проверить `GET /api/system/version` на DVR. |
| `POST` | `/servers/{id}/refresh` | Обновить version/status/streams метрики DVR. |

Payload:

```json
{
  "name": "Main DVR",
  "baseUrl": "https://dvr.example.com",
  "managementToken": "secret-token",
  "blocked": false
}
```

При обновлении отсутствующий `managementToken` оставляет старый token. Пустой
`managementToken` очищает token.

### /api/portal/v1/cameras

`GET` доступен обычным пользователям и admin. Изменение камер требует admin.

| Method | Endpoint | Описание |
| --- | --- | --- |
| `GET` | `/cameras` | Список камер. Для user только доступные камеры. |
| `POST` | `/cameras` | Создать камеру и, по умолчанию, синхронизировать stream на DVR. |
| `GET` | `/cameras/{id-or-name}` | Детали камеры с `groupIds`. |
| `GET` | `/cameras/{id}/playback` | Ссылки на плеер, прямой эфир и превью доступной пользователю камеры. |
| `PATCH`/`PUT` | `/cameras/{id-or-name}` | Обновить камеру. |
| `DELETE` | `/cameras/{id-or-name}` | Удалить камеру из Portal. |
| `POST` | `/cameras/{id-or-name}/sync` | Повторно синхронизировать камеру с DVR. |

Query для списка:

| Параметр | Описание |
| --- | --- |
| `scope=accessible` | Даже для admin вернуть только viewer-доступную выборку. |
| `filter` | `all`, `favorites`, `group:<id>`. Фильтр по группе включает её подгруппы и применяется также для admin. Для совместимости можно передать просто числовой id группы как `filter=<id>`. |
| `groupIds` | CSV-список групп, например `groupIds=123,456,789`. Возвращает камеры, входящие хотя бы в одну из указанных групп или их подгрупп. Имеет приоритет над `groupId` и `filter`. |
| `groupId`, `groupID`, `group_id` | Альтернатива `filter=group:<id>` для фильтрации камер по группе. Имеет приоритет над `filter`. |
| `q` | Регистронезависимый поиск по названию камеры (`displayName`/`name`), техническому имени потока `dvrStreamName` или IP/URL источника. |
| `page`, `pageSize` | Пагинация. |

`id-or-name` ищется так:

1. Если segment выглядит как положительный integer и камера с таким `id`
   существует, используется она.
2. Если `id` не найден или segment не numeric, Portal ищет точное совпадение
   по `dvrStreamName`, затем по `displayName`/`name`.

При конфликте `id` имеет приоритет. Для стабильных внешних интеграций лучше
использовать `id` или технический `dvrStreamName`, потому что человекочитаемые
названия могут меняться.

Payload камеры:

```json
{
  "displayName": "Entrance",
  "sourceUrl": "rtsp://camera/stream1",
  "serverId": 1,
  "serverSelection": "manual",
  "dvrControlMode": "managed",
  "dvrStreamName": "entrance",
  "retentionDays": "7d",
  "archiveEnabled": true,
  "webrtcFastStart": true,
  "eventArchiveRetentionEnabled": true,
  "eventArchiveMaxMb": 1024,
  "eventArchiveMaxDuration": "6h",
  "eventArchiveMaxAge": "30d",
  "timelapseEnabled": true,
  "timelapseFramesPerHour": 60,
  "timelapseRetentionDays": "30d",
  "timelapsePlaybackFps": 25,
  "directArchiveVideoTimelineRepairMode": "auto",
  "audioCodec": "copy",
  "latitude": 55.751244,
  "longitude": 37.618423,
  "directionDeg": 90,
  "viewAngleDeg": 60,
  "watermarkEnabled": true,
  "watermarkIntensity": 16,
  "blocked": false,
  "groupIds": [1, 2],
  "sync": true
}
```

`displayName` - человекочитаемое название потока в SesameDVR. Для обратной
совместимости вместо него можно передавать старое поле `name`. Portal сохраняет
это значение как имя камеры. Если `displayName`/`name` не передан, имя камеры
берётся из технического `dvrStreamName`.

`dvrStreamName` - техническое имя потока в SesameDVR и playback URL. Допустимы
только `A-Z`, `a-z`, `0-9`, `.`, `-` и `_`, максимум 128 символов. Если оно не
передано, Portal сгенерирует валидное имя из `displayName`/`name`.

`watermarkEnabled=true` включает показ логина текущего пользователя поверх
видео в Portal. `watermarkIntensity` задаёт интенсивность от `1` до `100`
процентов, по умолчанию `16`. Для отображения в плеере перекодирование
не требуется. При выгрузке через совместимый DVR эта же настройка управляет
[маркировкой MP4](#маркировка-mp4).

`archiveEnabled=false` сохраняет камеру в Portal и при синхронизации передаёт в
SesameDVR флаг `archiveEnabled=false`. Это позволяет создать stream в DVR без
долговременной записи архива. Для совместимости принимается alias
`archive_enabled`.

Дополнительные DVR-настройки потока сохраняются в Portal и передаются в
SesameDVR при `sync=true`:

| Поле | Alias | Описание |
| --- | --- | --- |
| `webrtcFastStart` | `webrtc_fast_start` | Включает WebRTC FastStart для потока. |
| `eventArchiveRetentionEnabled` | `event_archive_retention_enabled` | Включает сохранение архива по событиям. |
| `eventArchiveMaxMb` | `event_archive_max_mb` | Лимит размера event-архива в MB, `null`/пусто - без override. |
| `eventArchiveMaxBytes` | `event_archive_max_bytes` | Старое имя для лимита размера event-архива в bytes; поддерживается для совместимости. |
| `eventArchiveMaxDuration` | `event_archive_max_duration` | Максимальная длительность event-архива, например `6h`. |
| `eventArchiveMaxAge` | `event_archive_max_age` | Срок хранения event-архива, например `30d`. |
| `timelapseEnabled` | `timelapse_enabled` | Включает запись timelapse. |
| `timelapseFramesPerHour` | `timelapse_frames_per_hour` | Положительное число кадров в час, по умолчанию `60`. |
| `timelapseRetentionDays` | `timelapse_retention_days` | Срок хранения timelapse, например `30d`; пусто - стандарт SesameDVR. |
| `timelapsePlaybackFps` | `timelapse_playback_fps` | Положительный FPS воспроизведения timelapse, по умолчанию `25`. |
| `directArchiveVideoTimelineRepairMode` | `direct_archive_video_timeline_repair_mode` | `auto`, `always`, `off` или `null` для стандартного поведения DVR. |
| `audioCodec` | `audio_codec` | `copy` для копирования исходного audio или `aac` для транскодирования AAC. |

Для уже настроенного на DVR потока передайте `dvrControlMode: "read_only"`,
идентификатор сервера и точное имя потока. Портал сохранит карточку камеры
и не изменит источник на сервере.

```json
{
  "displayName": "Склад",
  "serverId": 1,
  "dvrControlMode": "read_only",
  "dvrStreamName": "warehouse-01"
}
```

Для создания или настройки потока через Portal используйте `managed`
с полем `sourceUrl`. При передаче неподдерживаемого режима запрос
отклоняется с `422 validation_failed`.

`sync=false` или `skipSync=true` сохраняет камеру без немедленного DVR sync.
Для камеры `managed` запрос `DELETE /cameras/{id-or-name}?purge=true`
дополнительно вызывает `DELETE /api/streams/<name>?purge=true` на DVR.
В режиме `read_only` удаление потока с DVR через Portal недоступно.
Удаление карточки из Portal оставит поток и архив на DVR.
В ответе API камеры поле `blocked` относится к блокировке в Portal.
Для потока `read_only` проверяйте его отдельно от `enabled` в DVR.
Например, DVR может продолжать запись при закрытом доступе через Portal.
[Как проверить доступ под учётной записью пользователя](user-manual/index.html#portal-sessions).

### GET /api/portal/v1/cameras/{id}/playback

Передайте числовой ID камеры в портале и статический токен пользователя. Портал
подставит публичный адрес привязанного DVR и техническое имя потока.

```bash
curl -H "Authorization: Bearer $TOKEN" \
  https://portal.example.com/api/portal/v1/cameras/133/playback
```

Пример ответа для камеры с техническим именем `43959`. В примере токен сокращён.

```json
{
  "cameraId": 133,
  "serverId": 1,
  "dvrStreamName": "43959",
  "urls": {
    "embed": "https://dvr.example.com/43959/embed.html?dvr=true&token=sp_...",
    "hls": "https://dvr.example.com/43959/index.m3u8?token=sp_...",
    "hlsFmp4": "https://dvr.example.com/43959/index.fmp4.m3u8?token=sp_...",
    "hlsMpegTs": "https://dvr.example.com/43959/index.ts.m3u8?token=sp_...",
    "llHls": "https://dvr.example.com/43959/llhls.m3u8?token=sp_...",
    "whep": "https://dvr.example.com/43959/whep?token=sp_...",
    "previewMp4": "https://dvr.example.com/43959/preview.mp4?token=sp_..."
  }
}
```

`embed` подходит для `iframe.src`, а `hls`, `hlsFmp4`, `hlsMpegTs` и
`llHls` — для HLS-плеера. Для WebRTC клиент отправляет SDP offer на `whep`
методом `POST` с `Content-Type: application/sdp`. Доступность конкретного
формата зависит от конфигурации DVR и потока.

Ссылки содержат переданный токен, поэтому получатель ссылки получает его права.
При входе через сессионную cookie ссылки содержат непрозрачный токен именно
этого входа. Это bearer: сама привязка не защищает от копирования ссылки из
активной сессии в другой браузер в разрешённой сети.
Если пользователю скрыт архив, у ссылки плеера будет `dvr=false`.
Ответ использует `Cache-Control: no-store`.

Запрос без действительной авторизации получает `401`, неизвестный ID или
недоступная пользователю камера — `404`. Если у камеры отсутствует адрес
воспроизведения или её DVR заблокирован, портал возвращает `409 playback_unavailable`.

### /api/portal/v1/favorites

Работает от имени текущего пользователя.

| Method | Endpoint | Описание |
| --- | --- | --- |
| `GET` | `/favorites` | Список избранных доступных камер. |
| `PUT`/`POST` | `/favorites/{cameraId}` | Добавить камеру в избранное. |
| `DELETE` | `/favorites/{cameraId}` | Удалить камеру из избранного. |

### GET /api/portal/v1/audit

Admin only. Возвращает журнал действий.

При входе Portal пишет `auth.login` или `auth.login_failed` с логином и IP.
Событие `archive.download` означает, что Portal разрешил пользователю запрос
обычного архивного MP4 и распознал путь к файлу. Оно может появиться даже при
последующей ошибке выдачи. Для таймлапса и доступа по токену абонента RBT
это событие не создаётся.

Query:

| Параметр | Описание |
| --- | --- |
| `q` | Поиск по action, actor login или details. |
| `action` | Фильтр по action. |
| `actor` | ID пользователя. |
| `page`, `pageSize` | Пагинация. |

### Примеры

```bash
curl -H "Authorization: Bearer $TOKEN" \
  https://portal.example.com/api/portal/v1/cameras?scope=accessible
```

```bash
curl -X PATCH \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"archiveEnabled":false}' \
  https://portal.example.com/api/portal/v1/cameras/10
```

```bash
curl -H "Authorization: Bearer $TOKEN" \
  https://portal.example.com/api/portal/v1/cameras/entrance
```

## SesameDVR auth-backend API

### GET /api/sesamedvr/auth

Machine-facing endpoint для SesameDVR auth backend. DVR вызывает его перед
выдачей playback/live/archive/preview/PTZ доступа, чтобы Portal проверил token
пользователя и права на конкретный stream.

Аутентификация здесь не через session cookie, а через playback token в query.
CSRF не используется.

Token можно передать одним из способов:

| Способ | Описание |
| --- | --- |
| `token=<value>` | Основной вариант. |
| `auth_token=<value>` | Alias. |
| `playback_token=<value>` | Alias. |
| `qs=<query-string>` | Portal распарсит query string и найдёт `token`, `auth_token` или `playback_token`. |
| `uri=<url-or-path>` / `path=<url-or-path>` / `request_uri=<url-or-path>` | Portal распарсит query из этого значения и найдёт token aliases. |
| `original_uri=<url-or-path>` | Alias для оригинального URI запроса. |

Stream/camera можно передать одним из способов:

| Способ | Описание |
| --- | --- |
| `camera=<name>` | Имя камеры или `dvr_stream_name`. |
| `stream=<name>` | Alias. |
| `name=<name>` | Alias. |
| `uri=<url-or-path>` / `path=<url-or-path>` / `request_uri=<url-or-path>` | Portal берёт первый path segment как имя stream. |
| `original_uri=<url-or-path>` | Alias для оригинального URI запроса. |

Проверка доступа:

1. Portal проверяет активную сессию для токена `ps1_`. Для пользователей без
   лимита сессий также поддерживаются daily, previous daily в overlap-окне
   00:00-05:59 timezone Portal и static token.
2. Пользователь должен быть не заблокирован.
3. Обычно камера должна существовать, быть не заблокированной и совпасть по
   `dvr_stream_name` или `name`.
4. Для обычного пользователя камера должна входить хотя бы в одну его
   незаблокированную группу. Admin проходит проверку доступа ко всем
   незаблокированным камерам.
5. Исключение для внешних интеграций: static token незаблокированного admin
   пользователя может авторизовать stream, которого ещё нет в Portal. Daily
   token, previous daily token и static token обычного пользователя для
   неизвестного stream по-прежнему получают `403`.

Ответы:

| Условие | HTTP | Body |
| --- | --- | --- |
| Доступ разрешён, обычный playback-запрос | `200` | `ok\n` |
| Доступ к потоку разрешён, `proto=ptz` | `200` | JSON с boolean `ptz_allowed` и строковым `user_id` |
| Доступ разрешён, но пользователю скрыт архив | `200` | JSON capability Flussonic с `allowed_dvr_ranges: []` |
| Пользователю скрыт архив и запрошен прямой archive HLS/MP4 media/export | `403` | `archive_denied\n` |
| Token пустой/неверный, stream пустой, камера недоступна | `403` | `denied\n` |

Для `proto=ptz` после проверки токена и доступа к stream возвращается отдельное
разрешение PTZ: true для роли `admin` или включённого атрибута `ptzAllowed`,
false для остальных пользователей. Пример разрешения:

```json
{
  "ptz_allowed": true,
  "user_id": "42"
}
```

`user_id` берётся из записи пользователя в Portal, а не из query-параметров.
Он одинаков для daily/static token одного пользователя и не меняется при
ротации токена, поэтому DVR сохраняет общую идентичность пользователя в очереди.
При `hideArchive=true` в PTZ-ответ также добавляется `allowed_dvr_ranges: []`;
запрет прямого доступа к архиву сохраняется. Ответы на обычные playback-запросы
не меняются. Наличие PTZ у камеры, включение PTZ на потоке, лицензию и очередь
проверяет сам DVR: разрешение Portal не включает PTZ на неподдерживаемой камере.

Capability body для пользователя с `hideArchive=true`:

```json
{
  "allowed_dvr_ranges": []
}
```

Для конкретного deployment можно дополнительно настроить структурированные
overlay-элементы плеера. По умолчанию параметр отсутствует, поэтому обычная
установка Portal не меняет внешний вид SesameDVR player. Настройка задаётся
только в локальном `config.php`, который installer/updater не заменяет:

```php
'hidden_archive_player_overlays' => [[
    'type' => 'imageLink',
    'href' => 'https://video.example.org',
    'imageUrl' => 'https://video.example.org/player/logo.png',
    'target' => '_blank',
    'alt' => 'Видеонаблюдение',
    'position' => [
        'top' => '0%',
        'right' => '10%',
        'width' => '20%',
        'maxWidth' => '500px',
    ],
]],
```

Portal добавляет `playerOverlays` только в `proto=player` capability-ответ и
только когда у авторизованного пользователя включён `hideArchive`. Произвольный
HTML backend не передаёт: SesameDVR создаёт разрешённые элементы из
структурированного описания. Процентные координаты и размеры считаются от
фактического прямоугольника видеокадра, поэтому сохраняются при повороте экрана
и не включают чёрные поля `object-fit: contain`.

SesameDVR использует этот ответ для `playback_info.json`,
`recording_status.json`, `timeline_ranges.json`, `motion_events.json` и
`timelapse_segments.json`: endpoints остаются `200`, но возвращают пустое
состояние архива/таймлайна, чтобы embed player не показывал архив и доступный
time-range.

Если доступ разрешён и оригинальный URI соответствует
`/<stream>/archive-<from>-<duration>.mp4`, Portal пишет в audit событие
`archive.download` с actor user, `camera_id`, `stream`, `from`, `duration`,
методом и IP (`X-Forwarded-For`/`X-Real-IP`/`REMOTE_ADDR`). Для этого DVR/nginx
должен передавать оригинальный URI в `uri`, `path`, `request_uri`,
`original_uri` или заголовке `X-Original-URI`. Значения `from` и `duration`
относятся к запрошенной записи. IP может принадлежать DVR или прокси.
[Пример в журнале Portal](user-manual/index.html#export-watermark).

Примеры:

```bash
curl 'https://portal.example.com/api/sesamedvr/auth?token=<token>&stream=camera-1'
```

```bash
curl 'https://portal.example.com/api/sesamedvr/auth?uri=/camera-1/embed.html?token=<token>'
```

### Маркировка MP4

Если SesameDVR и SesamePortal поддерживают маркировку, при выгрузке
архива или таймлапса пользователем DVR отдельно
запрашивает у Portal разрешение с `operation=archive_mp4_export`,
`proto=hls`, `dvr=true` и `uri` без строки запроса. Решение для HLS-плейлиста
из кеша к этому запросу не применяется.

Если камера требует водяной знак, доступ разрешён и у пользователя нет
исключения `skipMp4Watermark`, Portal берёт логин из
учётной записи, интенсивность — из настроек камеры и возвращает, например,

```json
{"export_watermark":{"login":"demo_operator","intensity":16}}
```

Если на камере знак отключён или у пользователя включено исключение,
Portal возвращает обычный ответ `ok` без `export_watermark`. При скрытом
архиве Portal отклоняет экспорт с `403 archive_denied`. Если запрос идёт
с токеном клиента RBT, а для камеры нужен персональный логин, Portal
возвращает `403 watermark_identity_required`. Для работы функции нужны
совместимые версии обоих компонентов.

## Outbound SesameDVR API calls

Portal использует следующие методы API управления SesameDVR.

- `GET /api/system/version`;
- `GET /api/system/status`;
- `GET /api/streams`;
- `GET /api/streams/<name>`;
- `POST /api/streams`;
- `PUT /api/streams/<name>`;
- `DELETE /api/streams/<name>?purge=true`.

Portal передаёт management token в header:

```text
X-Management-Token: <token>
```

SesamePortal хранит токен управления DVR в зашифрованном виде.
