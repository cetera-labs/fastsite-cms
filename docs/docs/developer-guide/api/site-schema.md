---
layout: default
title: Схема контента сайта
nav_order: 1
parent: API Fastsite CMS
grand_parent: Руководство разработчика
---

# Схема контента сайта

Схема описывает структуру контента: типы материалов, их поля и дерево разделов. Сами материалы в неё не входят. Её читают перед тем, как писать контент программно, — по схеме видно настоящие названия полей, их типы и способы передачи значения.

Собирает её класс [\Cetera\SiteSchema](https://cetera.ru/cetera_cms/doc/api/Cetera/SiteSchema.html). Он читает данные теми же классами, которыми пользуется админка: `Cetera\ObjectDefinition`, `Cetera\ObjectField`, `Cetera\Section`. Поэтому схема совпадает с тем, что видит редактор, и меняется вместе с сайтом, а не хранится отдельным файлом.

## Эндпоинты

| Адрес | Что возвращает |
|---|---|
| `GET /api/structure` | схема целиком: типы материалов, их поля, дерево разделов |
| `GET /api/structure/types` | только типы материалов и их поля |
| `GET /api/structure/catalogs` | только дерево разделов |
| `GET /api/structure/download` | тот же JSON, что и `/api/structure`, файлом `site-schema.json` |

Все четыре — `GET`, ответ в `application/json` с кодировкой UTF-8. Контроллер — `Cetera\Api\StructureController`, маршрут задаёт `cms/fo.php` (`/api[/:controller][/:action][/:id]`).

## Ответ

```json
{
    "about": "Схема контента сайта: типы материалов, их поля и дерево разделов. Описывает структуру, а не сами материалы.",
    "generatedBy": "Cetera\\SiteSchema::get() или GET /api/structure",
    "howToRead": {
        "writable": "пишите только поля с writable=true. Остальные ядро заполняет само или не показывает в форме."
    },
    "site": {
        "cmsVersion": "3.81.3",
        "generated": "2026-12-02T06:22:25+00:00",
        "servers": [
            { "id": 1, "alias": "default", "name": "default", "default": true, "templateDir": "themes/default" }
        ]
    },
    "materialTypes": [
        {
            "id": 1,
            "alias": "materials",
            "table": "materials",
            "title": "Материалы",
            "class": "\\Cetera\\Material",
            "usedInCatalogs": [1],
            "fields": [
                {
                    "name": "name",
                    "title": "Заголовок",
                    "kind": "text",
                    "storage": "column",
                    "input": "string",
                    "visible": true,
                    "writable": true,
                    "system": true,
                    "editor": "editor_text_default",
                    "maxLength": 1024
                },
                {
                    "name": "autor",
                    "title": "Автор",
                    "kind": "link_user",
                    "storage": "column",
                    "input": "int: id пользователя",
                    "visible": true,
                    "writable": false,
                    "service": true,
                    "link": { "multiple": false, "column": "autor", "targetType": "users", "targetTypeId": 2 }
                }
            ]
        }
    ],
    "catalogs": [
        {
            "id": 1,
            "alias": "default",
            "url": "/",
            "level": 0,
            "materialType": "materials",
            "effectiveTemplate": "default.php",
            "server": true,
            "inheritsFields": true,
            "children": []
        }
    ]
}
```

Поля идут в том же порядке, что и в форме редактирования, — пустые значения из описания вырезаны, поэтому набор ключей у разных полей неодинаков.

## Отметки поля

| Ключ | Значение |
|---|---|
| `writable` | в это поле можно писать значение из запроса на сохранение |
| `visible` | поле показывают в форме редактирования (`shw=1`); скрытое поле ядро не сохраняет (`DynamicFieldsObject::saveDynamicFields()`) |
| `service` | поле ведёт ядро: `dat`, `dat_update`, `type`, `idcat`, `autor` |
| `adminOnly` | поле доступно только администратору, например весь тип `users` |
| `system` | поле создано ядром (`fixed=1`), переименовывать и удалять его нельзя |
| `required` | поле обязательно для заполнения в форме |
| `kind` | вид поля: `text`, `longtext`, `hugetext`, `integer`, `double`, `boolean`, `datetime`, `enum`, `file`, `link`, `linkset`, `linkset2`, `matset`, `tags`, `link_catalog`, `widgets` и другие |
| `input` | в каком виде передавать значение, например `int[]: id материалов` |
| `storage` | `column` — значение в колонке таблицы типа, `link_table` — связи в отдельной таблице |
| `maxLength` | длина для поля типа `text` |
| `options` | допустимые значения поля «Выбор» |
| `page` | вкладка формы, например `SEO` |
| `editor` | редактор поля из `cms/include/field_editors.php` — тем же виджетом его правят в админке |
| `default` | значение по умолчанию |
| `link` | куда ведёт ссылка: `column` или `linkTable`, `targetType`, `targetCatalog`, `multiple` |

## Узел дерева разделов

`catalogs` — дерево от корня: `id`, `alias`, `name`, `url`, `level`, `materialType` (alias типа материалов раздела), `template` и `effectiveTemplate` (шаблон, который будет использован с учётом родителя), `hidden`, `server` (корневой раздел сервера), `inheritsFields`, `children`.

Раздел-ссылка добавляет `linkOf` — `id` прототипа, ветку которого он показывает. Если раздел ссылается на своего предка, узел получает `recursive: true` и пустой `children`, чтобы дерево не зацикливалось. В `fieldOverrides` перечислены поля, видимость которых раздел задал сам, когда `inheritsFields` выключен.

## Чтение из PHP

```php
$schema = \Cetera\SiteSchema::get();                          // массив
file_put_contents('site-schema.json', \Cetera\SiteSchema::toJson());
```

Частичные срезы дают те же данные без сборки всей схемы:

```php
$site = new \Cetera\SiteSchema();
$types = $site->types();        // типы материалов и поля
$cats  = $site->catalogs();     // дерево разделов
```

## Доступ к эндпоинтам

Схема отдаётся без авторизации: `Cetera\Api\StructureController` перечислил свои действия в
`$publicActions`. Контента в выгрузке нет — только структура сайта: названия полей, типы материалов и
alias разделов. Если открытая структура нежелательна, уберите действия из `$publicActions` или
закройте `/api/structure*` на веб-сервере.

Остальные эндпоинты API (`/api/entity/...`, запись контента, старый `cms/api.php`) требуют токен —
он описан в следующем разделе, [Авторизация в REST API]({{site.baseurl}}/docs/developer-guide/api/authorization.html).
Токен выдаёт `POST /api/getToken` по логину и паролю пользователя back office из группы API, ключ
подписи задают настройкой `api_jwt_key` в `.prefs`.

Смежные разделы: [Поля материалов и редакторы полей]({{site.baseurl}}/docs/developer-guide/inside/fields.html), [Работа с материалами]({{site.baseurl}}/docs/developer-guide/inside/content.html), [Работа с разделами]({{site.baseurl}}/docs/developer-guide/inside/sections.html).

Все эндпоинты `/api` описаны машиночитаемо — см. [Описание API в формате OpenAPI]({{site.baseurl}}/docs/developer-guide/api/openapi.html).
