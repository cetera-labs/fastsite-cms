/**
 * Служба снимков для MCP-инструмента screenshot (CCTM-1633).
 *
 * Открывает страницу сайта headless-браузером и отдаёт PNG. Браузер в PHP был бы
 * лишней зависимостью ядра, поэтому снимок просит отдельный контейнер `shots`
 * (dev/dev.sh shots) с тем же образом Playwright, что и проверки e2e.
 *
 * Запрос: GET /?url=http://nginx/news/&width=1280&height=800&full=1
 * Ответ:  image/png; ошибочный запрос - JSON с текстом причины.
 *
 * Переменные окружения: PORT (3000), ALLOW_HOSTS (список хостов через запятую;
 * пусто - принимать любой http/https-адрес), SHOT_TIMEOUT (мс на открытие страницы).
 */
import http from 'node:http';
import { chromium } from '@playwright/test';

const port = Number(process.env.PORT || 3000);
const timeout = Number(process.env.SHOT_TIMEOUT || 30000);
const allowedHosts = (process.env.ALLOW_HOSTS || '')
    .split(',')
    .map((host) => host.trim().toLowerCase())
    .filter((host) => host !== '');

let browser = null;

/** Браузер держат открытым: запуск chromium стоит секунды, а снимков много. */
async function getBrowser() {
    if (browser && browser.isConnected()) {
        return browser;
    }

    if (browser) {
        await browser.close().catch(() => {});
    }

    browser = await chromium.launch({ args: ['--no-sandbox'] });
    return browser;
}

/** Разрешён ли хост: служба не должна становиться открытым прокси. */
function allowed(target) {
    if (!target || (target.protocol !== 'http:' && target.protocol !== 'https:')) {
        return false;
    }

    return allowedHosts.length === 0 || allowedHosts.includes(target.hostname.toLowerCase());
}

/**
 * Снимок страницы.
 *
 * Страница, которая не успела открыться, всё равно интересна: снимок делают,
 * чтобы увидеть, на чём сайт остановился.
 */
async function shoot(params) {
    const target = params.get('url');
    let address = null;

    try {
        address = target ? new URL(target) : null;
    }
    catch (e) {
        address = null;
    }

    if (!allowed(address)) {
        return { status: 400, body: { error: 'Нужен параметр url с адресом http или https' } };
    }

    const width = Math.min(Math.max(Number(params.get('width')) || 1280, 320), 4096);
    const height = Math.min(Math.max(Number(params.get('height')) || 800, 320), 4096);
    const full = params.get('full') === '1' || params.get('full') === 'true';

    const context = await (await getBrowser()).newContext({
        viewport: { width, height },
        locale: 'ru-RU',
    });

    try {
        const page = await context.newPage();

        try {
            await page.goto(target, { waitUntil: 'load', timeout });
        }
        catch (e) {
            console.warn('страница открылась с ошибкой:', e.message);
        }

        const png = await page.screenshot({ fullPage: full, type: 'png' });

        return { status: 200, png };
    }
    finally {
        await context.close().catch(() => {});
    }
}

const server = http.createServer(async (request, response) => {
    const url = new URL(request.url, `http://${request.headers.host || 'localhost'}`);

    if (url.pathname === '/health') {
        response.writeHead(200, { 'content-type': 'text/plain; charset=utf-8' });
        response.end('ok');
        return;
    }

    if (url.pathname !== '/' || request.method !== 'GET') {
        response.writeHead(404, { 'content-type': 'application/json; charset=utf-8' });
        response.end(JSON.stringify({ error: 'известны только / и /health' }));
        return;
    }

    try {
        const answer = await shoot(url.searchParams);

        if (answer.png) {
            response.writeHead(200, {
                'content-type': 'image/png',
                'content-length': answer.png.length,
                'cache-control': 'no-store',
            });
            response.end(answer.png);
            return;
        }

        response.writeHead(answer.status, { 'content-type': 'application/json; charset=utf-8' });
        response.end(JSON.stringify(answer.body));
    }
    catch (e) {
        console.error('снимок не получился:', e);
        response.writeHead(500, { 'content-type': 'application/json; charset=utf-8' });
        response.end(JSON.stringify({ error: e.message }));
    }
});

server.listen(port, () => {
    console.log(`служба снимков слушает :${port}, хосты: ${allowedHosts.length ? allowedHosts.join(', ') : 'любые'}`);
});

for (const signal of ['SIGINT', 'SIGTERM']) {
    process.on(signal, async () => {
        await browser?.close().catch(() => {});
        server.close(() => process.exit(0));
    });
}
