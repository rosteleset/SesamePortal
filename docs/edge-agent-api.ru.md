# SesameAgent v2. Подключение к SesameDVR и управление потоками

Для подключения объекта нужны SesameDVR с опцией `edge_agent` и агент с поддержкой
`protocol_v2`. Для передачи видео текущие версии используют **CMAF по SRT**.
Проверьте, что агент объявляет `srt_push` и `cmaf_wire_v1`. Поддержка RTMP у
[внешних отправителей](external-push-ingest.ru.md) не распространяется на этот режим.

| Кто обращается | Куда | Как подтверждает доступ |
| --- | --- | --- |
| Приложение администратора | API управления DVR под `/api/agents` | [Токен управления DVR](sesame-dvr-api.ru.md#первый-запрос) |
| Владелец объекта | [Локальная панель агента](#локальный-api-sesameagent) | Локальный пароль, затем сеанс и CSRF-токен |
| Агент | HTTPS и [WebSocket DVR](#канал-управления-websocket) | Одноразовое приглашение, затем собственный `agentSecret` |

SesamePortal показывает уже подключённые к DVR потоки. Регистрацию агента
и привязку камер выполняйте на DVR. Для импорта таких потоков в Portal
выбирайте **Read-only**.

Для тел HTTP-запросов используйте `Content-Type: application/json`.
Адреса, идентификаторы и даты в примерах условные. Вместо значений в
угловых скобках подставляйте полученные данные. Не передавайте агенту
токен управления DVR. Не сохраняйте в журналах пароли, коды приглашений,
секреты, токены и полные адреса публикации.

[Порядок подключения в справочнике DVR](sesame-dvr-api.ru.md#sesameagent-v2)
· [Регистрация](#регистрация-агента) · [Привязка](#привязка-камеры-к-потоку-dvr)
· [Команды](#удалённое-управление) · [Ошибки DVR](#ошибки-при-обращении-к-dvr)

## Регистрация агента

### 1. Создайте приглашение на DVR

Отправьте `POST /api/agents/pairing-invitations`. Укажите доступный с объекта
HTTPS-адрес DVR с действительным сертификатом. Используйте конечный адрес
без перенаправлений. Срок `ttlSeconds` по умолчанию составляет 900 секунд,
допустимый диапазон от 60 до 86 400 секунд.

```json
{
  "serverUrl": "https://dvr.example.org",
  "displayName": "Склад",
  "ttlSeconds": 900
}
```

Из ответа `201 Created` передайте владельцу объекта по защищённому каналу
объект `pairingInvitation`. Поле `pairingCode` доступно только при создании.

```json
{
  "pairingInvitation": {
    "id": "pinv_demo",
    "serverUrl": "https://dvr.example.org",
    "pairingCode": "<одноразовый код>",
    "expiresAt": "2027-01-15T12:15:00Z",
    "status": "active"
  }
}
```

Проверить приглашения можно через `GET /api/agents/pairing-invitations`,
одно приглашение — через `GET /api/agents/pairing-invitations/{id}`.
После регистрации статус меняется на `used`. Для просроченного кода
со статусом `expired` создайте новое приглашение. Чтобы отозвать
неиспользованное, отправьте `DELETE /api/agents/pairing-invitations/{id}`.

### 2. Подключитесь с объекта

В штатном SesameAgent импортируйте приглашение в локальной панели или
передайте `POST /api/pairing` на **агент**. В поле `invitation` поместите
объект `pairingInvitation` из ответа DVR.

```json
{
  "agentName": "Склад",
  "invitation": {
    "serverUrl": "https://dvr.example.org",
    "pairingCode": "<одноразовый код>",
    "expiresAt": "2027-01-15T12:15:00Z"
  }
}
```

**Если вы разрабатываете клиент протокола**, запрос на **DVR** выполняет сам
клиент. Для `POST /api/agent/v2/pair` используйте постоянный идентификатор
`agentId` с префиксом `agt_` и 16–128 символами из `A–Z`, `a–z`, `0–9`,
`_` и `-` после префикса. Указывайте только поддерживаемые возможности.

```json
{
  "protocolVersion": 2,
  "agentId": "agt_demo_warehouse_01",
  "agentName": "Склад",
  "pairingCode": "<одноразовый код>",
  "version": "1.0.0",
  "capabilities": ["protocol_v2", "srt_push", "cmaf_wire_v1", "onvif_events"]
}
```

В ответе `201 Created` сверьте `agentId` и `protocolVersion`. Сохраните
`agentSecret` в защищённом хранилище клиента и используйте полученный
`controlUrl` для последующих подключений. Поля `pairedAt` и `serverTime`
содержат время регистрации и текущее время DVR. При повторном подключении
приглашение не требуется.

### 3. Найдите подключённый агент и камеру

Запросите `GET /api/agents` и выберите `id` из массива `agents`. В ответе
`GET /api/agents/{id}` проверьте `agent.status` и `agent.capabilities`.
Если статус равен `online`, запросите `GET /api/agents/{id}/streams`.

Одна камера имеет разные обозначения в запросах. Например, для камеры
`hall` в локальном API используется `id`, в сообщениях WebSocket — `streamId`,
в массиве `streams` на DVR — `localStreamId`. Подставляйте это значение
вместо `{stream_id}` в путях на DVR. Имя потока на сервере задаётся отдельно.

| Запрос к DVR | Результат |
| --- | --- |
| `PATCH /api/agents/{id}` или `PUT /api/agents/{id}` | Изменить `name` или `enabled`. При `enabled: false` публикация прерывается. |
| `POST /api/agents/{id}/revoke` | Отозвать разрешение на подключение. Карточка агента и привязки сохраняются. |
| `DELETE /api/agents/{id}` | Удалить с DVR регистрацию агента **и все привязки его камер**. |

Локальный сброс подключения на агенте не удаляет регистрацию с DVR.
Пока на DVR есть карточка с тем же `agentId`, повторная регистрация
завершится ошибкой `409 agent_id_already_paired`. Если требуется
перерегистрация, сначала сохраните список привязок и согласуйте перерыв
в записи.

## Привязка камеры к потоку DVR

Анонс камеры не создаёт поток на DVR. Подготовьте [поток](sesame-dvr-api.ru.md#потоки)
с `sourceType: "push"`, `push.publisherKind: "agent"` и `push.transport: "srt"`.
В `push.streamName` и `serverStreamName` укажите имя потока DVR, например
`demo-hall`. Транспорт должен совпадать с `publishTransport` камеры.

Получите список привязок через `GET /api/agents/{id}/bindings`. Затем
отправьте `PUT /api/agents/{id}/bindings/{stream_id}`. В примере локальная
камера `hall` передаёт видео без шифрования в поток DVR `demo-hall`.

```json
{
  "serverStreamName": "demo-hall",
  "enabled": true,
  "approvedTransport": "srt",
  "encryptionRequired": false,
  "replaceExistingBinding": false
}
```

При успехе DVR возвращает `200 OK` и объект `binding`. Для повторной
проверки используйте `GET /api/agents/{id}/bindings/{stream_id}`.
В списке потоков агента дождитесь `runtimeState: "publishing"` и откройте
прямой эфир на DVR. Необязательное поле привязки `retentionDays` принимает
целое положительное число.

**Изменение привязки прерывает текущую публикацию.** Один поток DVR
может принимать видео только от одной привязанной камеры. Указывайте
`replaceExistingBinding: true` только при намеренной замене отправителя.

**Удаление привязки отключает и сам серверный поток.** После
`DELETE /api/agents/{id}/bindings/{stream_id}` проверьте `detached: true`
и состояние `stream`. При повторной привязке `enabled: true` в `binding`
включает привязку. Для выключенного потока DVR отдельно вызовите
`POST /api/streams/{name}/enable`, где `{name}` — значение `serverStreamName`.
[Проверьте эфир и новую запись](user-manual/index.html#agents).

### Если камера требует шифрования

На агенте и сервере согласуйте получателей до привязки. Для зашифрованного
потока используйте `encryptionRequired: true`, режим `passthrough_cbcs`
в `encryptionMode` и `encryptionPolicyDigest` из анонса. В `approvedRecipients`
передайте массив получателей с полями `recipientKeyId`,
`keyWrapAlgorithm: "rsa_oaep_sha256"` и, если указываете открытый ключ,
соответствующим `publicKeySpki`.

Идентификаторы должны совпасть с `recipientFingerprints` агента.
На DVR должны быть разрешены все активные получатели. После ротации
на сервере могут остаться [получатели с доступом только к старому архиву](user-manual/index.html#archive-recipients).
Сверяйте анонс агента со списком действующих получателей.
Для потока без шифрования не указывайте режим, список получателей и
контрольную сумму политики.

## Канал управления WebSocket

Этот раздел нужен разработчикам клиента протокола. Штатный SesameAgent
сам открывает исходящее соединение по `controlUrl`, например
`wss://dvr.example.org/agent/v2/connect`. При `GET /agent/v2/connect`
добавьте к стандартным заголовкам WebSocket следующие заголовки.

```http
X-Sesame-Agent-Protocol: 2
X-Sesame-Agent-Id: agt_demo_warehouse_01
X-Sesame-Agent-Secret: <секрет регистрации>
X-Sesame-Agent-Version: 1.0.0
```

Версия приложения в `X-Sesame-Agent-Version` служит для диагностики и
может отличаться от версии протокола. Не передавайте секрет в URL. Для одного `agentId` допускается
одно активное подключение. После разрыва заново объявите камеры, запросите
разрешения на публикацию и при необходимости подтвердите удалённое управление.

### Начало сеанса

DVR отправляет `welcome` с `connectionMode: "base"`, `agentId`, `serverTime`
и `heartbeatIntervalMs`. Первым сообщением клиента должно быть `hello`.

```json
{
  "protocolVersion": 2,
  "type": "hello",
  "messageId": "msg_demo_1",
  "sentAt": "2027-01-15T12:01:00Z",
  "payload": {
    "agentId": "agt_demo_warehouse_01",
    "version": "1.0.0",
    "capabilities": ["protocol_v2", "srt_push", "cmaf_wire_v1", "onvif_events"]
  }
}
```

Отправляйте текстовые кадры JSON до 2 000 000 байт. Для каждого сообщения
агента задавайте новый `messageId` длиной 1–256 байт, время `sentAt` в ISO 8601
с часовым поясом и объект `payload`. При необходимости добавляйте
`requestId` на верхнем уровне. Неизвестные поля и типы сообщений могут
привести к ответу `protocol_error`.

После `hello` передайте полный список камер в `state_snapshot`.
Повторяйте его при каждом `state_resync_request` от DVR. Ниже показан
только объект `payload` для камеры без шифрования.

```json
{
  "agentId": "agt_demo_warehouse_01",
  "streams": [
    {
      "streamId": "hall",
      "revision": 4,
      "name": "Холл",
      "enabled": true,
      "desiredEnabled": true,
      "publishTransport": "srt",
      "encryptionRequired": false
    }
  ]
}
```

`streamId` уникален в пределах агента. Начинайте его латинской буквой
или цифрой, далее допускаются также `.`, `_`, `:` и `-`. Максимум 128 символов.
Поле `revision` — положительное целое число. При изменении настроек
увеличивайте его и используйте новое значение во всех запросах камеры.

| Тип от агента | Содержимое и ответ DVR |
| --- | --- |
| `stream_announce` | `agentId` и объект одной камеры в `stream`. Обновляет объявление. |
| `stream_withdraw` | `agentId` и `streamId`. Убирает камеру из списка текущего сеанса. |
| `heartbeat` | Отправляйте `agentId` с интервалом `heartbeatIntervalMs`. DVR отвечает `heartbeat_ack`. |
| `publish_status` | Состояние передачи видео для `streamId` и `revision`. При ошибке можно передать `lastError`. |

### Разрешение на публикацию

После объявления камеры и создания привязки запросите разрешение для
включённого потока. Для каждого `publish_request` задавайте `requestId`.

```json
{
  "protocolVersion": 2,
  "type": "publish_request",
  "messageId": "msg_demo_3",
  "requestId": "pub_demo_1",
  "sentAt": "2027-01-15T12:02:00Z",
  "payload": {
    "agentId": "agt_demo_warehouse_01",
    "streamId": "hall",
    "revision": 4,
    "transport": "srt",
    "encryptionRequired": false
  }
}
```

- **`publish_grant`**. Сверьте `requestId`, `streamId`, `revision` и
  `serverStreamName`. Используйте выданный `publishUrl`, `mediaFormat: "cmaf"`
  и `segmentDurationMs`. Для `cmaf_llhls_parts` проверяйте также
  `lowLatencyHlsEnabled` и `lowLatencyHlsPartDurationMs`.
- **`publish_denied`**. Проверьте `reason` и время следующей попытки
  `retryAt`. При `stale_stream_revision` обновите объявление камеры.
  При `binding_disabled` проверьте состояние привязки.
- **`publish_revoke`**. Остановите публикацию указанного `streamId`.
  После изменения привязки или `revision` запросите новое разрешение.

Для продления активной публикации до `expiresAt` отправьте новый
`publish_request` с текущим `publishToken` в поле `payload.currentPublishToken`.
Штатный агент запрашивает продление, когда до истечения срока остаётся
не более 30 секунд.
В первом запросе это поле отсутствует. Для нового подключения запросите
новое разрешение.

Для `encrypted_cmaf_cbcs` передавайте в анонсе и запросе публикации
согласованные при привязке значения `encryptionRequired`, `encryptionMode`,
`encryptionPolicyDigest` и `recipientFingerprints`. Передавайте отпечатки
в лексикографическом порядке. В `encryptionPolicyDigest` префикс
`sha256:` предшествует 64 шестнадцатеричным символам в нижнем регистре.
В `recipientFingerprints` передаются 64-символьные отпечатки без префикса.

Для каждого получателя зашифрованного архива отправьте
`wrapped_content_key` и дождитесь `wrapped_content_key_ack`.
В режиме `cbcs_frame` используется один `publishUrl`. Отдельный адрес
трансляции используйте только при непустом `livePublishUrl`. Для передачи
ключей отдельной защищённой трансляции предусмотрены `wrapped_live_key`
и `wrapped_live_key_ack`.

### События ONVIF

Агент с `onvif_events` отправляет `onvif_events_batch` с полями `agentId`
и `events`. В одном сообщении допускается до 1000 событий. Для сохранения
нужны объявленный поток и включённая привязка. Ниже показан один
элемент массива `events` для события движения.

```json
{
  "streamId": "hall",
  "eventId": "demo-hall-1042",
  "eventTime": "2027-01-15T12:03:00Z",
  "receivedAt": "2027-01-15T12:03:01Z",
  "motion": true,
  "motionTransition": {"from": false, "to": true}
}
```

Сохраняйте `eventId` при повторной отправке того же события.
В `onvif_events_ack` проверьте `stored`, `duplicate` и `failed`. Получение
подтверждения само по себе не означает, что все события записаны.
Запросить журнал на DVR можно через
`GET /api/agents/{id}/streams/{stream_id}/onvif/events`.

## Удалённое управление

Для передачи видео и событий достаточно `base`. Для управления камерой
необходимо согласие владельца объекта. Секрет управления отличается от
секрета регистрации `agentSecret` и локального пароля администратора.

1. Владелец разрешает удалённое управление в локальной панели и передаёт
   администратору DVR отдельный секрет или заданный пароль управления.
2. Администратор отправляет на DVR `PUT /api/agents/{id}/management-credential`
   с телом `{"secret":"<секрет управления>"}`.
3. Для текущего соединения отправьте `POST /api/agents/{id}/management-auth`.
   Ответ `202 Accepted` со статусом `pending` означает, что запрос передан.
   DVR отправляет `management_auth`, агент отвечает `management_auth_result`.
4. Дождитесь `agent.connectionMode: "managed"` в `GET /api/agents/{id}`.
   При `managementAuthState: "rejected"` проверьте разрешение на объекте
   и актуальность секрета.

Чтобы прекратить удалённое управление, отключите его на агенте.
Для удаления сохранённого секрета на DVR предусмотрен
`DELETE /api/agents/{id}/management-credential`. После переподключения
сеанс начинается в `base`.

### Отправка и проверка команды

Отправьте `POST /api/agents/{id}/commands`. Например, чтобы проверить
доступность камеры `hall`, передайте следующий объект.

```json
{
  "name": "test_camera",
  "payload": {"streamId": "hall", "timeoutMs": 5000},
  "idempotencyKey": "demo-hall-test-001",
  "timeoutMs": 15000
}
```

Поле `timeoutMs` на верхнем уровне задаёт время ожидания команды,
а `payload.timeoutMs` ограничивает проверку камеры. Для повтора того же
запроса используйте прежний `idempotencyKey`, для новой операции — новый.

В ответе `202 Accepted` найдите `commandId`. Запросите
`GET /api/agents/{id}/commands` и проверьте `status` соответствующей записи
в `commands`. Конечные состояния —
`completed`, `failed`, `timed_out` и `offline`. Перед повтором после
тайм-аута проверьте фактическое состояние камеры.

Через WebSocket DVR передаёт `command` с полями `commandId`, `name`,
`idempotencyKey` и `deadline` на верхнем уровне. Агент подтверждает
приём сообщением `command_ack`, а результат передаёт в `command_result`.
В обоих ответах укажите `commandId` внутри `payload`.

| `name` | Что передать в `payload` |
| --- | --- |
| `list_cameras`, `scan_onvif` | `{}`. Для поиска можно указать `timeoutMs`. |
| `test_camera`, `get_snapshot` | `streamId`. Для снимка доступны `fresh` и `snapshotTimeoutMs`. |
| `collect_diagnostics`, `agent_log_tail` | Для диагностики — `includeLogs`, для журнала — `lines`. |
| `start_media`, `stop_media`, `restart_media` | `streamId` и `reason`. |
| `start_onvif_events`, `stop_onvif_events` | `streamId` и `reason`. |
| `update_camera_config` | Объект `stream` с `streamId` и изменяемыми полями, а также `reason`. |
| `delete_camera_config` | `streamId`, `reason` и `confirm`. Для `hall` требуется строка `delete hall`. |
| `update_agent_config` | Объект `config` с `agentName` или `mediaNoProgressTimeoutSec` и причина `reason` рядом с `config`. |
| `cancel_command` | `commandId` отменяемой команды и `reason`. |
| `check_agent_update`, `install_agent_update` | При наличии `agent_software_update` для проверки передайте `{}`. Для установки нужны `expectedBuildId` и `reason`. |

Указывайте непустую причину `reason` для изменений. Удалённые команды
не позволяют отключить обязательное шифрование, заменить его получателей
или удалить локально защищённую камеру. После обновления дождитесь
переподключения и проверьте версию и поступление видео.

Дополнительные запросы к DVR позволяют получить результат без ручного
составления команды.

| Запрос | Результат |
| --- | --- |
| `GET /api/agents/{id}/streams/{stream_id}/snapshot.jpg` | Снимок в режиме `managed`. Для нового снимка передайте `fresh=true`, для ограничения ожидания — `timeoutMs`. |
| `POST /api/agents/{id}/diagnostics` | Запуск диагностики в режиме `managed`. Проверьте результат по `commandId`. |
| `GET /api/agents/{id}/logs` | Доступные на DVR записи журнала агента. |

## Локальный API SesameAgent

Обращайтесь к адресу панели **на объекте**. По умолчанию используется
HTTP на порту 8080. Ограничьте доступ доверенной сетью или защищённым
каналом. Запросы этого раздела выполняются на агенте.

1. Запросите `GET /api/status`. Если `setupNeeded: true`, задайте
   локальный пароль через `POST /api/setup`. Для входа в настроенный агент
   отправьте `POST /api/login`. В обоих случаях тело имеет вид
   `{"password":"<локальный пароль>"}`.
2. Сохраните cookie сеанса и `csrfToken` из ответа. Передавайте cookie
   в последующих запросах. Для операций изменения добавляйте заголовок
   `X-CSRF-Token` со значением `csrfToken`.
3. Повторите `GET /api/status` и проверьте `authenticated: true`.
   Для выхода используйте `POST /api/logout`.

| Запрос к агенту | Назначение |
| --- | --- |
| `GET /api/config`, `PUT /api/config` | Получить и изменить общие настройки. |
| `POST /api/pairing`, `DELETE /api/pairing` | Подключить к DVR или локально сбросить подключение. Сброс останавливает передачу видео. |
| `GET /api/remote-management`, `POST /api/remote-management` | Проверить разрешение или изменить его. Действия `action` — `enable`, `disable`, `rotate`, `set_password` с полем `password` и `revoke`. Если получен `managementSecret`, сохраните его сразу. |
| `GET /api/logs`, `GET /api/diagnostics` | Журнал и диагностика на объекте. |
| `GET /api/update`, `POST /api/update` | Состояние обновления, проверка с `action: "check"` или установка с `action: "install"` и `expectedBuildId`. |
| `POST /api/onvif/scan` | Поиск камер ONVIF в сети объекта. |
| `GET /api/cameras`, `POST /api/cameras` | Список, создание и изменение камер. В `POST` задайте `revision: 0` для создания или текущую `revision` для изменения. |
| `PUT /api/cameras/{id}/enabled` | Включить или отключить камеру. Например, `{"enabled":true,"revision":4}`. При `409` заново прочитайте настройки. |
| `POST /api/cameras/{id}/test`, `POST /api/cameras/{id}/test_onvif` | Проверить RTSP или ONVIF. |
| `GET /api/cameras/{id}/snapshot.jpg` | Снимок камеры. |
| `POST /api/cameras/{id}/start_onvif`, `POST /api/cameras/{id}/stop_onvif` | Запустить или остановить сбор событий. |
| `DELETE /api/cameras/{id}` | Удалить локальную камеру. |

## Ошибки при обращении к DVR

| HTTP и поле `error` | Что проверить |
| --- | --- |
| `401 invalid_or_expired_pairing_code` | Приглашение уже использовано, истекло или код скопирован неверно. |
| `403 management_authorization_required` | Для команды нужен сеанс `managed`. |
| `409 agent_id_already_paired` | Это устройство уже зарегистрировано на DVR. Найдите его по `agentId`. |
| `409 server_stream_already_bound` | Серверный поток уже занят. Проверьте привязки до смены отправителя. |
| `422 transport_mismatch` или `server_stream_transport_mismatch` | Сравните транспорт камеры, привязки и потока DVR. |
| `426 unsupported_agent_protocol` | Сверьте версию протокола при регистрации и подключении. |
| `429 agent_auth_rate_limited` | Отложите повтор на срок из `Retry-After` в секундах. |
| `503 agent_offline` | Проверьте исходящее соединение агента с DVR и повторите запрос после подключения. |
