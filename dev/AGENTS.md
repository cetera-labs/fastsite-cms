# Dev-окружение (`dev/`)

Docker-окружение, в котором CMS из репозитория стоит на чистом сайте. Команды запускаются из
корня репозитория в Git Bash, WSL или Linux: `sh dev/dev.sh <команда>`, `make <команда>` —
обёртка над теми же командами; на Windows — `dev\dev.ps1` в PowerShell. Подробности и
подводные камни — `dev/README.md`.

## Файлы

- `dev.sh` — команды: `up`, `down`, `reset`, `build`, `install`, `test`, `phpstan`, `manifests`,
  `spec`, `spec-capture`, `e2e`, `shots`, `bash`, `mysql`, `logs`, `ps`, `php`. У `test`, `phpstan`,
  `manifests`, `spec-capture` и `php` аргументы уходят внутрь контейнера.
- `dev.ps1` — тот же набор для PowerShell: вызывает `docker compose` напрямую, без Git Bash.
  Флаг `-Wsl` в начале строки передаёт команду `dev.sh` внутри WSL (нужен WSL 2 с интеграцией
  Docker). Блока `param` здесь нет намеренно: PowerShell теряет короткие флаги вроде `-v` и `-g`
  в именованных аргументах, а через `$args` они уходят как есть; файл без UTF-8 BOM PowerShell 5.1
  читает в CP1251, где байт `0x82` из русской буквы — кавычка, и файл не разбирается.
- `docker-compose.yml` — `php` (php-fpm), `nginx`, `db` (MariaDB), `mailcatcher`, `memcached`,
  `e2e`, `shots` (служба снимков для MCP-инструмента `screenshot`, профиль `e2e`). Репозиторий
  подмонтирован в `/var/www/site/vendor/cetera-labs/cetera-cms`.
- `php/Dockerfile` — образ php-fpm: официальный `php` плюс расширения боевого образа.
- `nginx/site.conf` — повторяет правила боевого nginx (`common/fpm_ceteracms.conf`): всё, что не
  находится файлом, уходит во фронт-офис `cms/fo.php`, скрипты плагинов и тем — через
  `plugin_call.php`.
- `bin/build.sh` — собирает `www/cms` из репозитория симлинками, склеивает `css/global.css` и
  `js/vendor.js`, ссылает собранный новый back-office. Повторяет target `dist` из `build.xml`.
- `bin/install.sh` — проходит мастер `cms/setup.php` запросами его интерфейса.
- `bin/api-user.php` — готовит сайт к работе с REST API и MCP-сервером: пишет `api_jwt_key` в
  `.prefs`, заводит пользователя `agent` (пароль `agent`) в группе API и включает `mcp_dev_tools`
  с `mcp_shots_url`. Запускает `bin/install.sh`.
- `gen-manifests.php` — справочник CMS для агентов, пишет `manifests/*.json`.
- `gen-spec.php` — описание REST API: собирает `openapi.yaml` по docblock'ам контроллеров
  `Cetera\Api\*` и примерам из `spec-examples/`; вывод детерминирован.
- `spec-examples/` — живые ответы, снятые `spec-capture.php`; их проверяет `tests/Smoke/ApiSpecTest.php`.
- `release.sh` — выпуск версии: `VERSION`, пересборка `openapi.yaml`, раздел в `Changelog.txt`, тег, push.
- `site/composer.json` и `site/AGENTS.md` — что `bin/build.sh` кладёт в корень сайта; `mysql/`,
  `phpstan-stubs/`, `phpstan-bootstrap.php` — зависимости сайта и настройки анализатора.

## Что нужно знать при правке

- Сайт живёт в docker-томе `site`, репозиторий — рядом с ним в `vendor`. После `bin/build.sh`
  правки PHP, JS и Twig видны сразу: `www/cms` — симлинки. Пересобирать (`sh dev/dev.sh build`)
  нужно только после изменения склеиваемых файлов — `cms/app/**/*.css`, `cms/css/*.css` или
  `composer.json`.
- Порты и версия PHP меняются переменными: `DEV_HTTP_PORT` (8090), `DEV_MAIL_PORT` (10081),
  `DEV_DB_PORT` (53307), `DEV_PHP_VERSION` (`8.4-fpm`).
- Это же окружение поднимает CI (`.github/workflows/tests.yml`), поэтому команда, которая не
  работает локально через `dev.sh`, не заработает и в пайплайне. `shots` в CI не поднимается:
  `McpServerTest` проверяет dev-инструменты на `page_html`, а снимок — только руками.
- Docker Desktop на Hyper-V при первом монтировании каталога спрашивает разрешение на доступ к
  файлам. Если `up` висит на старте контейнеров — проверить, нет ли такого окна, иначе
  перезапустить Docker Desktop.
