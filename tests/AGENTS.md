# Тесты (`tests/`)

Набор один — `smoke`: проверяет CMS, установленную в Docker-окружении, а не изолированные классы.
Запуск внутри php-контейнера: `sh dev/dev.sh test`, отдельный файл —
`sh dev/dev.sh test --filter Manifests`. Прогон ~20 секунд, PHPUnit 10, конфиг `phpunit.xml.dist`.

## Как устроено

- `bootstrap.php` задаёт `TEST_SITE` (`/var/www/site`, меняется переменной `CMS_TEST_SITE`) и
  `TEST_SRC` (корень репозитория), подключает `vendor/autoload.php` сайта и `Support/Cms.php`.
  Отсюда тесты видят CMS так же, как её видит сайт.
- `Support/Cms.php` — общие помощники: `Cms::app()` поднимает `Cetera\Application` как скрипты из
  `www/cms` и вызывает `restore_error_handler()` / `restore_exception_handler()`, чтобы ошибки
  ловил PHPUnit, а не обработчик CMS; `Cms::url()` — адрес сайта внутри docker-сети (`http://nginx`);
  `Cms::phpFiles()` — список файлов репозитория для проверок по дереву.
- Классы в `Smoke/`, namespace `Cetera\Tests\Smoke`, имена `*Test.php`.

## Что ловит какой тест

| Тест | Проверка |
|---|---|
| `PhpSyntaxTest` | `php -l` по всем PHP-файлам репозитория |
| `ClassLoadTest` | загрузка каждого класса ядра; фатальные ошибки — в дочернем процессе (`bin/load-classes.php`) |
| `TwigTemplatesTest` | компиляция Twig-шаблонов ядра с тегами и фильтрами CMS |
| `SchemaTest` | совпадение БД после установки с `cms/.dbschema/core.xml` — как панель «Repair» |
| `EntityClassesTest` | сгенерированные классы объектов содержат свойство под каждое поле метаданных ORM — иначе Doctrine падает при чтении строк |
| `HttpTest` | фронт-офис, вход в админку, `data_*.php` с параметрами интерфейса |
| `ManifestsTest` | совпадение `manifests/*.json` с кодом и содержательность данных |
| `SiteSchemaTest` | схему контента `Cetera\SiteSchema`: отметки `writable`/`service`/`adminOnly` сверены с `types_fields`, дерево разделов без повторов, `/api/structure*` |
| `ApiAuthTest` | ворота авторизации REST API: 401 без токена, 403 без полномочий, 429 по частоте, токен агента, закрытые хэши паролей, `api_legacy` для `cms/api.php` |
| `ApiWriteTest` | запись контента через REST API: разделы и материалы штатными классами, `422` с картой ошибок по полям, `dry_run` не пишет ни строки, черновик виден по `preview_url`, в журнале запись помечена `[API ...]` |
| `ApiSpecTest` | описание API `openapi.yaml`: файл совпадает со свежей генерацией, сайт отдаёт `/api/spec` теми же байтами, каждый `x-action` — существующее действие контроллера, примеры и живые ответы проходят свои схемы |
| `AgentsDocsTest` | индекс `AGENTS.md`: ссылки карты ведут на существующие файлы, все файлы в карте, тексты короткие |
| `ImageFormatsTest`, `MenuHiddenTest`, `SessionGcTest`, `WidgetErrorTest` | проверки по конкретным местам ядра |

Описание каждой проверки и подводные камни — `dev/README.md`.

## Правила

- Новый PHP-файл или класс подхватываются `PhpSyntaxTest` и `ClassLoadTest` сами, тест писать не
  нужно. Проверяется поведение — добавляйте тест в `Smoke/`.
- Обращение к сайту — только через `Cms::url()` и HTTP-клиент, путь к репозиторию — через `TEST_SRC`.
- После правки — только затронутые файлы тестов, полный прогон один раз перед коммитом.
