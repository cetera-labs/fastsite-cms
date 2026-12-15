# Аналог dev/dev.sh для Windows: те же команды dev-окружения, но напрямую через
# docker compose — Git Bash не нужен, достаточно Docker Desktop. Команды, переменные
# и подводные камни описаны в dev/README.md.
#
#   .\dev\dev.ps1 up
#   .\dev\dev.ps1 test --filter Http
#   .\dev\dev.ps1 e2e -g Меню
#   .\dev\dev.ps1 php -v
#
# Порты и версию PHP задают переменными сессии — дочерний docker их наследует:
#   $env:DEV_PHP_VERSION = '8.2-fpm'; .\dev\dev.ps1 reset
#
# Флаг -Wsl в начале строки прогоняет ту же команду через dev.sh внутри WSL. Нужен
# дистрибутив версии 2 с включённой интеграцией в Docker Desktop (WSL 1 Docker
# Desktop отклоняет сам, а docker.exe из Windows не видит пути /mnt/...):
#   .\dev\dev.ps1 -Wsl up
#
# Блока param здесь намеренно нет: PowerShell 5.1 выбрасывает из именованных
# аргументов короткие флаги вроде -v и -g, а через $args они уходят как есть.

$ErrorActionPreference = 'Continue'

# compose-файл лежит рядом со скриптом; проект в нём назван, поэтому имя не зависит
# от текущей папки и совпадает с тем, что даёт dev.sh
$ComposeFile = Join-Path $PSScriptRoot 'docker-compose.yml'

# репозиторий подмонтирован в сайт туда, где CMS стоит обычно
$CMS = 'vendor/cetera-labs/cetera-cms'

$argv = @($args)
$useWsl = $argv.Count -gt 0 -and $argv[0] -match '^(-|--)(?i)wsl$'
if ($useWsl) { $argv = @($argv | Select-Object -Skip 1) }

$Command = ''
$Rest = @()
if ($argv.Count -ge 1) { $Command = [string]$argv[0] }
if ($argv.Count -ge 2) { $Rest = @($argv | Select-Object -Skip 1) }

function Get-DevVar([string]$name, [string]$default) {
    $value = [Environment]::GetEnvironmentVariable($name)
    if ([string]::IsNullOrEmpty($value)) { return $default }
    return $value
}

# путь Windows в тот же путь внутри WSL: D:\projects\x -> /mnt/d/projects/x
function ConvertTo-WslPath([string]$path) {
    if ($path -notmatch '^[A-Za-z]:') { return $path }
    return '/mnt/' + $path[0].ToString().ToLower() + ($path.Substring(2) -replace '\\', '/')
}

# docker принимает аргументы отдельными строками: массив берётся через @(), иначе один
# аргумент остаётся строкой и расщепляется по символам, а несколько склеиваются в строку
function Invoke-Dc {
    param([Parameter(Mandatory = $true)][string[]]$ComposeArgs)
    $flat = @($ComposeArgs | ForEach-Object { [string]$_ })
    & docker compose -f $ComposeFile @flat
}

# команды внутри php-контейнера: от root и от www-data — тесты идут под тем же
# пользователем, что php-fpm, иначе у них разошёлся бы кэш Twig
function Invoke-Php {
    param([string[]]$CmdArgs)
    $args2 = @('exec', 'php')
    if ($CmdArgs) { $args2 += $CmdArgs }
    Invoke-Dc -ComposeArgs $args2
}

function Invoke-PhpWeb {
    param([string[]]$CmdArgs)
    $args2 = @('exec', '--user', 'www-data', 'php')
    if ($CmdArgs) { $args2 += $CmdArgs }
    Invoke-Dc -ComposeArgs $args2
}

function Show-Usage {
@'
Использование: .\dev\dev.ps1 [-Wsl] <команда> [аргументы]

  up       поднять окружение; при первом запуске собрать сайт и установить CMS
  down     остановить окружение (данные сохраняются)
  reset    удалить сайт и БД и поставить CMS заново
  build    пересобрать сайт: composer install, www/cms, css/global.css, js/vendor.js
  install  пройти мастер установки CMS, если она ещё не установлена
  test     тесты (PHPUnit), аргументы передаются phpunit: .\dev\dev.ps1 test --filter Http
  phpstan  статический анализ ядра; накопленные замечания — в phpstan-baseline.neon
  manifests сгенерировать манифесты CMS для ИИ-агентов в manifests/ (--all — в stdout)
  spec     собрать openapi.yaml из кода контроллеров и примеров dev/spec-examples
  spec-capture
           снять ответы живого сайта в dev/spec-examples — их проверяет ApiSpecTest
  e2e      проверки в браузере (Playwright), аргументы передаются playwright
  shots    служба снимков для MCP-инструмента screenshot (порт 3000 в docker-сети)
  bash     shell в php-контейнере (/var/www/site)
  mysql    консоль MySQL
  logs     логи контейнеров (docker compose logs -f)
  ps       состояние контейнеров
  php ...  выполнить php в контейнере, например: .\dev\dev.ps1 php -v

  -Wsl     команду выполняет dev.sh внутри WSL; нужен WSL 2 с интеграцией Docker
'@
}

# Результат команды — в $LASTEXITCODE, он же код выхода скрипта: функция ничего не
# возвращает, иначе вызов внутри exit (...) забрал бы вывод сборки себе
function Invoke-Up {
    Invoke-Dc -ComposeArgs @('up', '-d')
    if ($LASTEXITCODE) { return }
    # первый запуск: в томе site ещё нет зависимостей — собираем сайт
    Invoke-Php -CmdArgs @('test', '-f', '/var/www/site/vendor/autoload.php')
    if ($LASTEXITCODE) {
        Invoke-Php -CmdArgs @('sh', "$CMS/dev/bin/build.sh")
        if ($LASTEXITCODE) { return }
    }
    Invoke-Php -CmdArgs @('sh', "$CMS/dev/bin/install.sh")
    if ($LASTEXITCODE) { return }
    Write-Output ''
    $http = Get-DevVar 'DEV_HTTP_PORT' '8090'
    Write-Output "Сайт:    http://localhost:$http/"
    Write-Output "Админка: http://localhost:$http/cms/  (admin / admin)"
    Write-Output "Почта:   http://localhost:$(Get-DevVar 'DEV_MAIL_PORT' '10081')/"
}

function Invoke-DevMain {
    if ($useWsl) {
        # на WSL 1 (или без включённой интеграции) Linux-версии docker в дистрибутиве нет,
        # и dev.sh оттуда не запустить — подсказываем сразу, а не через молчаливый отказ
        & wsl -e docker version --format '{{.Server.Version}}' | Out-Null
        if ($LASTEXITCODE) {
            Write-Warning 'В этом дистрибутиве WSL нет работающего docker: нужен WSL 2 (wsl --set-version <distro> 2) и интеграция в Docker Desktop.'
            Write-Warning 'Без -Wsl команды идут через docker на Windows — результат тот же, окружение общее.'
            exit 1
        }
        # dev.sh сам найдёт каталог и вызовет docker уже внутри дистрибутива
        & wsl -e sh (ConvertTo-WslPath (Join-Path $PSScriptRoot 'dev.sh')) $Command @Rest
        exit $LASTEXITCODE
    }

    if ($Command -eq 'up') {
        Invoke-Up
        exit $LASTEXITCODE
    }

    switch ($Command) {
        'down'  { Invoke-Dc -ComposeArgs @('down') }
        'reset' {
            Invoke-Dc -ComposeArgs @('down', '-v')
            if (-not $LASTEXITCODE) {
                Invoke-Up
                exit $LASTEXITCODE
            }
        }
        'build'   { Invoke-Php -CmdArgs @('sh', "$CMS/dev/bin/build.sh") }
        'install' { Invoke-Php -CmdArgs @('sh', "$CMS/dev/bin/install.sh") }
        'test'    { Invoke-PhpWeb -CmdArgs (@('php', 'vendor/bin/phpunit', '-c', "$CMS/phpunit.xml.dist") + $Rest) }
        'phpstan' { Invoke-Php -CmdArgs (@('php', 'vendor/bin/phpstan', 'analyse', '-c', "$CMS/phpstan.neon.dist", '--memory-limit=1G') + $Rest) }
        'manifests'    { Invoke-Php -CmdArgs (@('php', "$CMS/dev/gen-manifests.php") + $Rest) }
        'spec'         { Invoke-Php -CmdArgs @('php', "$CMS/dev/gen-spec.php") }
        'spec-capture' { Invoke-Php -CmdArgs (@('php', "$CMS/dev/spec-capture.php") + $Rest) }
        'e2e' {
            # кавычки внутри аргумента PowerShell передаёт как есть, поэтому их экранируют
            # обратным слэшем — разбирает их sh уже внутри контейнера
            $script = 'npm ci --no-audit --no-fund --loglevel=error && npx playwright test \"$@\"'
            $args2 = @('run', '--rm', 'e2e', 'sh', '-c', $script, 'e2e')
            if ($Rest) { $args2 += $Rest }
            Invoke-Dc -ComposeArgs $args2
        }
        'shots' {
            # флаг --profile глобальный: после up его не принять, как и в dev.sh
            Invoke-Dc -ComposeArgs @('--profile', 'e2e', 'up', '-d', 'shots')
            if (-not $LASTEXITCODE) { Write-Output 'Служба снимков: http://shots:3000 (адрес внутри docker-сети)' }
        }
        'bash'  { Invoke-Php -CmdArgs @('bash') }
        'mysql' { Invoke-Dc -ComposeArgs @('exec', 'db', 'mysql', '-ucetera', '-pcetera', 'cetera') }
        'logs'  { $args2 = @('logs', '-f'); if ($Rest) { $args2 += $Rest }; Invoke-Dc -ComposeArgs $args2 }
        'ps'    { Invoke-Dc -ComposeArgs @('ps') }
        'php'   { Invoke-Php -CmdArgs (@('php') + $Rest) }
        default {
            Show-Usage
            if ($Command) { exit 1 } else { exit 0 }
        }
    }

    if ($null -ne $LASTEXITCODE) { exit $LASTEXITCODE }
    exit 0
}

# Консоль Windows по умолчанию в OEM-кодировке, и русский вывод контейнеров в ней
# искажается. Ставим UTF-8 на время команды и возвращаем кодировку обратно.
$savedEncoding = $null
try { $savedEncoding = [Console]::OutputEncoding } catch {}
try { [Console]::OutputEncoding = [System.Text.Encoding]::UTF8 } catch {}
try {
    Invoke-DevMain
} finally {
    if ($savedEncoding) { try { [Console]::OutputEncoding = $savedEncoding } catch {} }
}
