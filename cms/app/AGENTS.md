# Старый back-office на ExtJS 4 (`cms/app/`)

Рабочий интерфейс админки: `cms/index.php` грузит `js/vendor.js` (ExtJS 4 из пакета
`cetera-labs/library`) и `js/app.js`, то есть этот каталог. Шага сборки у JS нет — файл
подгружается по требованию `Ext.Loader`, правка видна сразу.

Имя класса совпадает с путём: `Cetera.catalog.Tree` → `catalog/Tree.js`, `Cetera.field.*` → `field/*.js`.

## Что где

- `../app.js` — `Ext.application({name:'Cetera'})`: вход, открытие модулей вкладками, сборка ссылки
  `#catalog:...$modules:...$active:...` (`buildBoLink()`, `openBoLink()`).
- `main/` — дерево разделов и шапка; `panel/`, `grid/`, `window/`, `view/` — панели, таблицы, окна.
- `model/` — модели сторов, `catalog/`, `users/`, `theme/`, `plugin/`, `eventlog/`, `fileselect/` —
  экраны модулей.
- `field/` (29 файлов) — редакторы полей по типам `FIELD_*` и `PSEUDO_FIELD_*`; список типов
  приходит из PHP в `Config.fieldEditors`.
- `widget/` — редакторы виджетов. Класс редактора берётся из реестра виджетов: `config.ui`,
  иначе `Cetera.widget.<Имя>` (`widget/Panel.js`). Параметры виджетов — в `manifests/widgets.json`.
- `fo/` — встраивание админки во фронт-офис (`Application::showAdminPanel()` и `cms/admin-panel.js`).
- `ux/` — самописные расширения ExtJS.
- `ai/` — ИИ-ассистент в правом сайдбаре: `Cetera.ai.Panel` (регион east у `Cetera.Viewport`),
  вход — `cms/include/action_ai.php`, включают настройкой `ai_assistant`.

## Данные и текст

- Читает из `cms/include/data_*.php`, пишет в `action_*.php`; формат ответов описан в `cms/include/AGENTS.md`.
- Конфигурация — объект `Config` из `/cms/config.php`: пользователь, модули, меню, виджеты, типы
  полей, `extLoaderPath`. Через `extLoaderPath` подключаются классы интерфейса плагинов и тем:
  `Plugin.<имя>` → `/plugins/<имя>/ext`, `Theme.<имя>` → `/themes/<имя>/ext`.
- Локаль грузится в рантайме: `Config.setLocale()` ставит `/cms/lang/ext-lang-<locale>.js` и
  `/cms/lang/data.php`; строки — `Config.Lang.key` и `_('key')`, оригинал на русском.
- CSS каждого компонента лежит рядом с ним: `dev/bin/build.sh` склеивает все `cms/app/**/*.css` в
  `www/cms/css/global.css`. После правки CSS нужен `sh dev/dev.sh build`.

## Правила

- Это основной интерфейс сайтов до 4.0: здесь исправляют ошибки. Крупные новые экраны лучше не
  начинать — их переписывать под Vue 3 (`docs/docs/developer-guide/back-office.md`).
- Компоненты часто продублированы в `back-office/app/desktop/src/` (Ext JS 7): перед правкой
  проверить, нужен ли тот же файл там. Новый back-office заморожен.
- Проверка: `sh dev/dev.sh e2e` (вход и разделы навигации), серверная часть —
  `sh dev/dev.sh test --filter Http`.
