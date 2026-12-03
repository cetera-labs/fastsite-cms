---
layout: default
title: MCP-сервер для ИИ-агентов
nav_order: 5
parent: API Fastsite CMS
grand_parent: Руководство разработчика
---

# MCP-сервер для ИИ-агентов

MCP (Model Context Protocol) — протокол, которым ассистент узнаёт, что можно сделать с сайтом, и
делает это. Сайт отвечает по адресу `POST /mcp`: клиент получает список инструментов с `inputSchema`
и вызывает их, не подбирая запросы по документации. Код — `cms/include/classes/Cetera/Mcp/`
(`RpcController`, `Protocol`, `Api`, `Tools`, `Dev`), маршрут `mcp` объявлен в `cms/fo.php` рядом с
эндпоинтами `/api`.

Сервер стоит в ядре, а не в плагине: у него тот же вход, что у `/api`, те же права и тот же токен,
поэтому он доступен на любом сайте сразу после обновления CMS.

## Чем он отличается от REST API

[Описание в OpenAPI]({{site.baseurl}}/docs/developer-guide/api/openapi.html) адресовано программе:
клиент собирает запрос по `paths` и схемам. Агент выбирает действие из готового списка — ему подавай
`tools/list` с названием, описанием и схемой аргументов каждого инструмента. Разные формы одного
содержания, поэтому MCP-сервер не заменяет API, а вызывает его: каждый инструмент идёт через тот же
контроллер `Cetera\Api\*` и внутри процесса PHP, без второго HTTP-запроса к сайту. Проверка значений
по схеме типа, полномочия на раздел, `dry_run` и запись в журнал аудита остаются контроллеру.

Права те же, что у API: токен из `POST /api/getToken`, пользователь в группе **API** (`GROUP_API`),
лимит `api_rate_limit`, метка `[API <token_id>]` в журнале. Отдельного выключателя серверу не сделали —
у пользователя без `GROUP_API` запрос не проходит авторизацию. Подробности — в
[Авторизации в REST API]({{site.baseurl}}/docs/developer-guide/api/authorization.html).

## С чего начинают

```sh
TOKEN=$(curl -s -X POST https://site.example/api/getToken \
        -H 'Content-Type: application/json' \
        -d '{"login":"agent","password":"..."}' | jq -r .data.token)

curl -X POST https://site.example/mcp \
     -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
     -d '{"jsonrpc":"2.0","id":1,"method":"initialize",
          "params":{"protocolVersion":"2025-11-25","capabilities":{},
                    "clientInfo":{"name":"curl","version":"1"}}}'
```

```json
{
    "jsonrpc": "2.0",
    "id": 1,
    "result": {
        "protocolVersion": "2025-11-25",
        "capabilities": { "tools": { "listChanged": false } },
        "serverInfo": { "name": "fastsite-cms", "title": "Fastsite CMS", "version": "3.81.3" },
        "instructions": "Контент сайта правят только инструментами: сначала get_site_schema, затем find_materials или list_sections, и после этого create_material, update_material, move_section. Значения полей принимаются те, что схема объявила writable. Перед записью проверьте намерение тем же вызовом с dry_run=1: ответ покажет, что изменится. Ошибку поля инструмент возвращает со списком полей - исправьте значение и повторите вызов."
    }
}
```

`instructions` читает модель, а не программа: текст говорит порядок «схема → поиск → запись» и
напоминает про `dry_run`. `listChanged` выключен, потому что сообщений об изменении списка инструментов
сервер не рассылает — список меняется только вместе с настройкой `mcp_dev_tools`.

## Транспорт

Streamable HTTP без состояний: одно сообщение — один ответ JSON, сессий нет, событийный поток не
открывается.

| Сообщение | Ответ |
|---|---|
| `POST /mcp` с запросом JSON-RPC | `200` и `{"jsonrpc":"2.0","id":…,"result":…}` |
| Уведомление (сообщение без `id`) | `202` и пустое тело |
| Пакет сообщений (массив) | `200` с массивом ответов; из одних уведомлений — тот же `202` |
| `GET /mcp` | `405` — событийного потока у сервера нет |
| Без токена или с просроченным | `401` в форме API: `{"success":false,"error":{"message":"…"}}` |
| С чужим `Origin` | `403` — страница другого сайта не получает доступа к контенту через браузер |

Поддерживаемые редакции протокола — `2025-11-25` и `2025-06-18`. Клиент, который запросил другую,
получает версию сервера; заголовок `MCP-Protocol-Version` из последующих запросов сервер проверяет и
на неизвестную версию отвечает `400` с кодом `-32600`.

Методы: `initialize`, `ping`, `tools/list`, `tools/call`. `notifications/initialized` и другие
уведомления принимаются, но ответа не требуют.

## Инструменты

`tools/list` отдаёт описания с `inputSchema`, `title`, `description` и `annotations`
(`readOnlyHint`, `destructiveHint`, `idempotentHint`) — по ним клиент и модель понимают, читать или
писать. Вот что сервер умеет:

| Инструмент | Что делает | Аргументы |
|---|---|---|
| `get_site_schema` | типы материалов с полями и дерево разделов; `detailed=1` добавляет редакторы, служебные поля, классы PHP и события сайта | `detailed`, `type` |
| `list_sections` | разделы с адресами, типом материалов и числом записей | `parent`, `hidden` |
| `find_materials` | материалы по подстроке `q` в названии, alias, коротком и полном тексте | `q`, `catalog`, `type`, `page`, `limit`, `subfolders`, `preview` |
| `get_material` | описание материала и значения его полей | `id`, `type` |
| `create_material` | создаёт материал, `dry_run=1` отвечает списком изменений | `catalog`, `fields`, `type`, `publish`, `dry_run` |
| `update_material` | меняет присланные поля; переносит (`catalog`) и публикует (`publish`) | `id`, `fields`, `catalog`, `publish`, `dry_run` |
| `move_section` | переносит раздел, адреса пересчитывает ядро | `id`, `parent`, `dry_run` |
| `get_widget_docs` | виджеты сайта: параметры по умолчанию, шаблоны, способ вызова | `name` |
| `render_widget` | HTML виджета и фактически применённые параметры | `name`, `params` |

Чтение контента описано в смежных разделах — [Схема контента сайта]({{site.baseurl}}/docs/developer-guide/api/site-schema.html),
[Запись контента через REST API]({{site.baseurl}}/docs/developer-guide/api/content-write.html): те же
параметры, те же ответы. Раздел задают номером или путём от корня (`"default/news"`), тип материалов —
alias или номером.

## Ответ инструмента

Результат `tools/call` содержит короткую подпись для модели в `content[]` и те же данные структурированно
в `structuredContent`. Ответы сокращены: список даёт `id`, `alias`, название, тип и адреса, значения
длинных полей отдаёт `get_material`.

```json
{
    "jsonrpc": "2.0",
    "id": 7,
    "result": {
        "content": [{ "type": "text", "text": "{\"success\":true,\"message\":\"Материал создан\",…" }],
        "structuredContent": {
            "success": true,
            "message": "Материал создан",
            "material": {
                "id": 26, "alias": "harvest", "name": "Как собрать урожай", "type": "materials",
                "published": true, "url": "/docs-news/harvest",
                "preview_url": "http://default/_preview_/docs-news/harvest",
                "catalog": { "id": 49, "alias": "docs-news", "name": "Новости", "url": "/docs-news/" }
            },
            "fields": { "name": "Как собрать урожай", "alias": "harvest", "text": "Текст материала", "short": "Коротко" }
        },
        "isError": false
    }
}
```

`dry_run` отвечает тем же списком `changes` с парами `from` → `to`, что и REST API, и не пишет ни
строки:

```json
{
    "success": true,
    "dry_run": true,
    "message": "Материал создан не будет: в запросе dry_run",
    "changes": [
        { "field": "name",  "title": "Заголовок", "from": null, "to": "Как собрать урожай" },
        { "field": "alias", "title": "Alias",     "from": null, "to": "harvest" },
        { "field": "publish", "title": "Публикация", "from": "черновик", "to": "опубликован" }
    ]
}
```

## Ошибки

Ошибки протокола — коды JSON-RPC: `-32700` (тело не разобралось как JSON), `-32600` (сообщение не
похоже на запрос, нет `jsonrpc: "2.0"`, неподходящая версия протокола), `-32601` (метода нет),
`-32602` (параметры не подходят), `-32603` (сбой сервера). Неизвестный инструмент — `-32602`, и в
сообщении перечислен список имён:

```json
{ "error": { "code": -32602, "message": "Инструмент \"no_such_tool\" неизвестен серверу. Доступны: get_site_schema, list_sections, …" } }
```

Отказ самого инструмента кодом протокола не считается. Плохое значение поля, занятый alias, нет прав
на раздел — это `isError: true` с картой ошибок по полям на русском: модель видит причину, правит
аргументы и повторяет вызов, а не получает разорванное соединение.

```json
{
    "content": [{ "type": "text", "text": "{\"success\":false,\"error\":\"Материал с таким alias уже существует\",…}" }],
    "structuredContent": {
        "success": false,
        "error": "Материал с таким alias уже существует",
        "errors": { "alias": "Материал с таким alias уже существует" }
    },
    "isError": true
}
```

Исключение ядра, у которого нет кода из списка протокола (например, ошибка БД), наружу не выходит:
в ответе остаётся `-32603` с сообщением, но не стек.

## Инструменты разработки

Три инструмента нужны, чтобы агент видел результат своей правки. Они появляются в `tools/list` только
при включённой настройке `mcp_dev_tools`, поэтому на рабочих сайтах их нет.

| Инструмент | Что делает | Аргументы |
|---|---|---|
| `seed_demo_content` | создаёт раздел `demo-<тип>` и по несколько материалов каждого типа — на пустом сайте появляется что смотреть | `parent`, `types`, `items`, `dry_run` |
| `page_html` | отдаёт разметку страницы сайта по её относительному адресу | `path`, `max_length` |
| `screenshot` | просит службу Playwright открыть страницу и возвращает снимок | `path`, `width`, `height`, `full` |

`page_html` принимает только адрес этого сайта: путь вроде `"/news/"` разворачивается до его домена, а
`"//other.example/x"` и чужой домен отвергаются. Разметку обрезает по `max_length` (по умолчанию 20 000
знаков) и честно сообщает `truncated: true`.

`screenshot` возвращает блок картинки — его ассистенты показывают, а не пересказывают:

```json
{
    "content": [{ "type": "image", "mimeType": "image/png", "data": "iVBORw0KGgoAAAANS…" }],
    "structuredContent": { "url": "http://default/docs-news/harvest", "width": 1280, "height": 800, "bytes": 11292 },
    "isError": false
}
```

Адрес службы задаёт настройка `mcp_shots_url` (по умолчанию `http://shots:3000`). В локальном
окружении за неё отвечает сервис `shots` на образе Playwright (`dev/docker-compose.yml`), его поднимают
`sh dev/dev.sh shots`. Служба снимает только хосты из `ALLOW_HOSTS` и отдаёт PNG по
`GET /?url=&width=&height=&full=`.

## Подключение к ассистенту

Сервер говорит по HTTP, поэтому клиенту достаточно адреса и заголовка с токеном:

```json
{
    "mcpServers": {
        "fastsite-cms": {
            "type": "streamableHttp",
            "url": "https://site.example/mcp",
            "headers": { "Authorization": "Bearer <токен>" }
        }
    }
}
```

Клиенты, которые умеют только stdio, соединяют тем же адресом через `mcp-remote`
(`npx mcp-remote https://site.example/mcp --header "Authorization: Bearer <токен>"`).

Токен живёт `api_jwt_lifetime` (по умолчанию сутки), поэтому долгоживущим сессиям его нужно обновлять
— заново получить `POST /api/getToken` и перезапустить соединение. Состояния на сервере нет: любой
запрос самодостаточен, `initialize` повторять не обязательно.

## Ограничения

- Удаления через MCP нет: `delete` остался эндпоинтом REST API, чтобы агент не терял данные одним
  вызовом инструмента. Правку разделов и материалов всегда начинают с `dry_run`.
- Поле-файл (`pic`) принимает путь относительно `/uploads/`, загрузку файла делает back office.
- Список отдаёт не больше 100 строк за вызов, дальше — `page`; HTML — не больше 20 000 знаков.
- Виджетные инструменты (`get_widget_docs`, `render_widget`) читают `manifests/widgets.json`; виджеты
  плагинов, которых в манифесте нет, `get_widget_docs` берёт из реестра приложения и помечает, что
  описания параметров у них нет.
- `tools/list` меняется только вместе с настройками сайта — `listChanged` выключен, переподключение
  не нужен.

## Проверка

`tests/Smoke/McpServerTest.php` ходит на `/mcp` dev-сайта с токеном пользователя `agent`: проверяет
`initialize`, `ping`, `tools/list`, `tools/call`, правила транспорта (`202` без тела, `405` на `GET`,
`401` без токена, `-32601`/`-32602`) и полный цикл работы с материалом — `dry_run`, запись, чтение
полей, правку, публикацию, поиск `q`, перенос раздела и ошибку занятого alias. Dev-инструменты тест
включает и выключает той же настройкой `mcp_dev_tools`.

## Смежные разделы

- [Схема контента сайта]({{site.baseurl}}/docs/developer-guide/api/site-schema.html) — что отдаёт
  `get_site_schema`.
- [Запись контента через REST API]({{site.baseurl}}/docs/developer-guide/api/content-write.html) — что
  делают `create_material`, `update_material`, `move_section`.
- [Авторизация в REST API]({{site.baseurl}}/docs/developer-guide/api/authorization.html) — токен,
  группа API, лимиты частоты, журнал аудита.
- [Описание API в формате OpenAPI]({{site.baseurl}}/docs/developer-guide/api/openapi.html) — та же
  функциональность для программных клиентов.
