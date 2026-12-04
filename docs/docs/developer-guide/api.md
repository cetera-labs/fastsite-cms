---
layout: default
title: API Fastsite CMS
nav_order: 8
parent: Руководство разработчика
has_children: true
---

# API Fastsite CMS

Документация по API Fastsite CMS. Содержит набор готовых классов, методов и свойств для использования.

[API Fastsite CMS](https://cms.cetera.ru/doc/api/)

## HTTP-эндпоинты сайта

- [Схема контента сайта]({{site.baseurl}}/docs/developer-guide/api/site-schema.html) — типы материалов,
  их поля и дерево разделов через `GET /api/structure`.
- [Авторизация в REST API]({{site.baseurl}}/docs/developer-guide/api/authorization.html) — токен
  `POST /api/getToken`, группа API, права на разделы, лимит частоты запросов и старый `cms/api.php`.
- [Запись контента через REST API]({{site.baseurl}}/docs/developer-guide/api/content-write.html) — создание,
  правка, перемещение и публикация материалов и разделов, отчёт `dry_run` без записи.
- [Описание API в формате OpenAPI]({{site.baseurl}}/docs/developer-guide/api/openapi.html) — машиночитаемое
  описание всех эндпоинтов (`openapi.yaml`), которое сайт отдаёт по `GET /api/spec`.
- [MCP-сервер для ИИ-агентов]({{site.baseurl}}/docs/developer-guide/api/mcp.html) — адрес `POST /mcp`:
  инструменты схемы, разделов, материалов и виджетов поверх тех же контроллеров API.
- [Карта сайта llms.txt]({{site.baseurl}}/docs/developer-guide/api/llms-txt.html) — открытые адреса
  `/llms.txt` и `/llms-full.txt` с разделами, материалами и их текстами для языковых моделей.