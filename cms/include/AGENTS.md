# Скрипты back-office API (`cms/include/`)

Плоские PHP-скрипты без классов: классы — в `classes/Cetera/`. Каждый файл сам собирает
окружение и печатает ответ; роутинга нет, URL совпадает с именем файла
(`/cms/include/data_users.php`).

## Дежурные файлы

- `common.php` — автозагрузка, константы, `Application::getInstance()`.
- `constants.php` — все константы ядра: группы `GROUP_*`, права `PERM_CAT_*`, типы полей
  `FIELD_*` и `PSEUDO_FIELD_*`, события `EVENT_*`, разделы меню `MENU_*`. Их дублируют
  `manifests/*.json` — после правки манифесты пересобрать.
- `common_bo.php` — bootstrap админки: `connectDb()`, `initSession()`, `initBo()`,
  `field_editors.php`, `initPlugins()`, `ping()`, и проверка `allowBackOffice()`: обычный запрос
  редиректит на `login.php`, AJAX бросает `Exception\Auth`. После него доступны `$application`,
  `$user`, `$translator`.
- `config.php` — отвечает не PHP, а JavaScript: собирает объект `Config` (пользователь, модули и
  меню, список виджетов, типы полей, редакторы, `extLoaderPath` тем и плагинов).
- `path_detect.php`, `field_editors.php`, `welcome_new.php`, `image.php`, `plugin_call.php`
  (отдаёт файлы плагинов и тем), `ck_file_browser.php` / `ck_file_uploader.php` (файлы для редактора).
- `welcome_new.php` — вкладка «Добро пожаловать»: панель грузит её как HTML со `scripts: true`, поэтому
  кнопки вкладка строит сама через `Ext.Button` и `Ext.Ajax`. Раньше на ней было поле ввода ИИ-ассистента;
  теперь ассистент живёт в правом сайдбаре админки (`cms/app/ai/Panel.js`, регион east у `Cetera.Viewport`),
  а вкладка показывает только сведения о системе и кнопки настройки темы.

## data_* и action_*

- `data_*.php` (34 файла) — чтение для ExtJS-сторов: `json_encode(['success' => true, 'rows' => ...])`.
- `action_*.php` (20 файлов) — изменения: ответ `['success' => true]`.
- Начало одинаковое: `namespace Cetera;` и `include('common_bo.php');`, затем проверка прав
  (`$user->allowAdmin()`, `$user->allowCat(PERM_CAT_*, $id)`) и `throw new Exception\CMS(Exception\CMS::NO_RIGHTS)`,
  если доступа нет. Заголовки `Content-Type` ставит сам файл.
- Ошибки не печатают текст напрямую: `Exception\CMS` для общей, `Exception\Form` для ошибки поля.
  `Application::exception_handler()` превращает их в AJAX-ответ
  `{success:false, message, ext_message, rows:false}`, а `Exception\Form` — в `{success:false, errors:{field:message}}`.
- Параметры приходят в `$_REQUEST` без фильтрации: число приводить `(int)`, строку в SQL передавать
  только плейсхолдерами через `fetchAll($sql, $params)`.

## Проверка

`sh dev/dev.sh test --filter 'PhpSyntax|Http'` — `HttpTest` под сессией администратора просит 17
адресов `data_*.php` с теми параметрами, которые шлёт интерфейс, и ждёт JSON без PHP-ошибок.
Новому скрипту API имеет смысл добавить проверку туда же.
