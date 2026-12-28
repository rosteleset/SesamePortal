# Авторизация RBT-token через SesamePortal

RBT локально вычисляет персональный токен для `{subscriberId, hostname, имя потока}`.
Portal получает только секреты streamer при ротации. Обращений к Portal при
формировании списка камер и таблицы пользовательских токенов нет.

## Настройка RBT

В `backends.dvr.servers[]` для streamer типа `sesame` или `flussonic`:

```json
{
  "type": "sesame",
  "url": "https://video.example.org:443",
  "authbackend": {
    "url": "https://portal.example.org/api/rbt/v1/secrets",
    "management_token": "<индивидуальный management_token RBT>",
    "rotation_interval": 43200,
    "secret_ttl": 86400
  }
}
```

Непустой `authbackend.url` включает режим. Отдельный флаг не используется.
Параметры `management_token` самого DVR и `authbackend.management_token`
независимы. Интервал и TTL задаются в секундах; значения по умолчанию — 43200
и 86400. Минимальный интервал — 120 секунд для ежеминутного cron, TTL строго
больше интервала. Нужны 64-битный PHP, phpredis и cURL.

Пара `{hostname, имя потока}` должна однозначно определять камеру среди всех
DVR, с которыми работают подключённые RBT. Hostname приводится к нижнему
регистру без конечной точки; IPv6 — к сжатой записи. Разные DNS-псевдонимы
автоматически не объединяются. Порт и схема HTTP/HTTPS в подпись не входят.
Для выбора настроек сервера RBT использует hostname и порт из `server.url`.

## Настройка Portal и DVR

Добавьте в конфигурацию Portal:

```php
'rbt_authbackend' => [
    'clients' => [
        'rbt-main' => [
            'management_token' => '<тот же management_token, что настроен в RBT>',
        ],
    ],
],
```

Для каждой установки RBT создайте отдельный токен. Используйте для него
не менее 32 случайных байт.
Укажите его без хеширования в `authbackend.management_token` на стороне RBT
и в `clients.*.management_token` на стороне Portal.
Доступ к файлу конфигурации должен быть ограничен администратором и PHP.
Пример генерации случайного токена:

```php
$token = bin2hex(random_bytes(32));
```

У всех DVR общий callback `/api/sesamedvr/auth`. В настройке SesameDVR
`authBackendUrl` укажите:

```text
https://portal.example.org/api/sesamedvr/auth
```

SesameDVR передаёт существующие параметры `host`, `name`, `token` и остальные
параметры проверки. Portal находит секрет по глобально уникальному `secret_id`
и проверяет HMAC для пары `{host, name}`. Списка DVR в конфигурации Portal,
дополнительного токена DVR и индивидуальных callback-адресов нет.

Hostname в callback должен совпадать с hostname URL камеры в RBT. В текущем
SesameDVR `host` берётся из HTTP Host запроса к потоку. Поэтому DVR/reverse
proxy должен принимать только свои разрешённые Host, отклонять посторонние
и не подменять публичный Host внутренним адресом upstream. Иначе клиент,
способный подставить Host другого DVR, сможет предъявить его токен для
одноимённого потока. Portal сам не может проверить, какой Host разрешён
конкретному DVR, без дополнительной конфигурации или контекста от DVR.

RBT доверен как администратор: регистрация не проверяет существование камеры
или абонента в Portal. Действующий токен разрешает live, архив и превью только
указанного потока на указанном DVR. PTZ этим токеном не предоставляется.
Токен абонента RBT не содержит логина пользователя Portal. Если камера требует
[маркировки MP4](user-manual/index.html#export-watermark), Portal отклонит
запрос на выгрузку архива или таймлапса с `403 watermark_identity_required`.
Для запросов с токеном абонента RBT событие `archive.download` в журнале Portal
не создаётся. Обычные пользовательские токены Portal проверяются отдельно.

### IP whitelist в nginx

Новый installer добавляет отдельный `location = /api/rbt/v1/secrets`, который
передаёт запрос непосредственно в PHP-FPM, и файл
`/etc/nginx/snippets/sesame-portal-rbt-allow.conf`. По умолчанию доступ закрыт.
Добавьте исходящие IP/CIDR RBT перед `deny all`:

```nginx
allow 192.0.2.10;
deny all;
```

Используйте HTTPS. При наличии доверенного reverse proxy настройте nginx
real IP только для этого proxy. Portal не доверяет клиентским заголовкам для
проверки whitelist и сам whitelist не реализует.

Обновление только PHP-кода через updater не меняет существующий nginx site.
Для такой установки добавьте в HTTPS server block (пути адаптируйте):

```nginx
location = /api/rbt/v1/secrets {
    allow 192.0.2.10;
    deny all;
    client_max_body_size 4k;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME /opt/sesame-portal/current/public/index.php;
    fastcgi_param HTTPS on;
    fastcgi_param SESAME_PORTAL_STATE_DIR /var/lib/sesame-portal;
    fastcgi_param SESAME_PORTAL_CONFIG /var/lib/sesame-portal/config.php;
    fastcgi_pass unix:/run/php/php8.2-fpm.sock;
}
```

Не используйте для этого location внутренний redirect через `try_files`:
он может перевести обработку в другой location без IP-ограничений. Уберите
query string из access log callback `/api/sesamedvr/auth` либо отключите его
access log: URL содержит пользовательский токен.

## Регистрация секрета

`POST /api/rbt/v1/secrets`, `Authorization: Bearer <management_token>`,
`Content-Type: application/json` (до 4096 байт):

```json
{
  "secret_id": 12345678,
  "secret": "<стандартный Base64 от 32 случайных байт>",
  "valid_from": 1791583200,
  "ttl": 86400
}
```

Времена в примере иллюстративные. `valid_from` — Unix timestamp в секундах,
может быть в будущем. `secret_id` — целое от 1 до 4294967295, уникальное
среди всех хранимых секретов Portal независимо от DVR и RBT.
`expires_at = valid_from + ttl`, время регистрации не влияет на этот срок.

Ответ `200`:

```json
{
  "registered": true,
  "secret_id": 12345678,
  "valid_from": 1791583200,
  "expires_at": 1791669600
}
```

Повтор с теми же параметрами и от того же RBT возвращает тот же результат.
Другой секрет, владелец или сроки для занятого `secret_id` дают
`409`; RBT сохранит новый ID и повторит регистрацию на следующем cron. Остальные ответы: `401` —
авторизация, `405` — метод, `413` — размер, `415` — формат, `400/422` —
некорректные данные, `503` — временная ошибка хранения. Истёкшие секреты не
регистрируются. Секрет и management_token не возвращаются и не логируются.

## Redis и ротация

Все процессы одной установки RBT должны использовать общую базу Redis.
Для каждой отдельной установки выделите свою базу или экземпляр Redis.
Ограничьте доступ к Redis и резервным копиям, поскольку они содержат секреты.

Настройте ежеминутный запуск `cli.php --cron=minutely`. При первой регистрации
секрет вступает в силу сразу. Следующий секрет RBT
регистрирует за `min(600, rotation_interval / 2)` секунд до переключения.
Если регистрация не удалась, RBT повторит её при следующем запуске задания.

Секрет служит для выдачи новых токенов в течение `rotation_interval` секунд
с момента `valid_from`. Ранее выданные токены продолжают действовать до
`expires_at`. Повторная регистрация и чтение из Redis этот срок не продлевают.
Изменения `rotation_interval` и `secret_ttl` применяются к новым секретам.

После обновления RBT с прежней схемы хранения в Redis запустите
`cli.php --cron=minutely` новой версии для регистрации секрета. Повторите
регистрацию при смене адреса Portal, учётных данных или версии подписи.
Формат токенов воспроизведения и API Portal при обновлении схемы Redis
сохраняются.

При одновременном запуске нескольких заданий Portal принимает все
зарегистрированные секреты в пределах их срока действия. Если для выдачи
токена нет подтверждённого секрета, RBT возвращает ошибку
`rbt_authbackend_secret_unavailable`. Автоматического перехода на статический
токен нет.

## Формат R1

Токен — 41 ASCII-символ:

```text
R1. + Base64URL_without_padding(header || mac)
header = uint32_be(secret_id) || uint64_be(subscriberId)     # 12 байт
message = ASCII("R1.") || header
          || uint16_be(byte_length(hostname)) || ASCII(hostname)
          || uint16_be(byte_length(name)) || UTF8(name)
mac = first_16_bytes(HMAC-SHA256(secret, message))           # 16 байт
```

Для служебного `subscriberId=-1` UID равен `0xffffffffffffffff`.
Положительные subscriberId берутся из существующей авторизации RBT.
RBT берёт hostname из URL `dvrStream`, а имя потока — из первого компонента
пути, декодируя percent-encoding ровно один раз. Portal нормализует hostname
из callback-параметра `host` (возможный порт отбрасывается) и берёт уже
декодированное PHP значение `name`, без
повторного декодирования, basename, изменения регистра или удаления слешей.
Имя: до 128 байт, первая буква/цифра, затем буквы/цифры/`.`/`_`/`-`;
поддерживаются Unicode-буквы и цифры старых потоков. Порт, завершающий
слеш, путь HLS/архива и query string в HMAC не входят. Hostname входит в HMAC,
поэтому токен не подходит для другого значения hostname в callback.

Portal проверяет формат токена, канонический Base64URL, срок действия
и подпись. UID не является пользователем Portal.
Это bearer-токен: передача действующего токена другому человеку всё ещё даёт
доступ к этому потоку до истечения срока; HMAC ограничивает подделку и область
доступа, но не запрещает копирование токена.

## Хранение и включение

**Ограничьте доступ к базе Portal и её резервным копиям.** Они содержат
секреты RBT в Base64 без шифрования. Срок действия проверяется при каждом
обращении к Portal. Ежедневная задача `rotate-tokens` удаляет истёкшие
секреты. За ротацию отвечает RBT.

1. Настройте учётные данные клиента в Portal и доступ через nginx.
2. Укажите настройки Portal в RBT и запустите штатное ежеминутное задание
   для первой регистрации. После восстановления Redis повторите регистрацию.
3. После успешной регистрации включите `authBackend` на DVR.

Чтобы отключить клиента RBT, установите для него `disabled=true` в
конфигурации Portal или удалите его. Portal отклонит новые запросы
авторизации по токенам этого клиента. Для уже открытых подключений
учитывайте [кеш разрешений и порядок повторной проверки](user-manual/index.html#playback-security).
