# Портал Артел МиК — нативная Android-обёртка

Нативное Android-приложение (Capacitor 8 / WebView) поверх веб-портала
`https://portal.cbudu.ru/`. Замена прежнему TWA-приложению (см. `twa-legacy/`).

| | |
|---|---|
| Пакет | `ru.cbudu.sesameportal` |
| Имя (рабочий стол) | Портал |
| Имя (о приложении) | Портал Артел МиК |
| minSdk / targetSdk | 24 (Android 7+) / 36 |
| Подпись | `keystore/sesame-portal.keystore` (тот же ключ, что был у TWA — обновление ставится поверх) |
| Страница входа | вышитый адрес `https://portal.cbudu.ru` |

## Возможности оболочки

- Полноэкранный WebView **без адресной строки** — не зависит от Chrome и от
  `assetlinks.json`.
- Нативная стартовая заставка (тёмная, с иконкой и спиннером) до первой
  загрузки страницы.
- Кнопка «назад»: назад по истории браузера, на главном экране — свернуть
  приложение.
- Офлайн-страница «Сервер портала недоступен» с кнопкой «Повторить»
  (`www/offline.html`) вместо системной страницы ошибки.
- Полноэкранный видео-плеер (`onShowCustomView`) — в дефолтной реализации
  Capacitor он отключён, здесь включён своим `WebChromeClient`.
- Скачивание видео/архива: перехват `DownloadListener` с сессионными куками →
  «Загрузки» (MediaStore на Android 10+, DownloadManager на Android 9).
- Сессия портала: куки WebView переживают перезапуск, «Запомнить меня» работает.
- Выбор файлов из веб-форм (загрузка брендинга), разрешения камеры/микрофона —
  от штатного `BridgeWebChromeClient`.

**Второй этап** (по решению): push-уведомления (FCM), автообновление APK.

## Структура

```
mobile/
├── capacitor.config.json    # appId, appName, server.url, errorPath, плагины
├── package.json             # зависимости npm (@capacitor/*)
├── www/                     # локальные ресурсы (offline.html) — копируются в Android-проект
├── keystore/                # подписной ключ (НЕ коммитить, держите резервную копию!)
├── android/                 # Android-проект (сгенерирован `npx cap add android`)
│   ├── app/src/main/java/ru/cbudu/sesameportal/MainActivity.java  # оболочка
│   ├── app/src/main/res/                               # иконки, темы, строки
│   └── gradle.properties                               # пароли подписи (НЕ коммитить)
├── twa-legacy/              # архив: twa-manifest.json и README прежнего TWA
└── dist/                    # готовые APK (после сборки)
```

## Сборка

Требуется: JDK **21** (установлен в `~/tools/jdk-21.0.13.1+2`) и Android SDK
(`~/Android/Sdk`, платформа `android-36`).

```bash
cd mobile
npm install                          # один раз
npx cap sync android                 # копирует www/ и конфиг в Android-проект

export JAVA_HOME=~/tools/jdk-21.0.13.1+2
export ANDROID_HOME=~/Android/Sdk
export PATH=$JAVA_HOME/bin:$PATH

cd android && ./gradlew assembleRelease
```

Готовый подписанный APK:
`android/app/build/outputs/apk/release/app-release.apk`

Пароли keystore — в `android/gradle.properties` (файл в `.gitignore`).

### Установка на устройство

```bash
adb install -r android/app/build/outputs/apk/release/app-release.apk
```

## Обновление версии

Перед каждой новой сборкой поднимите версию в `android/app/build.gradle`:

```groovy
versionCode 3        // +1 каждая сборка, иначе Android откажется обновлять пакет
versionName "2.1"    // видно в «Настройки → О приложении»
```

Подпись не меняется — обновление ставится поверх установленного приложения.

## Что проверено (эмуляторы)

- Android 15 (API 35) и **Android 9 (API 28)**: установка поверх TWA, вход на
  портал без адресной строки, сплэш, поворот экрана, кнопка «назад» (сворачивает,
  не закрывает), офлайн-страница в режиме полёта и возврат по «Повторить»,
  иконка/подпись «Портал» в лаунчере.

Не проверялось на эмуляторе (нужен живой девайс): реальное видео и скачивание —
логику стоит прогнать на вашем устройстве с учётной записью портала.
