<?php
/**
 * Готовит dev-сайт к запросам через REST API (CCTM-1630), к MCP-серверу (CCTM-1633) и к
 * ИИ-ассистенту админки (CCTM-1636): кладёт в .prefs ключ подписи токенов, включает
 * инструменты разработки MCP и ассистента, заводит учётку агента с группой доступа к API.
 *
 * Запускается внутри php-контейнера из dev/bin/install.sh; повторно можно так:
 *
 *   sh dev/dev.sh php vendor/cetera-labs/cetera-cms/dev/bin/api-user.php
 *
 * Логины и ключ здесь dev-значения: боевой сайт задаёт их сам и держит в секрете.
 */

namespace Cetera;

$www   = getenv('DEV_SITE_ROOT') ?: '/var/www/site/www';
$login = getenv('DEV_AGENT_LOGIN') ?: 'agent';
$pass  = getenv('DEV_AGENT_PASSWORD') ?: 'agent';

if (!file_exists($www.'/cms/include/common.php')) {
    fwrite(STDERR, "Не найдена CMS в {$www}\n");
    exit(1);
}

$_SERVER['DOCUMENT_ROOT'] = $www;
$_SERVER['HTTP_HOST']     = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REMOTE_ADDR']   = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

require_once $www.'/cms/include/common.php';

$application = Application::getInstance();
$application->connectDb();

// без ключа подписи API не проверяет ни один токен
if (!$application->getVar('api_jwt_key')) {
    $application->setVar('api_jwt_key', bin2hex(random_bytes(32)));
    echo "api_jwt_key записан в .prefs\n";
}

// инструменты разработки MCP включают только на dev-сайте: они отдают разметку
// страниц, снимки и демо-контент
if (!$application->getVar('mcp_dev_tools')) {
    $application->setVar('mcp_dev_tools', 1);
    echo "mcp_dev_tools включён на dev-сайте\n";
}

// служба снимков для tools/screenshot: dev/dev.sh shots
if (!$application->getVar('mcp_shots_url')) {
    $application->setVar('mcp_shots_url', 'http://shots:3000');
    echo "mcp_shots_url записан в .prefs\n";
}

// на dev-сайте ассистента включают, чтобы проверять вход action_ai.php руками;
// боевой сайт решает сам, а без настройки вход отвечает, что ассистент выключен
if (!$application->getVar('ai_assistant')) {
    $application->setVar('ai_assistant', 1);
    echo "ai_assistant включён на dev-сайте\n";
}

// агент — обычный пользователь back office, но с отдельной группой доступа к API
$user = User::getByLogin($login) ?: User::create();

$user->setFields([
    'login'    => $login,
    'name'     => 'AI agent',
    'email'    => $login.'@localhost',
    'describ'  => 'Учётка для запросов к REST API (dev-окружение)',
    'disabled' => 0,
]);
$user->setPassword($pass);

$groups = $user->getGroups();
foreach ([GROUP_BACKOFFICE, GROUP_CONTENT, GROUP_API] as $group) {
    if (!in_array($group, $groups)) {
        $user->addGroup($group);
    }
}

$user->save();

echo "Пользователь API: {$login} / {$pass} (id {$user->id}, группы ".implode(',', $user->getGroups()).")\n";
