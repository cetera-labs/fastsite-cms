# Fastsite CMS: правила для ИИ-агентов

Файл — индекс: правила конкретного каталога лежат в `AGENTS.md` рядом с кодом, агент читает ближайший к файлу и идёт вверх по дереву, если своего нет.

Fastsite CMS (бывш. Cetera CMS) — PHP-CMS и eCommerce. Репозиторий — composer-пакет
`fastsite-labs/fastsite-cms` (на Packagist и в `vendor` сайта — под старым именем
`cetera-labs/cetera-cms`). PHP >= 8.1, MySQL, Twig. Линтеров нет.

## Карта каталогов

| Каталог | Что там | Правила |
|---|---|---|
| `cms/include/classes/Cetera/` | PHP-ядро: приложение, модель, выборки, виджеты | [AGENTS.md](cms/include/classes/Cetera/AGENTS.md) |
| `cms/include/` | скрипты старого BO API (`data_*.php`, `action_*.php`), bootstrap | [AGENTS.md](cms/include/AGENTS.md) |
| `cms/app/` | старый back-office на ExtJS 4 | [AGENTS.md](cms/app/AGENTS.md) |
| `cms/twig_templates/` | шаблоны виджетов и страниц ядра | [AGENTS.md](cms/twig_templates/AGENTS.md) |
| `back-office/` | новый back-office на Ext JS 7, заморожен | [AGENTS.md](back-office/AGENTS.md) |
| `dev/` | Docker-окружение, команды сборки и релиза | [AGENTS.md](dev/AGENTS.md) |
| `dev/site/` | шаблон сайта в окружении: `composer.json` и `AGENTS.md` для его корня | [AGENTS.md](dev/site/AGENTS.md) |
| `tests/` | PHPUnit smoke | [AGENTS.md](tests/AGENTS.md) |
| `examples/` | эталонные плагин и тема, их ставит smoke-тест | [AGENTS.md](examples/AGENTS.md) |
| `e2e/` | Playwright | [AGENTS.md](e2e/AGENTS.md) |
| `docs/` | руководство, публикуется GitHub Pages | [AGENTS.md](docs/AGENTS.md) |
| `manifests/` | справочник по виджетам, событиям, настройкам и правам — только из генератора | `dev/gen-manifests.php` |
| `cms/.dbschema/` | схема БД ядра (`core.xml`), правится при изменении таблиц | `Cetera\Schema` |
| `cms/lang/` | переводы интерфейса на английский | `$translator->_()` |

## Общее

- **Комposer-режим.** `cms/include/path_detect.php` ждёт CMS в `DOCROOT/../vendor/cetera-labs/cetera-cms`,
  `CMSROOT` указывает туда; legacy-режим с `DOCROOT/library` удалён (`COMPOSER_INSTALL` всегда `true`, константа осталась для совместимости).
  Пути берут из констант `cms/include/constants.php` (`DOCROOT`, `WWWROOT`, `CMS_DIR`, `VENDOR_PATH`), не из строк в коде.
- **Точки входа.** `cms/fo.php` — фронт-офис: маршруты `/imagetransform/...`, `/api/entity/...`,
  `/api/...` (контроллеры `Cetera\Api\*`), `/mcp` (`Cetera\Mcp\*` — MCP-сервер) и открытые текстовые
  `/robots.txt`, `/llms.txt`, `/llms-full.txt` (`Cetera\Llms\Generator`), затем шаблоны активной темы.
  `cms/index.php` — админка. `cms/api.php` — старый JSON API по параметру `mode`. `cms/widget.php` — виджет через AJAX.
- **Схема контента.** `Cetera\SiteSchema` отдаёт типы материалов, их поля и дерево разделов через
  `GET /api/structure`; по ней видно, какие поля вообще можно писать.
- **Запись контента.** `/api/catalog/*` и `/api/material/*` (`Cetera\Api\CatalogController`,
  `MaterialController`) пишут штатными классами CMS; `dry_run=1` показывает изменение без записи.
- **Авторизация API.** Действия `Cetera\Api\*` закрыты: открыто то, что контроллер перечислил в
  `$publicActions`. Токен выдаёт `POST /api/getToken` (группа `GROUP_API`), ключ и лимиты — `api_*` в `.prefs`.
- **Описание API.** `openapi.yaml` в корне пакета собирает `dev/gen-spec.php` по коду контроллеров и
  живым ответам; сайт отдаёт его без токена по `GET /api/spec`, расхождение ловит `tests/Smoke/ApiSpecTest.php`.
- **Карта сайта для моделей.** `/llms.txt` называет видимые разделы и опубликованные материалы,
  `/llms-full.txt` добавляет их тексты в markdown (`Cetera\Llms\Markdown`). Сборщик в ядре, как MCP-сервер:
  адрес должен быть на любом сайте. Закрывают настройки `llms_off` и `llms_texts_off`.
- **Конфиг сайта** — ini-файл `DOCROOT/.prefs` (плюс `.prefs.local` в разработке), читается
  `$application->getVar()`; параметры описаны в `FAQ.txt` и в `manifests/prefs.json`.
- **Локализация.** исходные строки — на русском (`$translator->_('...')`), переводы в `cms/lang/`, комментарии тоже.
- **Схема БД** — XML (`cms/.dbschema/core.xml`, `schema.xml` плагинов и тем), приводится к БД
  через `Cetera\Schema`. Миграций нет: изменил таблицы — поправь `core.xml`.
- **Задачи** — Jira-проект **CCTM** (https://pm.cetera.ru/projects/CCTM), ключи `CCTM-N`, REST —
  `https://pm.cetera.ru/rest/api/2/...`. Заголовок коммита — строка истории изменений: `CCTM-N Что изменилось`.
- **CI** — GitHub Actions: `tests.yml` гоняет PHPUnit, PHPStan и Playwright в том же Docker-окружении
  на каждый push и pull request, `version.yml` проверяет тег релиза, `packagist.yml` обновляет пакет.
- **Релиз** — константа `VERSION` в `cms/include/common.php` и тег с тем же номером;
  выпуск через `sh dev/release.sh X.Y.Z`: он же пересобирает `openapi.yaml` и пишет раздел в `Changelog.txt`.

## Сборка и деплой

- Зависимости PHP — `composer install` (PHP >= 8.1). Пакет `cetera-labs/library` (ExtJS 4, ace,
  cropper) — это [cetera-labs/cms-library](https://github.com/cetera-labs/cms-library); версия 13.0.0
  совпадает с бывшим архивом `cms.cetera.ru/lib.zip`. Пока в `composer.json` сайта есть блок
  `repositories` с тем архивом, composer берёт его, а не Packagist.
- `phing/phing` — в `require`, не в `require-dev`: сайты вызывают `phing -f vendor/cetera-labs/cetera-cms/build.xml`
  в `post-update-cmd`, в том числе на боевых серверах с `--no-dev`.
- `build.xml` (target `dist`) — деплой в соседний сайт: пути относительные, он рассчитан на запуск из
  `www/../vendor/cetera-labs/cetera-cms`. Склеивает `cms/js/vendor.js` и `cms/css/global.css`, копирует
  `cms/*`, собранный UI из `back-office/build` и статику включённых плагинов (через `\Cetera\Phing`).

## Плагины и темы

Плагины лежат в `DOCROOT/plugins/<имя>` либо ставятся composer-пакетами: список даёт
`vendor/cetera-labs/cetera-cms-plugins.php`, читает его `Cetera\Plugin::enum()`. Структура плагина:
`info.json`, `config.php` (подключается в `Application::initPlugins()`, там регистрируются виджеты
и модули BO), `install.php`, `schema.xml`, `classes/`, `ext/` (JS для старого UI), `widgets/`, `lang/`.
Темы — `DOCROOT/themes/<name>` по той же схеме, плюс шаблоны в `<theme>/design/` и `widgets/`. Минимальные рабочие
примеры темы и плагина лежат в `examples/`: их ставит на сайт `tests/Smoke/ExamplesTest.php`.

## Проверка изменений

```sh
sh dev/dev.sh up                    # окружение: http://localhost:8090/cms/, вход admin/admin
sh dev/dev.sh test --filter Http    # нужный класс тестов (~20 с на весь smoke)
sh dev/dev.sh phpstan               # PHPStan уровня 1 по ядру
sh dev/dev.sh e2e                   # Playwright (~50 с)
```

Перед коммитом — полный прогон `sh dev/dev.sh test`. Подробности и подводные камни — `dev/README.md`.
