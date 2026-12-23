# HTTP API SesameDVR для интеграций

Справочник описывает управление камерами, просмотр видео и работу с архивом
через HTTP. Сверено с SesameDVR по состоянию на 20 декабря 2026 года.
На своём сервере проверьте `GET /api/system/version` и `GET /api/system/features`. Доступность
отдельных функций зависит от версии DVR, лицензии и настроек потока.

[Первый запрос](#первый-запрос) · [Потоки](#потоки) · [Шаблоны](#шаблоны)
· [Авторизация просмотра](#авторизация-просмотра) · [Видео и архив](#видео-и-архив)
· [ONVIF и PTZ](#onvif-и-ptz) · [SesameAgent v2](#sesameagent-v2)
· [Dahua Auto Register](#dahua-auto-register) · [Flussonic API](#flussonic-api)
· [Хранилище](#хранилище) · [Мониторинг](#мониторинг) · [Ошибки](#ошибки)

## Первый запрос

Используйте HTTPS-адрес **сервера SesameDVR**. Для API самого портала
см. [SesamePortal API](SESAME-PORTAL-API.ru.md).

| Задача | Как передать права доступа |
| --- | --- |
| Управлять потоками и получать состояние сервера | Заголовок `Authorization: Bearer <management-token>` или `X-Management-Token: <management-token>`. Для удалённого клиента на DVR должен быть разрешён удалённый доступ к управлению. |
| Смотреть видео или скачивать архив | Параметр `token` со значением токена просмотра в соответствии с настройками потока. |
| Получать метрики | Отдельная [авторизация для /metrics](prometheus-metrics-endpoint.ru.md). |

Далее `DVR_TOKEN` — токен управления, `VIEW_TOKEN` — токен просмотра.
Задайте их в окружении клиента. Не вставляйте токен управления в адрес
плеера и не передавайте его в браузер зрителя.

Запросите список потоков. Подставьте адрес своего сервера вместо демонстрационного.

```bash
DVR_URL='https://dvr.example.org'
curl --fail-with-body --silent --show-error \
  -H "Authorization: Bearer $DVR_TOKEN" \
  "$DVR_URL/api/streams"
```

Ответ `200 OK` содержит массив `streams`. Ниже показана часть полей одного потока.

```json
{
  "streams": [
    {
      "name": "entrance-01",
      "displayName": "Главный вход",
      "enabled": true,
      "running": true,
      "archiveEnabled": true
    }
  ]
}
```

`enabled` показывает, включён ли поток в настройках, `running` — запущен ли
приём. Чтобы убедиться, что **появилась запись**, проверьте конец последнего
[интервала архива](#как-найти-и-скачать-запись).

### Формат запросов

- Обозначения в фигурных скобках заменяйте значениями. Например,
  `/api/streams/{name}` для камеры из примера — `/api/streams/entrance-01`.
  Кодируйте каждый параметр пути и строки запроса по правилам URL.
- Для JSON передавайте `Content-Type: application/json`. Если загружаете
  медиафайл, передавайте байты файла с соответствующим типом содержимого.
- По умолчанию время архива задаётся в секундах Unix. Поля с суффиксом
  `Ms` используют миллисекунды. Указывайте часовой пояс в датах ISO 8601.
- В ответах могут появляться дополнительные поля. Сохраняйте различие
  между нулём, `null` и отсутствующим значением.

## Потоки

### Добавление RTSP-камеры

Пример тела `POST /api/streams` для записи на семь дней. Замените адрес камеры
своим. Пример предполагает, что на сервере уже настроен Auth Backend.

```json
{
  "name": "entrance-01",
  "displayName": "Главный вход",
  "sourceType": "direct",
  "source": "rtsp://camera.example.org:554/live",
  "rtspTransport": "tcp",
  "enabled": true,
  "archiveEnabled": true,
  "retentionDays": 7,
  "authMode": "authBackend"
}
```

Сохраните тело запроса как `camera.json`. Команда создаёт поток на выбранном DVR.

```bash
curl --fail-with-body --silent --show-error \
  -H "Authorization: Bearer $DVR_TOKEN" \
  -H 'Content-Type: application/json' \
  --data-binary @camera.json "$DVR_URL/api/streams"
```

При успехе DVR возвращает `201 Created` и объект потока. Проверьте его
через `GET /api/streams/entrance-01`. Поле `name` служит идентификатором в URL.
Для названий на русском языке используйте `displayName`.

### Управление потоком

| Метод и путь | Назначение |
| --- | --- |
| `GET /api/streams` | Список потоков в поле `streams`. |
| `GET /api/streams/{name}` | Настройки и текущее состояние одного потока. |
| `POST /api/streams` | Создать поток. |
| `PATCH /api/streams/{name}` | Изменить переданные поля. Например, `{"displayName":"Северный вход"}`. |
| `PUT /api/streams/{name}` | Обновить существующий поток. |
| `POST /api/streams/{name}/start` | Запустить приём без изменения `enabled`. |
| `POST /api/streams/{name}/stop` | Остановить приём без изменения `enabled`. |
| `POST /api/streams/{name}/restart` | Перезапустить приём. |
| `POST /api/streams/{name}/enable` | Включить поток в конфигурации и запустить его. |
| `POST /api/streams/{name}/disable` | Выключить поток с сохранением настроек. |
| `DELETE /api/streams/{name}` | Удалить конфигурацию потока. По умолчанию архив сохраняется. |
| `GET /api/streams/{name}/logs` | Журнал потока. Число записей ограничивает `limit`. |
| `GET /api/streams/{name}/ffprobe` | Последние сведения о видео и звуке. |
| `POST /api/streams/{name}/ffprobe` | Запросить новую проверку источника. |

> **Удаление архива.** Параметр `purge=true` или `purgeArchive=true` при
> удалении потока запрашивает также удаление записей. Для временной
> остановки используйте `stop`, для отключения до следующего включения — `disable`.

### Типы источников

| `sourceType` | Что передать |
| --- | --- |
| `direct` | Адрес источника в `source`, например RTSP или HTTP(S). Для RTSP доступен `rtspTransport` со значением `tcp` или `udp`. Для HLS с сегментами fMP4 укажите HTTP(S)-адрес плейлиста. |
| `udp_multicast` | MPEG-TS по UDP или RTP. Примеры адресов — `udp://@239.10.10.10:5000` и `rtp://239.10.10.10:5000`. |
| `udp_multicast_passthrough` | Те же адреса UDP/RTP для приёма MPEG-TS без перекодирования. |
| `hls_passthrough` | HTTP(S)-адрес HLS-плейлиста с готовыми сегментами MPEG-TS. |
| `push` | Параметры публикации в объекте `push`. См. [подключение внешнего отправителя](external-push-ingest.ru.md). |
| `image` | Значение `source` из ответа на загрузку JPEG. |
| `video_file` | Значение `source` из ответа на загрузку MP4 или WebM. Видео воспроизводится по кругу. |

Для `image` и `video_file` сначала загрузите файл с именем будущего потока,
затем передайте возвращённое значение `source` целиком при создании или
изменении потока. Долговременная запись для этих источников отключена.

| Метод и путь | Тело запроса |
| --- | --- |
| `PUT /api/streams/{name}/static-image` | JPEG до 15 МБ. |
| `PUT /api/streams/{name}/static-video` | MP4 или WebM до 250 МБ. |
| `PUT /api/streams/{name}/transcode-overlay/{overlay_id}` | Изображение для наложения на видео до 20 МБ. |

Для RTMP и SRT можно сменить токен публикации через `POST /api/streams/{name}/push-token/rotate`.
После смены обновите настройки отправителя. У резервных источников есть
отдельная операция `POST /api/streams/{name}/source-fallbacks/{index}/push-token/rotate`.
Нумерация резервных источников начинается с 1.

### Архив и события

| Поля | Назначение |
| --- | --- |
| `archiveEnabled` | Включает долговременную запись. При отключении старые сегменты могут быть удалены. |
| `retentionDays` | Число дней или строка с единицей времени, например `14d`, `6h`, `180m`. |
| `eventArchiveRetentionEnabled` | Включает отдельное хранение фрагментов с событиями. Для этого нужны события движения от камеры. |
| `eventArchiveMaxAge`, `eventArchiveMaxBytes` | Срок хранения (например, `30d`) и предельный объём событийного архива в байтах. |
| `eventArchivePaddingBeforeMs`, `eventArchivePaddingAfterMs` | Сколько миллисекунд сохранить до и после события. |
| `timelapseEnabled`, `timelapseFramesPerHour`, `timelapseRetentionDays`, `timelapsePlaybackFps` | Включение, число кадров в час, срок хранения и скорость воспроизведения таймлапса. |

Пример `PATCH /api/streams/entrance-01` для хранения непрерывной записи
семь дней и фрагментов с движением до 30 дней. Сохраняется также по пять
секунд до и после события.

```json
{
  "archiveEnabled": true,
  "retentionDays": 7,
  "eventArchiveRetentionEnabled": true,
  "eventArchiveMaxAge": "30d",
  "eventArchivePaddingBeforeMs": 5000,
  "eventArchivePaddingAfterMs": 5000
}
```

При сокращении срока хранения часть записей может попасть под очистку.
Для проверки наличия событий запросите `GET /{name}/motion_events.json`.

### Выходы и преобразование медиа

У каждого потока есть отдельные параметры выдачи.

| Поле | Что разрешает |
| --- | --- |
| `hlsEnabled` | HLS для прямого эфира и архива. |
| `lowLatencyHlsEnabled` | Прямой эфир LL-HLS для совместимых источников. |
| `webrtcEnabled` | Просмотр по WebRTC через WHEP. |
| `playbackApiEnabled` | Получение сведений о потоке и диапазонах записи. |
| `mp4Enabled` | Экспорт MP4 и видеопревью. |
| `jpegEnabled` | Снимки JPEG. |
| `embedPlayerEnabled` | Встроенный плеер. Ему также нужны API просмотра и выбранный медиавыход. |

Для RTSP-выхода используйте `rtspOutput`, для ретрансляции MPEG-TS в
локальную сеть — `udpMulticastOutput`. Для потока без архива `onDemand=true`
позволяет запускать приём по запросу зрителя у `direct` и `udp_multicast`.

- **Видео.** В объекте `videoTranscode` поля `mode` (`h264` или `hevc`),
  `profile`, `level`, `refs`, `bFrames` и `fps` задают параметры кодирования.
  Для `rateControl` со значением `cbr` или `vbr` обязателен `bitrateKbps`.
  Деинтерлейсинг задают `deinterlace` и `fieldOrder`.
- **Звук.** Для `audioCodec` доступны `none`, `copy`, `aac`, `add_aac` и
  `copy_aac_webrtc_g711`. Последний сохраняет AAC для HLS и архива и
  предоставляет G.711 по запросу WebRTC. Для AAC задайте `audioSampleRate`
  в герцах — `8000`, `16000`, `24000` или `48000`.

### Групповые операции

В `POST /api/streams/bulk` передайте массив имён и одно действие из
`start`, `stop`, `enable`, `disable`, `delete`.

```json
{"action":"start","names":["entrance-01","entrance-02"]}
```

Ответ `202 Accepted` содержит `id` задания и `pollUrl`. Проверяйте
`GET /api/streams/bulk/{id}` до завершения задания. Сравните `ok` и
`failed`, затем проверьте `results` по каждому потоку. Статус `completed`
означает, что обработка завершена. Отдельные операции могли завершиться ошибкой.

При `action: "delete"` записи по умолчанию сохраняются. Передавайте
`"purgeArchive": true` только для удаления архива **всех выбранных потоков**.

## Шаблоны

| Метод и путь | Назначение |
| --- | --- |
| `GET /api/stream-templates` | Список шаблонов и поддерживаемые параметры. |
| `GET /api/stream-templates/{name}` | Значения `settings`, связанные потоки и версия `revision`. |
| `POST /api/stream-templates/{name}/preview` | Рассчитать последствия изменения без сохранения. |
| `PUT /api/stream-templates/{name}` | Создать шаблон или полностью заменить `settings`. |
| `DELETE /api/stream-templates/{name}` | Удалить неиспользуемый шаблон. Версию можно передать в параметре `revision`. |

1. Прочитайте шаблон. Для изменения существующего шаблона сохраните
   все нужные поля `settings`.
2. Передайте предполагаемые настройки в `preview`. Для нового шаблона
   достаточно, например, `{"settings":{"archiveEnabled":true,"retentionDays":14}}`.
3. Проверьте списки `changedStreams`, `restartStreams` и `retentionReducedStreams`.
4. Отправьте в `PUT` те же настройки и поле `revision` из ответа.
   При `409 config_changed` заново запросите шаблон и пересчитайте изменения.
   После успешного сохранения проверьте `runtimeErrors`.

Назначьте шаблон через `PATCH /api/streams/entrance-01`. Поле `inherit`
снимает локальные переопределения перечисленных параметров.

```json
{"template":"entrances","inherit":["archiveEnabled","retentionDays"]}
```

## Авторизация просмотра

Права на управление DVR и права зрителя выдаются отдельно. Для каждого
потока выберите `authMode`.

| Значение | Как подключить клиента |
| --- | --- |
| `none` | Просмотр открыт без токена. Используйте только для намеренно открытых потоков. |
| `static` | Передайте токен потока в параметре `token`. |
| `authBackend` | Передайте токен зрителя в `token`. Внешняя служба проверит право на запрошенную операцию. |

При отсутствии собственного значения поток наследует настройки шаблона
и сервера. Для `authBackendUrl` порядок приоритета — поток, шаблон, сервер.
Передайте `{"authBackendUrl":null}`, чтобы снять переопределение адреса.
Результат можно проверить в `effectiveAuthBackendUrl`.

### Подключение внешней службы авторизации

DVR выполняет `GET` по настроенному URL. Для проверки используйте `name`
(поток), `token`, `ip`, `proto`, `dvr` (признак архива) и, когда присутствует,
`operation`. Например, `proto=hls` используется при просмотре HLS, а
`proto=webrtc` — при подключении по WebRTC. Передавайте запросы по HTTPS
и исключите токены из журналов.

| Ответ службы | Результат |
| --- | --- |
| `200 OK` с телом `ok` | Просмотр разрешён. |
| `200 OK` с `{"allowed_dvr_ranges":[]}` | Разрешён эфир, архив скрыт. |
| `403 Forbidden` | Отказ в доступе. |
| Служба недоступна или превышено время ожидания | DVR отклоняет запрос. |

Для сеанса с повторной проверкой прав служба может вернуть
`{"session_recheck":true}`, если DVR передал `supports_session_recheck=1`.
Отзыв разрешения завершает активный просмотр при следующей проверке.

Для скачивания архива или таймлапса в MP4 DVR запрашивает отдельное
разрешение с `operation=archive_mp4_export`, `proto=hls` и `dvr=true`.
В совместимых версиях Portal может передать логин для нанесения на копию.
См. [маркировку MP4 в SesamePortal](SESAME-PORTAL-API.ru.md#маркировка-mp4).
При прямой интеграции с RBT поддерживается разрешение JSON-RPC с `"result":true`.

### Доступ к сегментам HLS

По умолчанию DVR проверяет токен при получении плейлиста. Администратор
может включить `segmentTokenAuthEnabled` для проверки также при загрузке
сегментов и файлов инициализации в режимах `static` и `authBackend`.
При прямой выдаче медиа через веб-сервер проверьте, что тот применяет
ту же политику доступа.

Клиент должен использовать ссылки из плейлиста **со всеми параметрами**,
включая запросы отдельных диапазонов байтов. Время кеширования разрешений
HTTP Auth Backend задаёт `authBackendCacheTtlSeconds` — от 1 до 3600 секунд,
по умолчанию 60. При отзыве доступа учитывайте этот срок.

## Видео и архив

Вместо `{name}` подставьте имя потока. Для защищённого потока передайте
токен просмотра. Если URL уже содержит параметры, добавьте `&token=...`.

| Метод и путь | Что получает клиент |
| --- | --- |
| `GET /{name}/embed.html` | Встроенный плеер. Параметр `dvr=true` запрашивает режим с архивом при наличии прав. |
| `GET /{name}/playback_info.json` | Доступные режимы просмотра, кодеки и сведения об архиве. |
| `GET /{name}/live.m3u8` | Эфир по HLS. Для нескольких вариантов качества возвращается главный плейлист. Также доступен `index.m3u8`. |
| `GET /{name}/llhls.m3u8` | Эфир с низкой задержкой при включённом LL-HLS. |
| `GET /{name}/mpegts` | Непрерывный MPEG-TS по HTTP с типом `video/mp2t`. |
| `GET /{name}/preview.jpg` | Последний снимок JPEG. |
| `GET /{name}/preview.mp4` | Видеопревью. |
| `GET /{name}/{timestamp}-preview.jpg` | Снимок, ближайший к указанной секунде Unix. |

Для MPEG-TS по HTTP включите HLS и используйте незашифрованный поток.
Поддерживаются `udp_multicast_passthrough` и источники `direct`,
`udp_multicast`, `push`, `video_file` с транскодированием видео в H.264/HEVC
или звука в режиме `aac` либо `add_aac`. Запись архива необязательна.

### Как найти и скачать запись

1. Запросите `GET /{name}/recording_status.json` с токеном зрителя.
2. Найдите подходящий интервал в массиве `ranges`. Начало задаёт `from`,
   длительность в секундах — `duration`.
3. Подставьте начало и длительность нужного фрагмента в адрес MP4.

```bash
curl --fail-with-body --silent --show-error --get \
  --data-urlencode "token=$VIEW_TOKEN" \
  "$DVR_URL/entrance-01/recording_status.json"
```

Пример ответа для десятиминутной записи.

```json
[
  {
    "stream": "entrance-01",
    "archiveEnabled": true,
    "ranges": [{"from": 1780300800, "duration": 600}]
  }
]
```

Так можно скачать первую минуту этого интервала.

```bash
curl --fail --silent --show-error --get \
  --data-urlencode "token=$VIEW_TOKEN" \
  --output entrance-01.mp4 \
  "$DVR_URL/entrance-01/archive-1780300800-60.mp4"
```

При разрывах записи DVR может выгрузить только доступные фрагменты.
Проверьте длительность файла. Если `ranges` пуст, проверьте срок хранения,
наличие записи и права зрителя на архив.

| Метод и путь | Параметры и результат |
| --- | --- |
| `GET /{name}/recording_status.json` | Все доступные интервалы в формате, совместимом с Flussonic. |
| `GET /{name}/ranges.json` | `from` и `duration`. Интервалы в заданном окне. |
| `GET /{name}/timeline_ranges.json` | `from` и `to`. Для обобщения шкалы можно задать `bucket` в секундах. |
| `GET /{name}/motion_events.json` | События движения за период `from`–`to`. |
| `GET /{name}/dvr.m3u8` | Архив HLS за период `start`–`end` в секундах Unix или ISO 8601. Для растущего плейлиста добавьте `sliding=1`. |
| `GET /{name}/index-{from}-{duration}.m3u8` | Архив HLS за заданное число секунд. |
| `GET /{name}/motion_dvr.m3u8` | Фрагменты с движением за период `start`–`end`. |
| `GET /{name}/motion_dvr_map.json` | Соответствие времени воспроизведения и времени архива для того же периода. |
| `GET /{name}/timelapse.m3u8` | Таймлапс. Для выбора периода передайте `start` и `end`. |
| `GET /{name}/archive-{from}-{duration}.mp4` | Скачать фрагмент архива. |
| `GET /{name}/timelapse-{from}-{duration}.mp4` | Скачать таймлапс. |

### WebRTC через WHEP

1. Передайте SDP-предложение в `POST /{name}/whep/` с типом
   `application/sdp`. Ответ `201 Created` содержит SDP-ответ и заголовок
   `Location` с адресом сеанса.
2. Для дополнительных ICE-кандидатов отправляйте `PATCH` по полученному
   адресу с типом `application/trickle-ice-sdpfrag`.
3. Когда просмотр завершён, отправьте `DELETE` по тому же адресу.

Для защищённого потока передавайте токен просмотра также в запросах
`PATCH /{name}/whep/{session_id}` и `DELETE /{name}/whep/{session_id}`.
Заголовок `Location` не содержит токена. При успехе оба запроса возвращают
`204 No Content`.

### Импорт архива из Flussonic

Для уже созданного потока используйте токен управления. Даты импорта
передаются в **миллисекундах**. По каждому потоку отслеживайте отдельное задание.

| Метод и путь | Назначение |
| --- | --- |
| `POST /api/streams/{name}/archive-import/probe` | Получить доступные интервалы. Тело — `{"sourceUrl":"https://source.example.org/entrance-01/index.m3u8"}`. |
| `POST /api/streams/{name}/archive-import/start` | Начать перенос. Поля `fromMs`, `toMs` задают границы, `maxBytesPerSecond` — ограничение скорости. |
| `GET /api/streams/{name}/archive-import` | Прогресс и результат. |
| `POST /api/streams/{name}/archive-import/pause` | Приостановить перенос. |
| `POST /api/streams/{name}/archive-import/resume` | Продолжить. При необходимости передать новый `maxBytesPerSecond`. |
| `POST /api/streams/{name}/archive-import/stop` | Остановить перенос. Уже импортированные записи сохраняются. |

## ONVIF и PTZ

Для настройки ONVIF используйте токен управления. Имя потока `name` и
идентификатор устройства `id` могут различаться.

| Метод и путь | Назначение |
| --- | --- |
| `GET /api/onvif/devices` | Список устройств и их идентификаторы. |
| `POST /api/onvif/devices/scan-stream` | Найти устройство для потока. Пример тела — `{"name":"entrance-01","dryRun":true}`. |
| `POST /api/onvif/devices/ensure-stream` | Создать или привязать устройство по имени потока `name` и настройкам `device`. |
| `POST /api/onvif/devices` | Добавить устройство. Укажите `host`, `port`, `path` и учётные данные камеры. |
| `PATCH /api/onvif/devices/{id}` | Изменить параметры устройства. |
| `POST /api/onvif/devices/{id}/check` | Проверить подключение и доступные функции. |
| `DELETE /api/onvif/devices/{id}` | Удалить устройство из конфигурации. |
| `GET /api/onvif/devices/{id}/motion` | Получить настройки детектора движения, если камера поддерживает эту операцию. |
| `PUT /api/onvif/devices/{id}/motion` | Настроить детектор. |
| `POST /api/onvif/devices/{id}/events/subscribe` | Включить подписку на события. |
| `GET /api/onvif/devices/{id}/events/status` | Проверить состояние подписки. |
| `GET /api/onvif/devices/{id}/events` | Получить журнал событий. Страницы задаются через `page` и `pageSize`. |
| `POST /api/onvif/devices/{id}/events/unsubscribe` | Отключить подписку. |
| `GET /api/onvif/events/subscriptions` | Проверить подписки всех устройств. |

Для PTZ привяжите устройство к потоку. Администратор может запросить
`GET /api/streams/{name}/ptz_devices`. Для управления из плеера нужны права
зрителя на PTZ. Возможности возвращает `GET /{name}/ptz.json`. Команды
передаются методом `POST /{name}/ptz/{action}`. Для сеанса и очереди
используются `session`, `status`, `join`, `leave`, для перемещения —
`move`, `step` и `stop`.

## SesameAgent v2

Требуется опция `edge_agent`. Приложение администратора создаёт приглашение
на DVR. Владелец удалённого объекта использует его для подключения агента.

1. Отправьте `POST /api/agents/pairing-invitations` с адресом DVR, доступным
   агенту, и сроком действия приглашения в секундах.

   ```json
   {
     "serverUrl": "https://dvr.example.org",
     "displayName": "Склад",
     "ttlSeconds": 900
   }
   ```

2. Из ответа `201 Created` передайте владельцу агента одноразовый
   `pairingInvitation.pairingCode` по защищённому каналу. После подключения
   получите `id` из `GET /api/agents`.
3. Запросите `GET /api/agents/{id}/streams` и выберите идентификатор потока
   на агенте. Подготовьте на DVR поток типа `push` для этого агента.
4. Создайте привязку через `PUT /api/agents/{id}/bindings/{stream_id}`.
   Поле `serverStreamName` задаёт имя потока DVR. Транспорт и параметры
   шифрования должны соответствовать настройкам агента.
5. Проверьте привязку и поступление видео. Для удалённых команд владелец
   объекта отдельно разрешает управление.

| Метод и путь | Назначение |
| --- | --- |
| `GET /api/agents/pairing-invitations` | Список приглашений. |
| `GET /api/agents/pairing-invitations/{id}` | Статус приглашения и срок действия. |
| `DELETE /api/agents/pairing-invitations/{id}` | Отозвать приглашение. |
| `GET /api/agents/{id}` | Карточка агента. |
| `PATCH /api/agents/{id}` | Изменить параметры агента. |
| `GET /api/agents/{id}/bindings` | Список привязок. |
| `GET /api/agents/{id}/bindings/{stream_id}` | Привязка одного потока. |
| `DELETE /api/agents/{id}/bindings/{stream_id}` | Снять привязку и прекратить соответствующую публикацию. |
| `GET /api/agents/{id}/streams/{stream_id}/snapshot.jpg` | Снимок камеры при наличии права управления. |
| `GET /api/agents/{id}/streams/{stream_id}/onvif/events` | События ONVIF потока агента. |
| `POST /api/agents/{id}/diagnostics` | Запросить диагностику. |
| `GET /api/agents/{id}/logs` | Журнал агента. |
| `POST /api/agents/{id}/revoke` | Отозвать разрешение агента на подключение. |
| `DELETE /api/agents/{id}` | Удалить агента. |

Для разработчиков агента см. [протокол SesameAgent v2](edge-agent-api.ru.md).
Одноразовое подключение `POST /api/agent/v2/pair` и канал WebSocket
`GET /agent/v2/connect` использует сам агент. Токен управления DVR ему
передавать не нужно.

## Dahua Auto Register

Требуются поддержка Auto Register на устройстве, шлюз NetSDK на Linux x86-64
и опция `vendor-agent`. Камера или регистратор подключается к DVR по Device ID.

| Метод и путь | Назначение |
| --- | --- |
| `GET /api/agent-ingress/dahua/agents` | Состояние шлюза и устройств. Проверьте `available`, `enabled`, `running` и массив `agents`. |
| `PATCH /api/agent-ingress/dahua/settings` | Задать `enabled`, `bindAddress` и TCP-порт `port` в диапазоне 1024–65535. |
| `POST /api/agent-ingress/dahua/agents` | Зарегистрировать устройство. Обязательные поля — `id`, `username`, `password`. |
| `PATCH /api/agent-ingress/dahua/agents/{id}` | Изменить устройство. Для смены логина или изменения ограничения `peerIp` требуется пароль. |
| `GET /api/agent-ingress/dahua/agents/{id}/streams` | Список потоков устройства и используемых каналов. |
| `POST /api/agent-ingress/dahua/agents/{id}/streams` | Создать поток с архивом для выбранного канала. |
| `DELETE /api/agent-ingress/dahua/agents/{id}` | Удалить привязку устройства. При наличии связанных потоков вернётся `409 agent_has_streams`. |

Для многоканального регистратора проверьте `channelCount` после подключения.
В версиях с поддержкой выбора канала передайте `channel` от 1 до 256.
По умолчанию выбирается канал 1. Для каждого канала задайте отдельное имя.

Пример тела `POST /api/agent-ingress/dahua/agents/demo-nvr/streams` для
четвёртого входа регистратора.

```json
{"name":"entrance-04","displayName":"Въезд","channel":4}
```

Ответ `201 Created` содержит `{"stream":{"name":"entrance-04","channel":4}}`.
При `422 invalid_dahua_channel` сверьте номер с числом входов устройства.

## Flussonic API

Доступны два равнозначных префикса — `/streamer/api/v3` и `/flussonic/api/v3`.
Используйте токен управления SesameDVR. Совместимость распространяется
на перечисленные операции.

| Метод и путь | Назначение |
| --- | --- |
| `GET /streamer/api/v3/config/stats` | Статистика сервера. |
| `GET /streamer/api/v3/streams` | Список. Для выбора полей и ограничения ответа передайте `select` и `limit`. |
| `GET /streamer/api/v3/streams/{name}` | Карточка потока. |
| `PUT /streamer/api/v3/streams/{name}` | Создать или изменить поток. |
| `DELETE /streamer/api/v3/streams/{name}` | Остановить поток и удалить конфигурацию. Архив сохраняется. Ответ `204 No Content`. |
| `POST /streamer/api/v3/streams/{name}/dvr/export` | Выгрузить MP4 на сервер или в совместимое с S3 хранилище. Параметры запроса — `from`, `duration` и `path`. |
| `DELETE /streamer/api/v3/streams/{name}/dvr/ranges` | Удалить сегменты, пересекающие интервал. В теле JSON передайте `from` и `duration` в секундах. Операция выполняется асинхронно. |

Пример `PUT /streamer/api/v3/streams/entrance-01` для RTSP-источника
с семидневным архивом и выбранными способами просмотра.

```json
{
  "name": "entrance-01",
  "inputs": [{"url": "rtsp://camera.example.org:554/live", "output_audio": "aac"}],
  "dvr": {"expiration": 604800},
  "on_play": {"url": "https://auth.example.org/play"},
  "protocols": {"whitelist": true, "hls": true, "api": true, "player": true}
}
```

- `inputs[0].url` задаёт источник. Для `inputs[0].output_audio` допустимы
  `keep`, `Off`, `aac` и `add_aac`.
- `dvr.expiration` задаёт срок хранения в секундах. Для выключения
  потока с сохранением настроек используйте `disabled: true`.
- `on_play.url` устанавливает Auth Backend **только для этого потока**.
  При отсутствии `on_play` настройки сохраняются. `on_play: null` снимает
  переопределение URL и сохраняет проверку доступа.
- `protocols` управляет выходами `hls`, `cmaf` (LL-HLS), `webrtc`, `api`,
  `mp4`, `jpeg` и `player`. При `whitelist: true` пропущенные выходы выключены.
  При `false` или отсутствии `whitelist` внутри объекта они включены.
  Если не передавать `protocols`, текущие настройки сохраняются.
  `protocols: null` возвращает исходные значения.

Для поиска запущенных потоков без входящего трафика используйте фильтры
`stats.alive=false`, `stats.running=true` и `stats.bytes_in=0`. Поле
`stats.bytes_in_total` содержит накопленный счётчик принятых байтов.

## Хранилище

`GET /api/config` возвращает настройки сервера. `PATCH /api/config` меняет
переданные параметры. Перед изменением вложенных объектов и списков
прочитайте их текущее содержимое и сохраните нужные значения.
`GET /api/config/multi-bitrate-streams` возвращает настройки групп качества.

| Метод и путь | Назначение |
| --- | --- |
| `GET /api/storage/volumes` | Состояние томов в `volumes` и сводка `summary`. |
| `POST /api/storage/volumes/{volume_id}/writable-off` | Запретить новые записи, сохранив чтение. |
| `POST /api/storage/volumes/{volume_id}/writable-on` | Снова разрешить запись на том. |
| `POST /api/storage/volumes/{volume_id}/drain` | Прекратить назначение новых записей на том и дать активным операциям завершиться. |
| `POST /api/storage/volumes/{volume_id}/disable` | Исключить том из чтения и записи. |
| `POST /api/storage/volumes/{volume_id}/enable` | Включить том. Проверьте разрешение на запись отдельно. |
| `POST /api/storage/volumes/{volume_id}/audit` | Проверить каталог тома. |
| `POST /api/storage/volumes/{volume_id}/rebuild-catalog` | Запустить пересборку каталога. |
| `GET /api/storage/catalog-jobs` | Список заданий проверки и пересборки. |
| `GET /api/storage/catalog-jobs/{job_id}` | Статус выбранного задания. |
| `POST /api/storage/catalog-jobs/{job_id}/cancel` | Запросить отмену задания. |
| `GET /api/system/metadata/status` | Состояние размещения метаданных камер и томов. |
| `GET /api/system/metadata/cameras/status` | Прогресс переноса метаданных камер. |

Перед обслуживанием диска убедитесь, что другие тома принимают записи.
Отключение тома делает архив на нём временно недоступным. Порядок подготовки
и проверки томов приведён в [инструкции по хранилищу](dvr-storage-configuration.ru.md).

### Резервирование между DVR

При наличии функции `dvr_failover` для автоматизации используйте следующие
операции. Для управления укажите токен управления соответствующего DVR.

| Метод и путь | Назначение |
| --- | --- |
| `GET /api/failover/streams/{name}/health` | Проверить состояние приёма и записи потока. |
| `GET /api/failover/nodes/local/resources` | Проверить доступные ресурсы узла. |
| `POST /api/failover/placement/plan` | Рассчитать размещение резервных потоков без применения изменений. |
| `POST /api/failover/placement/apply` | Применить план для выбранного узла. |
| `POST /api/failover/streams/{name}/backup/start` | Запустить резервную запись. |
| `POST /api/failover/streams/{name}/backup/stop` | Остановить резервную запись. |
| `POST /api/failover/streams/{name}/repair/run` | Запустить восстановление недостающих интервалов на основном сервере. |

После восстановления проверьте интервалы записи на основном сервере.
См. [проверку переключения и восстановления архива](dvr-cluster-failover-runbook.ru.md).

## Мониторинг

| Метод и путь | Назначение |
| --- | --- |
| `GET /api/system/version` | Версия установленного сервера. |
| `GET /api/system/features` | Доступные функции. |
| `GET /api/system/status` | Текущее состояние DVR. |
| `GET /api/system/history` | История метрик. Период и число точек задают `range` и `max_points`. |
| `GET /api/system/stream-bitrate-history` | История битрейта. Передайте `name`, `range` и `max_points`. |
| `GET /api/sessions` | Сведения о клиентах просмотра. |
| `GET /api/logs` | Журнал DVR. Доступны фильтры `level`, `source`, `query` и ограничение `limit`. |
| `GET /metrics` | Метрики OpenMetrics для Prometheus при включённой публикации. |

## Ошибки

Проверяйте HTTP-статус до разбора тела. API управления обычно возвращает
JSON с полем `error`, например `{"error":"stream_not_found"}`. При запросе
видео ответ с ошибкой может быть обычным текстом.

| HTTP | Действия клиента |
| --- | --- |
| `400` | Проверьте формат тела и обязательные поля. |
| `401` | Проверьте заголовок и актуальность токена управления. |
| `403` | Для управления проверьте разрешение удалённого доступа. Для просмотра — права на поток, архив или PTZ. Для дополнительных функций проверьте лицензию. |
| `404` | Проверьте имя потока, ID объекта и доступность запрошенного выхода. |
| `409` | Прочитайте текущее состояние объекта. Например, `stream_already_exists` означает, что поток с таким именем уже есть. |
| `422` | Исправьте значения полей или их сочетание с учётом кода ошибки. |
| `503` | Источник или сервис временно недоступен. Проверьте его состояние перед повтором. |

При обрыве связи во время изменения конфигурации сначала запросите состояние
объекта. Для асинхронной операции проверьте выданный идентификатор задания.
