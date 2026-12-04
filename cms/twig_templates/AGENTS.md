# Шаблоны Twig ядра (`cms/twig_templates/`)

Эталонная вёрстка виджетов и страниц. Тема переопределяет её своими файлами. Правка здесь
действует на всех сайтах сразу: если изменение нужно одной теме, делать его в теме.

- `widgets/<имя>/<шаблон>.twig` — вёрстка виджетов. Каталог назван именем виджета в нижнем
  регистре: `list`, `list.sections`, `section.info`, `user.profile.edit`. У виджетов `Html` и
  `File` шаблонов нет.
- `widgets/_common/` — `page404.twig`, `ajax-paginator.twig`.
- `pages/` — `layout.twig` и `page_visual_constructor.twig`: этот каталог подключён вторым
  путём загрузчика, если в теме своих файлов нет.

## Как шаблон находится

`Widget\Templateable::_getHtml()` собирает имя `@widget/<имя виджета>/<template>.twig`, где
`template` — параметр виджета (по умолчанию `default.twig`). Для `default.twig` резервный путь —
`@widget_distrib/<имя>/default.twig`. Пространства задаёт `Application::getTwig()`:

- `@widget` — `<тема>/widgets`, затем пути виджетов плагинов, затем `cms/twig_templates/widgets`;
- `@widget_distrib` — плагины и каталог ядра, без темы.

Переменной `default` `_getHtml()` передаёт базовый шаблон: для `default.twig` — файл из
`@widget_distrib`, для варианта верстки — из `@widget`, то есть файл темы. Поэтому вариант верстки
пишет `{% extends default %}`, а тема переопределяет `default.twig` полной разметкой: `extends`
в файле темы вернулся бы в него же и дошёл бы до исчерпания памяти.

Список шаблонов для редактора вида даёт `Templateable::getTemplates()`: файлы ядра и плагинов идут
с `writable: false`, файлы темы — с `true`.

## Что доступно в шаблоне

- `widget` — экземпляр вида: `widget.getParam('css_class')`, `widget.getUniqueId()`,
  `widget.catalog`, `widget.widgetTitle`.
- Глобальные переменные: `application`, `t` (переводчик), `s` (`$_SERVER`), `layout`.
- Фильтры и функции ядра: `_()`, `phone`, `encode_image`, `encode`, `truncate`; тег
  `{% widget 'Name' with {...} %}` (`Cetera\Twig\TokenParser\Widget`).
- Разметка для админки во фронт-офисе: обёртка `x-cetera-widget` с `data-class` и `data-id`,
  блоки `{% block html %}` для переопределения темой.

## Правила

- `strict_variables` включён: опечатка в имени переменной роняет страницу, а не молча пустит блок.
- Тексты — через `{{ _('...') }}`, оригинал на русском.
- Проверка: `sh dev/dev.sh test --filter Twig` — `TwigTemplatesTest` компилирует все шаблоны ядра
  с тегами и фильтрами CMS. Какие шаблоны есть у виджета и какие параметры он читает — в
  `manifests/widgets.json`.
- Базовый шаблон с вариантом верстки и его переопределение в теме — `examples/`, проверяет
  `tests/Smoke/ExamplesTest.php`.
- Микроразметка `schema.org`: `widgets/material/default.twig` и `widgets/material/card.twig` несут
  `Article` (`headline`, `datePublished`, `image`, `articleBody`), `widgets/breadcrumbs/default.twig` —
  `BreadcrumbList` с `position`. Атрибуты и `<meta>` ставят к уже существующим тегам и классам: на них
  рассчитан CSS тем, переставлять их нельзя. Тема, переопределившая шаблон виджета, кладёт разметку
  сама. Разметку проверяет `tests/Smoke/LlmsTest.php`, JSON-LD всей страницы — в теме (`docs/docs/developer-guide/api/llms-txt.md`).
