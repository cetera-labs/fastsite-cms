# Новый back-office на Ext JS 7 (`back-office/`)

**Заморожен.** По плану в 4.0 обе админки заменит интерфейс на Vue 3, поэтому здесь только
исправления ошибок (`docs/docs/developer-guide/back-office.md`):

- новые экраны, поля и функции в `app/` не добавлять;
- плагины не получают интерфейс под Ext JS 7, признак `ext6_compat` у модулей не ставится;
- webpack, Sencha Cmd и прочие зависимости обновляются только ради устранения уязвимостей;
- `build/` пересобирается лишь при исправлении ошибок в `app/`.

Интерфейс повторяет старый из `cms/app/`: namespace тоже `Cetera`, компоненты часто дублируют
друг друга. Правка здесь обычно требует такой же правки в старом UI.

## Структура

- `app/desktop/src/` — classic-профиль, основная часть (133 файла): `catalog/`, `field/`, `widget/`,
  `panel/`, `grid/`, `window/`, `users/`, `theme/`, `util/`.
- `app/shared/src/` — `model/`, `store/`, `util/`, `view/`, общие для обоих профилей.
- `app/modern/src/` — modern-профиль, почти пустой: только `Application.js`.
- `webpack.config.js`, `app.json` (профили `desktop` и `modern`), `ext-webpack-plugin-webpack5/`,
  `app/*/overrides/` и `app/*/sass/` — переопределения ExtJS и темы.

## Сборка

```sh
npm run dev:desktop     # dev-сервер
npm run build:desktop   # прод-сборка в build/cms/ui и build/ui.html
```

Сайт берёт результат симлинками `www/cms/ui` и `www/cms/ui.html` (`dev/bin/build.sh`), точка входа
— `/cms/ui.html`. В dev-окружении пересборка сайта после этого не нужна.

Подводные камни сборки:

- `.npmrc` задаёт `legacy-peer-deps=true`: без него npm 7+ ставит внутрь `@sencha/ext-webpack-plugin`
  лишний webpack 4 (peer от старого `html-webpack-plugin`).
- `overrides` в `package.json` держат транзитивные пакеты сборки (cross-spawn, shell-quote,
  follow-redirects, launch-editor, fast-uri, brace-expansion, http-proxy-middleware, terser) на
  исправленных версиях — ими закрыты алерты Dependabot. Обновлять лок без перестановки
  `node_modules` так: `npm install --package-lock-only --@sencha:registry=https://sencha.myget.org/F/gpl/npm/`.
  Без флага npm падает с `ETARGET` — `@sencha/*` лежат только в GPL-фиде Sencha.
- Пакеты `@sencha/*` берутся из публичного GPL-фида `sencha.myget.org`, он прописан в lock-файле.
- Postinstall `@sencha/cmd` на Node 20+ молча не срабатывает (spawn `npm.cmd` без shell), и сборка
  падает с `sencha.exe ENOENT`. Поставить вручную: в `node_modules/@sencha/cmd` выполнить
  `npm install --no-save @sencha/cmd-windows-64-jre@7.0.0 --@sencha:registry=https://sencha.myget.org/F/gpl/npm/`,
  затем `node -e "require('@sencha/cmd-windows-64-jre/install.js')(process.cwd())"`.
- Sencha Cmd 7.0 виснет на «Processing Build Descriptor», потому что не может дочитать каталог
  `cdn.sencha.com`. Нужные пакеты лежат локально, удалённые репозитории можно снять:
  `node_modules/@sencha/cmd/dist/sencha repo remove -n sencha` (и `-n sencha-beta`).
- Прод-сборка перезаписывает исходные `index.html` (шаблон HtmlWebpackPlugin) и `main.js`, а
  `rimraf build` затирает коммитнутый `build/` — побочные изменения не коммитить,
  `git checkout -- index.html main.js`.

Проверки: e2e новый интерфейс не покрывает, smoke его не видит. После правки — ручной просмотр
`/cms/ui.html` в dev-окружении.
