# PHP-ядро CMS (`Cetera\`)

Пространство имён `Cetera\` подключается PSR-0 из `composer.json` пакета
(`"Cetera\\": "cms/include/classes/"`), поэтому новый класс кладётся сюда по имени пространства
без дополнительной регистрации.

## Где что искать

- `Application.php` (~2150 строк) — синглтон: БД (Doctrine DBAL и ORM), сессия,
  аутентификация (`laminas-authentication`), роутер (`laminas-router`), переводчик, кэш,
  плагины, виджеты, текущий сервер/раздел/пользователь. В конструкторе вешает
  `set_exception_handler()` — потому CLI-скрипты вызывают `restore_exception_handler()`.
- Модель: `Server.php` → `Catalog.php` / `Section.php` (дерево nested set в `CDBTree.php`,
  таблица `dir_structure`) → `Material.php`. Материал — `DynamicFieldsObject`, поля заданы
  типами материалов (`ObjectDefinition.php`, `ObjectField.php`).
- Выборки: `Iterator/` — `Base`, `DbObject`, `Material`, `User`, `Chain`, `Linkset*`,
  `DynamicObject*`; каталоги — в `Iterator/Catalog/` (`Catalog`, `Children`, `Path`).
  Так читают списки: `$catalog->getMaterials(...)`, `User::find()`.
- Виджеты: `Widget/` — по каталогу на виджет; `Widget/Widget.php` — база, `Widget/Templateable.php` —
  шаблоны. Реестр ядра — `Application::initWidgets()`, добавление плагина — `registerWidget()`,
  получение — `getWidget($name, $params)`.
- События: `Event.php` (дубли констант `EVENT_*` из `../../constants.php`), `attach()` / `trigger()`.
- Пользователи: `User.php` и `User/` (внешние типы и адаптеры `UserAuthAdapter`, `ExternalUserAuthAdapter`).
- REST API: `Api/AbstractController.php` (JWT по `api_jwt_key`) и контроллеры `Entity`, `Index`,
  `Structure`, `User`, `Catalog`, `Material`; помощники `Api/Content.php`, `Api/Token.php`,
  `Api/RateLimiter.php`, `Api/NotFound.php`. Маршруты задаёт `cms/fo.php`; действия закрыты, публичное
  только из `$publicActions`, токен выдают пользователю BO из группы `GROUP_API`.
- Запись контента: `Api/CatalogController.php` и `Api/MaterialController.php` пишут разделы и материалы
  штатными классами (`Section::createChild()/move()/shift()`, `Material::save()`), не запросами в БД; значения
  сверяет `Api/Content.php` по схеме `SiteSchema`, `dry_run=1` отвечает без записи, права — `User::allowCat()`.
- Схема контента сайта: `SiteSchema.php` собирает типы материалов, их поля и дерево разделов —
  `GET /api/structure` (`/types`, `/catalogs`, `/download`). Служебные поля ядра и поля админки
  помечены `service` / `adminOnly` и `writable=false`: писать их нельзя.
- Описание API: корневой `openapi.yaml` (OpenAPI 3.1) собирает `dev/gen-spec.php` по docblock'ам
  контроллеров `Api/` и примерам из `dev/spec-examples`; `GET /api/spec` отдаёт файл как есть.
- MCP-сервер: `Mcp/RpcController.php` принимает JSON-RPC на `POST /mcp`, `Mcp/Protocol.php` держит
  `initialize`/`ping`/`tools/list`/`tools/call`, `Mcp/Tools.php` описывает инструменты и ведёт реестр
  инструментов плагинов (`register()`, `Application::registerMcpTool()`), вызывает контроллеры `Api/`
  внутри процесса (`Mcp/Api.php`); `Mcp/Dev.php` — dev-инструменты по `mcp_dev_tools`. Транспорт без сессий
  и SSE (`GET` — 405, уведомление — `202`), ошибка поля — `isError` в результате, не код JSON-RPC.
- Карта сайта для моделей: `Llms/Generator.php` строит `/llms.txt` и `/llms-full.txt` из видимых разделов
  и опубликованных материалов текущего сервера, `Llms/Markdown.php` сводит html поля `text` в markdown.
  Маршруты — в `cms/fo.php` рядом с `robots.txt`: адрес открыт без токена, скрытые разделы и черновики
  в карту не идут. Настройки `llms_*` — в `FAQ.txt`.
- прочее: `BackOffice.php` (модули и журнал BO), `Plugin.php`, `Theme.php`, `Menu.php`, `Cache/`,
  `Schema.php` (схемы модулей лежат в `$schemas` под ключами `plugin_<имя>`/`theme_<имя>`; и `schema.xml`, и дамп SQL
  модулю факультативны), `ImageTransform.php`, `Util.php`, `Base.php`, `Twig/` (тег `{% widget %}`).
- Ошибки: `Exception/CMS.php`, `Exception/Form.php` (ошибка поля формы), `Exception/Auth.php`, `Exception/HTTP.php`; обработчик — `Application::exception_handler()`. В лог идут только `E_NOTICE` и `E_DEPRECATED`, остальное `Application::error_handler()` поднимает как исключение, поэтому отсутствующий ключ массива на PHP 8 обрывает установку модуля: недостающие атрибуты схемы подставляют `ObjectDefinition::fix_field_params()` и `Schema::parseSchema()`.

## Правила

- Пути — только из констант (`DOCROOT`, `WWWROOT`, `CMSROOT`, `CMS_DIR`, `THEME_DIR`), не строками.
- Права проверяют `User::hasRight()`, `allowBackOffice()`, `allowAdmin()`, `allowCat()`,
  `Section::allowAccess()`; список правил — `manifests/rights.json`.
- Изменил реестр виджетов, константы событий или прав — пересобрать `sh dev/dev.sh manifests`; изменил эндпоинт `Cetera\Api\*` — `sh dev/dev.sh spec`; расхождения ловят `ManifestsTest` и `ApiSpecTest`.
- Правка инструментов `Mcp/Tools.php`, `Mcp/Dev.php` или реестра плагинов — правят `docs/docs/developer-guide/api/mcp.md`; проверяют `tests/Smoke/McpServerTest.php` и `ExamplesTest` (инструмент плагина из `examples/`).
- Правка `Llms/Generator.php` или `Llms/Markdown.php` — правят `docs/docs/developer-guide/api/llms-txt.md` и `FAQ.txt`; проверяет `tests/Smoke/LlmsTest.php`.
- Правки здесь проверяются так: `sh dev/dev.sh test --filter 'ClassLoad|PhpSyntax|Manifests'`
  и `sh dev/dev.sh phpstan` (уровень 1, накопленное в `phpstan-baseline.neon`).
- Таблицы ядра описаны в `cms/.dbschema/core.xml`; после изменения модели править его, не миграции.
- Строки интерфейса — на русском через `$translator->_('...')`, комментарии тоже.
