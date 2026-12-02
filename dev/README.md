# Локальное окружение для разработки CMS

Docker-окружение, в котором CMS из этого репозитория установлена на чистый сайт.
Нужен только Docker (Docker Desktop на Windows). Команды запускаются из корня репозитория
в Git Bash, WSL или Linux: `sh dev/dev.sh <команда>` или `make <команда>`.

```sh
sh dev/dev.sh up      # первый запуск: composer install, сборка www, установка CMS (~1,5 мин)
```

| Адрес | Что там |
|---|---|
| http://localhost:8090/ | сайт (фронт-офис) |
| http://localhost:8090/cms/ | админка, вход `admin` / `admin` |
| http://localhost:10081/ | mailcatcher — все письма сайта |
| `127.0.0.1:53307` | MySQL, база/логин/пароль `cetera` |

Порты меняются переменными `DEV_HTTP_PORT`, `DEV_MAIL_PORT`, `DEV_DB_PORT`,
версия PHP — `DEV_PHP_VERSION` (тег официального образа `php`, по умолчанию `8.4-fpm`).

## Команды

| Команда | Что делает |
|---|---|
| `up` | поднять окружение; при первом запуске собрать сайт и установить CMS |
| `down` | остановить (сайт и БД сохраняются) |
| `reset` | удалить сайт и БД и поставить CMS заново |
| `build` | пересобрать сайт: composer install, `www/cms`, `css/global.css`, `js/vendor.js` |
| `install` | пройти мастер установки, если CMS ещё не установлена |
| `test ...` | тесты; аргументы уходят в phpunit, например `sh dev/dev.sh test --filter Http` |
| `manifests` | пересобрать `manifests/*.json` — справочник CMS для ИИ-агентов |
| `bash`, `mysql`, `logs`, `ps` | shell в php-контейнере, консоль MySQL, логи, состояние |
| `php ...` | php в контейнере, например `sh dev/dev.sh php -v` |

## Тесты

PHPUnit 10 (ставится в dev-сайт), конфиг `phpunit.xml.dist`, тесты в `tests/`. Прогон занимает ~20 секунд.
Набор `smoke` проверяет CMS, установленную в окружении:

| Тест | Что ловит |
|---|---|
| `PhpSyntaxTest` | `php -l` по всем PHP-файлам: синтаксис и ошибки компиляции на текущей версии PHP |
| `ClassLoadTest` | загрузку каждого класса ядра: несовместимость с родителем/интерфейсом, нереализованные абстрактные методы. Классы грузятся в дочернем процессе (`tests/bin/load-classes.php`), потому что такие ошибки фатальные |
| `TwigTemplatesTest` | компиляцию Twig-шаблонов ядра с тегами и фильтрами CMS |
| `SchemaTest` | совпадение БД после установки с XML-схемами — как панель «Repair» |
| `HttpTest` | фронт-офис, вход в админку, стартовую страницу и `data_*.php` админки с параметрами, как их шлёт UI |
| `ManifestsTest` | совпадение `manifests/*.json` с кодом и содержательность выписанных данных |
| `SiteSchemaTest` | выгрузку схемы контента (`Cetera\SiteSchema`): поля и отметки доступности сверяются с `types_fields`, `/api/structure*` отвечают JSON |
| `ApiAuthTest` | ворота авторизации REST API: 401 без токена и с неверным токеном, 403 без полномочий и на закрытой таблице, 429 по частоте, хэши паролей не уходят в ответ, `cms/api.php` с токеном и в режиме `api_legacy` |

### Проверки в браузере (e2e)

`sh dev/dev.sh e2e` — Playwright 1.58 в контейнере `e2e` (образ `mcr.microsoft.com/playwright`, `node_modules` — в docker-томе),
сценарии в `e2e/tests/`, прогон ~50 секунд. Каждый сценарий падает при JS-ошибке на странице или ответе сайта с кодом >= 400.
Покрыто: главная сайта, вход и выход из админки, неверный пароль, открытие каждого раздела навигации старой админки.
Отчёт с трассами упавших сценариев — `e2e/playwright-report/index.html`, скриншоты разделов — `e2e/test-results/sections/`.

Новый back-office (`/cms/ui.html`) сценариями не покрыт: страница и её ресурсы
(`build/cms/ui/desktop/app.js`, `desktop.json`) сайт отдаёт, но поведение интерфейса в браузере
никто не проверяет.

Другую версию PHP можно проверить так: `DEV_PHP_VERSION=8.2-fpm sh dev/dev.sh reset && sh dev/dev.sh test`.

## Как устроено

- Сайт лежит в docker-томе `site` (`/var/www/site`): `composer.json` из `dev/site`, `vendor`, `www`, `.prefs`.
- Репозиторий подмонтирован в `vendor/cetera-labs/cetera-cms` — туда, где CMS стоит на обычных сайтах,
  поэтому работает composer-режим установки (`cms/include/path_detect.php`). Зависимости ставятся
  composer'ом из `composer.json` репозитория.
- `www/cms` собирает `dev/bin/build.sh` по образцу `build.xml`, но из симлинков на `cms/` репозитория:
  **правки PHP, JS и Twig видны сразу**. Пересобирать (`build`) нужно только после изменения
  `cms/app/**/*.css` и `cms/css/main.css`/`setup.css` (склеиваются в `global.css`) или `composer.json`.
- Новый back-office берётся из `back-office/build` — после `npm run build:desktop` виден без пересборки сайта.
- CMS ставится `dev/bin/install.sh`: он проходит мастер `cms/setup.php` теми же запросами, что его UI,
  без установки темы (сайт с темой по умолчанию). После мастера `install.sh` всегда запускает
  `dev/bin/api-user.php`: он пишет `api_jwt_key` в `.prefs` и заводит пользователя `agent` в группе API,
  чтобы REST API на dev-сайте проверялся сразу.
- Образы публичные, приватный реестр не нужен: php-fpm собирается из `dev/php/Dockerfile`
  (официальный `php` плюс расширения боевого образа), nginx — официальный образ с конфигом
  `dev/nginx/site.conf`, который повторяет правила ceteracms из boilerplate сайтов.
  Благодаря этому то же окружение поднимается в CI.

## Манифесты для ИИ-агентов

`manifests/` — четыре JSON-файла, собранные из кода ядра: `widgets.json` (виджеты, их параметры
по умолчанию, шаблоны, редакторы), `events.json` (константы событий, где их вызывают и что в них лежит),
`prefs.json` (настройки `.prefs` из `FAQ.txt` плюс те, о которых в FAQ молчат), `rights.json`
(группы, разрешения на разделы и правила проверки прав).

```sh
sh dev/dev.sh manifests        # пересобрать manifests/
sh dev/dev.sh manifests --all  # виджеты вместе с плагинами dev-сайта — в stdout, файл не меняется
```

Собирает `dev/gen-manifests.php`. Вывод не зависит от машины: в файлы не пишутся ни дата, ни путь к сайту,
поэтому `ManifestsTest` сравнивает коммит с генерацией. После правки реестра виджетов в `initWidgets()`,
констант в `cms/include/constants.php`, регистрации событий или `FAQ.txt` манифесты пересобирают и коммитят
вместе с кодом. Список виджетов плагинов берётся из окружения, поэтому `--all` только печатает его в stdout.

## Статический анализ

`sh dev/dev.sh phpstan` — PHPStan (уровень 1) по ядру `cms/include/classes`. Конфигурация —
`phpstan.neon.dist`, накопленные замечания — `phpstan-baseline.neon`: анализ падает только на новых.
Псевдоним `Cetera\Catalog` создаётся в рантайме через `class_alias`, поэтому для анализатора он
объявлен в `dev/phpstan-stubs/Catalog.php`, а константы ядра задаёт `dev/phpstan-bootstrap.php`.

Когда замечание из baseline исправлено, файл перегенерируется:
`sh dev/dev.sh phpstan --generate-baseline`.

## CI

`.github/workflows/tests.yml` на каждый push и pull request поднимает это же окружение
(`dev/dev.sh up`) и прогоняет PHPUnit, PHPStan и Playwright. При падении сохраняются отчёт Playwright
и последние строки логов контейнеров. Отдельный `version.yml` проверяет теги релизов.

## Выпуск версии

```sh
sh dev/release.sh 3.81.0 --dry-run   # показать, что попадёт в Changelog.txt
sh dev/release.sh 3.81.0
```

Меняет `VERSION` в `cms/include/common.php`, дописывает в начало `Changelog.txt` раздел версии — заголовки
коммитов с прошлого тега, коммитит «Версия 3.81.0», ставит тег `3.81.0` и пушит master вместе с тегом —
Packagist подхватывает его сам. Запускается из master, совпадающего с origin. Если заголовки коммитов
нужно переформулировать, отредактируйте раздел в `Changelog.txt` отдельным коммитом после выпуска.
GitHub Action `.github/workflows/version.yml` на каждый тег проверяет, что тег совпадает с `VERSION`.

## Подводные камни

- Docker Desktop на Hyper-V при первом монтировании каталога спрашивает разрешение на доступ к файлам.
  Если `up` висит на старте контейнеров, проверьте, нет ли такого окна; если нет — перезапустите Docker Desktop.
