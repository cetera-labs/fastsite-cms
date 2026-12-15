---
layout: default
title: Запись контента через REST API
nav_order: 3
parent: API Fastsite CMS
grand_parent: Руководство разработчика
---

# Запись контента через REST API

Эндпоинты создают, правят, перемещают, публикуют и удаляют материалы и разделы. Нужны, чтобы контент
правлял агент или внешний сервис, а не человек в back office.

Пишут штатные классы CMS — [Cetera\Section](https://cetera.ru/cetera_cms/doc/api/Cetera/Section.html),
[Cetera\Material](https://cetera.ru/cetera_cms/doc/api/Cetera/Material.html),
[Cetera\Catalog](https://cetera.ru/cetera_cms/doc/api/Cetera/Catalog.html),
[Cetera\ObjectDefinition](https://cetera.ru/cetera_cms/doc/api/Cetera/ObjectDefinition.html).
Запросов в БД контроллеры не делают: SQL обошёл бы валидацию полей, права
пользователя на раздел и события ядра, на которых держатся связанные материалы, подписки и журнал
аудита. Контроллеры — `Cetera\Api\CatalogController` и `Cetera\Api\MaterialController`, значения полей
проверяет `Cetera\Api\Content` по схеме типа из [Схемы контента сайта]({{site.baseurl}}/docs/developer-guide/api/site-schema.html).

Все действия требуют токен — см. [Авторизация в REST API]({{site.baseurl}}/docs/developer-guide/api/authorization.html).

## Эндпоинты разделов

| Адрес | Что делает | Главные параметры |
|---|---|---|
| `GET /api/catalog` | подразделы раздела в его порядке | `parent`, `hidden` (`0` — только видимые, `1` — только скрытые) |
| `GET /api/catalog/get` | раздел с полями, подразделами и счётчиками | `id` |
| `POST /api/catalog/create` | создаёт раздел через `Section::createChild()` | `parent`, `name`, `alias`, `typ`, `link`, `target`, `autoalias`, `autoalias_type`, `template`, `hidden` |
| `POST /api/catalog/update` | правит раздел и его поля через `Section::update()` | `id`, меняемые поля, `parent` для переноса |
| `POST /api/catalog/move` | переносит раздел через `Section::move()` | `id`, `parent` (или `dest`) |
| `POST /api/catalog/order` | меняет место раздела среди соседей через `Section::shift()` | `id`, `direction` (`up` / `down`) |
| `POST /api/catalog/copy` | копия раздела через `Section::copy()` | `id`, `dest`, `subs`, `materials` |
| `POST /api/catalog/delete` | удаляет раздел через `Section::delete()` — вместе с поддеревом и материалами | `id` |

## Эндпоинты материалов

| Адрес | Что делает | Главные параметры |
|---|---|---|
| `GET /api/material` | список материалов раздела или всего типа | `catalog`, `type`, `page`, `items_per_page`, `order`, `sort`, `subfolders`, `preview` |
| `GET /api/material/get` | материал со значениями полей | `id` |
| `POST /api/material/create` | создаёт материал через `Material::save()` | `catalog`, `type`, `name`, `alias`, поля типа, `publish` |
| `POST /api/material/update` | правит значения и переносит материал | `id`, поля типа, `catalog` |
| `POST /api/material/move` | переносит в другой раздел | `id`, `catalog` |
| `POST /api/material/publish` | публикует и снимает с публикации | `id`, `publish` (`1` / `0`) |
| `POST /api/material/copy` | копия материала через `Material::copy()` | `id`, `catalog`, `type`, `dry_run` |
| `POST /api/material/delete` | удаляет материал через `Material::delete()` | `id` |

Раздел задают номером (`12`) или путём (`"news/2026"`) — и в `parent`/`catalog`/`dest`, и в `id` запросов
`/api/catalog/*`. Путь подходит и от корня сайта (`"default/news"`, как в `full_url`), и от сервера по
умолчанию (`"news"`, как в `url`): агент копирует адрес прямо из ответа. Тип материалов в `type` — alias
(`"materials"`) или номер (`1`); без него берут `materials`. Номер материала в `id` — только число.

Копия материала получает все значения полей оригинала, его автора, даты и состояние публикации — поля в
запросе `copy` не принимают, иначе ответ не обещал бы того же, что стоит в оригинале. Правят копию
следующим запросом `update`. Alias копия получает свободный в новом разделе: занятое имя дополняется
`_copy`, затем `_copy_2`, и это правило отдаёт `Material::copyAlias()` — им же пользуется `copy()`.

## Что возвращает запись

Ответ любого действия описывает объект так, чтобы назвать место, а не номер строки: `id`, `alias`,
`name`, адреса раздела и ссылку предпросмотра.

```sh
curl -X POST https://site.example/api/material/create \
     -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
     -d '{"catalog":"news","name":"Как собрать урожай","alias":"harvest","text":"Текст материала","publish":0}'
```

```json
{
    "success": true,
    "data": {
        "id": 77,
        "alias": "harvest",
        "name": "Как собрать урожай",
        "type": "materials",
        "published": false,
        "url": "/docs-news/harvest",
        "full_url": "http://default/docs-news/harvest",
        "preview_url": "http://default/_preview_/docs-news/harvest",
        "dat": "2026-12-02 17:39:17",
        "dat_update": "2026-12-02 17:39:17",
        "catalog": {
            "id": 288, "alias": "docs-news", "name": "Новости",
            "url": "/docs-news/", "full_url": "http://default/docs-news/",
            "tree_path": "/root/item-0-1/item-1-2/item-288-289",
            "material_type": "materials",
            "preview_url": "http://default/_preview_/docs-news/",
            "parent": { "id": 1, "alias": "default", "url": "/", "parent": null }
        },
        "fields": {
            "tag": 1,
            "name": "Как собрать урожай",
            "alias": "harvest",
            "text": "Текст материала",
            "meta_title": null
        }
    },
    "message": "Материал создан"
}
```

Даты берутся из записанной строки: `dat` и `dat_update` ставит ядро запросом `NOW()`. Список
`fields` — значения полей так, как их показывает форма редактирования: поля, которые ведёт ядро
(`dat`, `dat_update`, `type`, `idcat`, `autor`), в него не входят.

Раздел отвечает шире: к описанию добавлены `template`, `hidden`, `is_server`, `is_link`, `tag`,
`autoalias`, `autoalias_type`, `inherits_permissions`, `link_of` для ссылки, а в `GET /api/catalog/get`
ещё `subsections`, `materials`, `drafts`, `fields` и список `children`.

## Проверка значений

Поля проверяет схема типа: вид значения, обязательность и допустимый набор. Плохое значение и занятый
alias отвечают одинаково — `422` с картой поле → сообщение на русском, а не падение:

```json
{
    "success": false,
    "errors": {
        "alias": "Alias может содержать латинские буквы, цифры, дефис, подчёркивание и точку"
    },
    "error": { "message": "Значения полей не прошли проверку" }
}
```

Поле, которого нет в типе, служебное поле (`dat`, `dat_update`, `type`, `idcat`, `autor`) и поле,
скрытое в разделе, отвечают сообщением под своим именем — агент правит то, на что указал ответ.
Сообщение об обязательности не перекрывает настоящую причину: если поле прислано, но не прошло проверку,
ответ говорит, чем оно плохо.

Alias раздела и материала принимают латинские буквы, цифры, дефис, подчёркивание и точку: ядро
вставляет alias в адрес страницы и в запрос. В разделе с автоалиасом alias не обязателен — его придумает
`Section` по названию, транслитерацией, если способ не указан.

## Режим без записи

`dry_run=1` в любом записывающем запросе проверяет права и значения и отвечает, что изменится, но не
пишет ни строки. На этом держится работа агента «сначала покажи, потом делай».

```sh
curl -X POST https://site.example/api/material/update \
     -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
     -d '{"id":77,"name":"Как собрать урожай за weekend","dry_run":1}'
```

```json
{
    "success": true,
    "dry_run": true,
    "data": { "id": 77, "alias": "harvest", "name": "Как собрать урожай", "preview_url": "..." },
    "changes": [
        { "field": "name",  "title": "Заголовок",  "from": "Как собрать урожай", "to": "Как собрать урожай за weekend" },
        { "field": "alias", "title": "Alias",      "from": "harvest",            "to": "harvest" },
        { "field": "catalog_id", "title": "Раздел", "from": 288,                 "to": 288 },
        { "field": "publish", "title": "Публикация", "from": "черновик",          "to": "черновик" }
    ],
    "message": "Это предпросмотр (dry_run): материал ещё не изменён"
}
```

`changes` — список того, что станет иначе, с названиями полей из схемы типа. Создание раздела отвечает
`will_create` с набором значений, удаление — `will_delete` со списком объектов, перенос раздела —
`changes` с адресами `from` и `to`. Копирование материала отдаёт три пары: в какой раздел попадёт копия,
какой адрес она получит и выйдет ли она на сайт. Настоящее удаление раздела отдаёт тот же список в
`removed`: у него уходят подразделы, материалы в них, права и ссылки на раздел. Ссылки, на которые
хватает прав, dry_run тоже проверяет: отказ приходит тем же `422` или `403`, что и без него.

## Черновики и предпросмотр

Материал публикуют сразу, как форма back office; `"publish":0` создаёт черновик. Черновика ещё нет на
сайте, поэтому просто читающему разделу его не видно. Параметр `preview=1` включает режим предпросмотра
(`Application::setPreviewMode()`), и список начинает отдавать черновики — там, где у пользователя есть
право писать материалы.

Ссылка на просмотр до публикации лежит в ответе: `preview_url` материала и раздела. Она ведёт на адрес
вида `http://default/_preview_/docs-news/harvest` — тот же, что даёт кнопка предпросмотра в админке.
Раздел на сайт не публикуют: скрытый раздел стоит в списке с отметкой `hidden` и открывается в
предпросмотре, а на сайте его нет.

## Права на запись

| Действие | Что требует контроллер |
|---|---|
| Список и чтение раздела, чтение материала | `PERM_CAT_VIEW` на раздел |
| Создание, правка, перенос, порядок, копирование, удаление раздела | `PERM_CAT_ADMIN` — то же разрешение, что требуют формы `cms/include/action_catalog.php` |
| Создание, правка и копирование материала | `PERM_CAT_OWN_MAT` или `PERM_CAT_ALL_MAT`; чужой материал правит только `ALL_MAT`, как back office |
| Публикация и снятие с публикации | `PERM_CAT_MAT_PUB`, его просят только при явной смене состояния |
| Правка полей, доступных администратору (`permissions`, `fields`, `server`, `templatedir`) | отказ с указанием, кто это настраивает, а не молчаливое игнорирование |

Права берутся из групп пользователя и наследуются от родительского раздела — ограничить агента одним
разделом можно средствами CMS, без правки кода API.

## События и журнал

Запись проходит через события ядра, поэтому её видят обработчики сайта и журнал аудита.

- разделы: `EVENT_CORE_DIR_CREATE`, `EVENT_CORE_DIR_EDIT`, `EVENT_CORE_DIR_DELETE`;
- материалы: `EVENT_CORE_MATERIAL_BEFORE_SAVE`, `EVENT_CORE_MATERIAL_AFTER_SAVE`,
  `EVENT_CORE_MATH_CREATE`, `EVENT_CORE_MATH_EDIT`, `EVENT_CORE_MATH_PUB`, `EVENT_CORE_MATH_UNPUB`,
  `EVENT_CORE_MATH_DELETE`, `EVENT_CORE_MATERIAL_COPY`.

События разделов и материалов включает настройка сайта `events_log_enabled` — ядро по умолчанию пишет в
журнал только события пользователей. Записи из API помечены в журнале префиксом `[API <token_id>]`, по
нему находят запрос, которым пришла правка.

## Ограничения

- Поле-файл (`pic`) принимает строкой путь относительно `/uploads/`: загрузку файла делает back office,
  отдельного эндпоинта для файлов нет.
- Скрытые в разделе поля записать нельзя. `visual_constructor` в схеме типа стоит записываемым, но
  форма раздела его не показывает (`shw=0`), и запрос получает отказ под именем поля.
- Права групп на раздел, видимость полей и настройки сервера правит администратор в back office:
  запрос с такими параметрами отвечает, кто это настраивает.
- Список материалов отдаёт не больше 200 строк за запрос; дальше — `page`.
- Материалы других типов (`users`, `dir_data`) через `/api/material` не пишут: у учётных записей свой
  эндпоинт, у разделов — `/api/catalog`.

## Смежные разделы

- [Схема контента сайта]({{site.baseurl}}/docs/developer-guide/api/site-schema.html) — названия, типы и
  записываемость полей перед тем, как писать значения.
- [Авторизация в REST API]({{site.baseurl}}/docs/developer-guide/api/authorization.html) — токен, группа
  API, лимит частоты запросов.
- [Описание API в формате OpenAPI]({{site.baseurl}}/docs/developer-guide/api/openapi.html) — все эти
  адреса машиночитаемо: параметры, схемы, коды ошибок и примеры по `GET /api/spec`.
- [Работа с материалами]({{site.baseurl}}/docs/developer-guide/inside/content.html),
  [Работа с разделами]({{site.baseurl}}/docs/developer-guide/inside/sections.html) — те же операции в PHP.

Проверка записи — `tests/Smoke/ApiWriteTest.php`.
