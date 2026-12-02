# Android-обёртка SesamePortal (Trusted Web Activity)

APK-обёртка над PWA-режимом портала: открывает `https://portal.cbudu.ru/`
полноэкранно, без адресной строки, с иконкой и именем из манифеста портала.

Сгенерирована [Bubblewrap CLI](https://github.com/GoogleChromeLabs/bubblewrap)
из `twa-manifest.json` — единственный исходник конфигурации: правки (имя,
иконки, packageId, minSdk) вносятся там, после чего проект перегенерируется.

## Структура

| Файл | Что это |
|---|---|
| `twa-manifest.json` | конфигурация обёртки (единственное, что правится вручную) |
| `keystore/sesame-portal.keystore` | подписной ключ (в git не попадает — держите резервную копию!) |
| `app/`, `gradle/`, `build.gradle`, `gradlew` | сгенерированный Android-проект |
| `app-release-signed.apk`, `app-release-bundle.aab` | артефакты сборки (в git не попадают) |

`.gitignore` намеренно пропускает только `twa-manifest.json` и `README.md`.

## Сборка

Требуется: Node.js ≥ 18, JDK 17, Android SDK с `build-tools;36.1.0`.

```bash
npm i -g @bubblewrap/cli
# пути JDK/SDK прописываются в ~/.bubblewrap/config.json (или updateConfig)
bubblewrap doctor

cd android
bubblewrap update --skipVersionUpgrade   # перегенерировать проект после правок twa-manifest.json
BUBBLEWRAP_KEYSTORE_PASSWORD=<пароль> \
BUBBLEWRAP_KEY_PASSWORD=<пароль> \
bubblewrap build --skipPwaValidation     # → app-release-signed.apk
```

Пароль keystore хранится отдельно (в git не попадает); alias — `sesame-portal`.
Пароли передаются только через переменные окружения — в git они не пишутся.

## Верификация приложения (обязательный шаг)

Chrome открывает приложение полноэкранно только после проверки Digital Asset
Links: сервер должен отдать `/.well-known/assetlinks.json` с пакетом и
SHA-256 отпечатком подписи APK. Пока файла нет — приложение работает, но в
custom tab с адресной строкой.

Маршрут реализован в Portal (`App::run()` → `AppBrandingTrait::assetLinksResponse()`)
и настраивается в `config.php` портала:

```php
'twa' => [
    'package_id' => 'ru.cbudu.sesameportal',
    'fingerprints' => [
        'CC:5D:20:8A:...'   // keytool -list -v -keystore ... | grep SHA256
    ],
],
```

Проверка: `curl -s https://portal.cbudu.ru/.well-known/assetlinks.json`.

> Отпечаток жёстко связан с keystore: если ключ утерян, пакет придётся
> удалять и ставить заново — храните резервную копию вне git.

## Установка и проверка

```bash
adb install -r app-release-signed.apk
adb shell am start -n ru.cbudu.sesameportal/.LauncherActivity
```

Проверять на устройстве/эмуляторе с Android 9.0 (API 28) и выше: в
`twa-manifest.json` задан `minSdkVersion: 28`, `targetSdkVersion: 36`.
На устройстве должен быть Chrome 72+ (без него срабатывает fallback в
custom tab).

## Версии

`appVersionCode` / `appVersion` в `twa-manifest.json` поднимаются командой
`bubblewrap update` (без `--skipVersionUpgrade`): versionCode + 1, versionName
спросит ввод. Обновление контента портала не требует пересборки APK —
достаточно обновить страницы на сервере.
