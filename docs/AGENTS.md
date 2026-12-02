# Документация (`docs/`)

Руководство на русском, статический сайт на Jekyll. Публикуется GitHub Pages из этого
каталога: https://cetera-labs.github.io/fastsite-cms/. Префикс адреса задаёт `baseurl` в
`docs/_config.yml`. Тема `pmarsceill/just-the-docs` подключается как `remote_theme`, локальной
сборки не требуется: Pages пересобирает сайт на каждый push.

## Структура

Пути ниже — от корня репозитория.

- `index.md` в корне `docs/` — титульная страница со списком руководств (`permalink: /`),
  там же `api.md` — ссылка на справочник API на cms.cetera.ru.
- `docs/docs/user-guide/` — владельцу сайта: вход, типы материалов, разделы, работа с контентом.
- `docs/docs/developer-guide/` — разработчику: `start.md`, `fast-start/`, `inside/` (как устроена CMS),
  `widgets/`, `plugins/`, `themes.md`, `back-office.md` (статус двух интерфейсов — отсюда и правило
  заморозки Ext JS 7).
- `docs/docs/fastsite-cms-admin-guide.md` и `docs/docs/platform.md` — установка на свой сервер и
  требования к платформе.
- `images/` — картинки руководств, 86 файлов; адресуются как `{{site.baseurl}}/images/<файл>`.

## Правила

- Каждая страница начинается с front matter: `layout: default`, `title`, `nav_order`, `parent`.
  Порядок в меню задают `nav_order` и `parent` — для новой страницы их нужно подобрать, иначе она
  повиснет вне навигации.
- Внутренние ссылки и картинки — только через `{{site.baseurl}}`: `[Темы]({{site.baseurl}}/docs/developer-guide/themes.html)`,
  `![Пример]({{site.baseurl}}/images/primer-1.png)`. Относительные пути без `baseurl` на Pages
  не работают.
- Термины — как в коде: виджет, плагин (модуль), тема (редакция), тип материалов, раздел и
  каталог (`Cetera\Section` / `Cetera\Catalog`). Русское описание, имена классов и опций — в оригинале.
- Правка поведения ядра требует правки руководства: константы прав и настроек, реестр виджетов,
  команды запуска. Справочник по коду генерируется — `manifests/`, его руками не редактируют.
- В `docs/README.md` остался шаблонный текст темы just-the-docs — это не руководство.
