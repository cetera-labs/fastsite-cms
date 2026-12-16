<?php
namespace Cetera\Tests\Smoke;

use Cetera\Application;
use Cetera\Tests\Support\Cms;
use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

/**
 * Запись через REST API (CCTM-1631): разделы и материалы создают, правят, перемещают,
 * публикуют и удаляют штатными классами CMS.
 *
 * Проверка держит то, что нужно ИИ-агенту: в ответе адрес на сайте и ссылка предпросмотра,
 * отчёт без записи dry_run, проверка значений по схеме типа с русскими сообщениями вместо
 * падения, отметка запроса в журнале аудита. Тест удаляет всё, что создал, - dev-сайт
 * остаётся в том же виде, в каком был до прогона.
 */
final class ApiWriteTest extends TestCase
{
    /** Токен пользователя agent из группы API */
    private static ?string $agentToken = null;

    /** Разделы, созданные тестом. Удаляет tearDown, материалы в них уходят вместе с разделом */
    private array $created = [];

    private function client(): Client
    {
        return new Client([
            'base_uri' => Cms::url(),
            'http_errors' => false,
            'allow_redirects' => false,
            'timeout' => 30,
        ]);
    }

    private function agentToken(): string
    {
        if (self::$agentToken === null) {
            $response = $this->client()->post('/api/getToken', [
                'json' => [
                    'login'    => getenv('DEV_API_LOGIN') ?: 'agent',
                    'password' => getenv('DEV_API_PASSWORD') ?: 'agent',
                ],
            ]);
            $data = json_decode((string)$response->getBody(), true);

            $this->assertSame(200, $response->getStatusCode(), 'Пользователь agent не получил токен: ' . json_encode($data));
            self::$agentToken = $data['data']['token'];
        }

        return self::$agentToken;
    }

    /**
     * Запрос к API под токеном агента.
     *
     * @return array{0:int,1:?array,2:string} код ответа, тело и его текст
     */
    private function call(string $method, string $url, ?array $body = null): array
    {
        $options = ['headers' => ['Authorization' => 'Bearer ' . $this->agentToken()]];
        if ($body !== null) {
            $options['json'] = $body;
        }

        $response = $this->client()->request($method, $url, $options);
        $text = (string)$response->getBody();
        $data = json_decode($text, true);

        return [$response->getStatusCode(), is_array($data) ? $data : null, $text];
    }

    private function post(string $url, array $body): array
    {
        return $this->call('POST', $url, $body);
    }

    private function get(string $url): array
    {
        return $this->call('GET', $url);
    }

    /** Alias, которого нет на сайте: тест не цепляет разделы прошлого запуска */
    private function alias(string $prefix = 'api'): string
    {
        return $prefix . '-' . substr(md5(uniqid('', true)), 0, 8);
    }

    /** Сервер сайта: под корнем сайта разделы не создают */
    private function server(): int
    {
        static $id = null;

        if ($id === null) {
            [$code, $data, $text] = $this->get('/api/catalog');

            $this->assertSame(200, $code, $text);
            $this->assertNotEmpty($data['data'], 'На dev-сайте нет серверов: разделам негде стоять');

            $id = (int)$data['data'][0]['id'];
        }

        return $id;
    }

    /** Создаёт раздел и записывает его в удаление */
    private function newSection(array $overrides = []): array
    {
        $alias = $this->alias();

        [$code, $data, $text] = $this->post('/api/catalog/create', array_merge([
            'parent' => $this->server(),
            'name'   => 'Раздел ' . $alias,
            'alias'  => $alias,
            'typ'    => 'materials',
        ], $overrides));

        $this->assertSame(200, $code, $text);
        $this->assertNotEmpty($data['data']['id'], $text);

        $this->created[] = (int)$data['data']['id'];

        return $data['data'];
    }

    /** Создаёт опубликованный материал в разделе */
    private function newMaterial(int $catalog, array $overrides = []): array
    {
        [$code, $data, $text] = $this->post('/api/material/create', array_merge([
            'catalog' => $catalog,
            'name'    => 'Материал ' . $this->alias('мат'),
            'alias'   => $this->alias('mat'),
            'text'    => 'Текст материала',
        ], $overrides));

        $this->assertSame(200, $code, $text);
        $this->assertNotEmpty($data['data']['id'], $text);
        // даты ядро ставит запросом NOW(): ответ обязан их показывать, а не молчать
        $this->assertNotEmpty($data['data']['dat'], 'Созданный материал отвечает без даты создания');

        return $data['data'];
    }

    private function countRows(string $table): int
    {
        return (int)Cms::app()->getConn()->fetchOne('SELECT COUNT(*) FROM ' . $table);
    }

    protected function tearDown(): void
    {
        // подраздел удаляют раньше родителя: у родителя в поддереве оказался бы чужой узел
        foreach (array_reverse($this->created) as $id) {
            $this->post('/api/catalog/delete', ['id' => $id]);
        }
        $this->created = [];

        parent::tearDown();
    }

    public function testCreatedSectionAnswersWithPlaceOnSite(): void
    {
        $data = $this->newSection();

        $this->assertSame('/' . $data['alias'] . '/', $data['url'], 'В ответе нет адреса раздела на сайте');
        $this->assertStringStartsWith('http', $data['full_url']);
        $this->assertStringContainsString($data['url'], $data['full_url']);
        $this->assertNotEmpty($data['preview_url'], 'Нет ссылки предпросмотра - раздел до публикации не открыть');
        $this->assertSame($this->server(), (int)$data['parent']['id']);
        $this->assertSame('materials', $data['material_type']);
        $this->assertFalse((bool)$data['is_server'], 'Созданный раздел стал сервером сайта');

        [$code, $list] = $this->get('/api/catalog?parent=' . $this->server());

        $this->assertSame(200, $code);
        $this->assertContains((int)$data['id'], array_column($list['data'], 'id'), 'Раздел не появился в списке сервера');
    }

    /**
     * dry_run показывает изменение и не трогает таблицы - на этом держится работа агента
     * «сначала спроси, потом пиши».
     */
    public function testDryRunWritesNothing(): void
    {
        $created = $this->newSection();
        $before = $this->countRows('dir_data');

        [$code, $data, $text] = $this->post('/api/catalog/create', [
            'parent'  => $this->server(),
            'name'    => 'Раздел без записи',
            'alias'   => $this->alias(),
            'typ'     => 'materials',
            'dry_run' => 1,
        ]);

        $this->assertSame(200, $code, $text);
        $this->assertTrue($data['dry_run'], $text);
        $this->assertSame('Раздел без записи', $data['will_create']['name']);
        $this->assertStringContainsString('предпросмотр', $data['message']);
        $this->assertSame($before, $this->countRows('dir_data'), 'dry_run создания добавил строку в dir_data');

        [$code, $data, $text] = $this->post('/api/catalog/update', [
            'id'      => $created['id'],
            'name'    => 'Название из отчёта',
            'hidden'  => 1,
            'dry_run' => 1,
        ]);

        $this->assertSame(200, $code, $text);
        $changes = array_column($data['changes'], null, 'field');
        $this->assertArrayHasKey('name', $changes, $text);
        $this->assertSame($created['name'], $changes['name']['from']);
        $this->assertSame('Название из отчёта', $changes['name']['to']);

        [$code, $read] = $this->get('/api/catalog/get?id=' . $created['id']);
        $this->assertSame(200, $code);
        $this->assertSame($created['name'], $read['data']['name'], 'dry_run правки всё-таки записал название');
        $this->assertFalse($read['data']['hidden'], 'dry_run правки скрыл раздел');
        $this->assertSame($before, $this->countRows('dir_data'));

        [$code, $data, $text] = $this->post('/api/catalog/delete', ['id' => $created['id'], 'dry_run' => 1]);

        $this->assertSame(200, $code, $text);
        $this->assertCount(1, $data['will_delete'], $text);
        $this->assertSame((int)$created['id'], (int)$data['will_delete'][0]['id']);
        $this->assertSame($before, $this->countRows('dir_data'), 'dry_run удаления тронул dir_data');
    }

    public function testUpdateSectionWritesValuesAndAnswersWithThem(): void
    {
        $created = $this->newSection();

        [$code, $data, $text] = $this->post('/api/catalog/update', [
            'id'         => $created['id'],
            'name'       => 'Переименованный раздел',
            'meta_title' => 'Мета описание раздела',
        ]);

        $this->assertSame(200, $code, $text);
        $this->assertSame('Раздел изменён', $data['message'], $text);
        $this->assertSame('Переименованный раздел', $data['data']['name']);
        $this->assertSame('Мета описание раздела', $data['data']['fields']['meta_title']);

        // ответ пишет то, что лежит в таблице, а не то, что осталось в объекте Section
        [$code, $read] = $this->get('/api/catalog/get?id=' . $created['id']);
        $this->assertSame('Переименованный раздел', $read['data']['name']);
        $this->assertSame('Мета описание раздела', $read['data']['fields']['meta_title']);
        $this->assertSame($created['alias'], $read['data']['alias'], 'Правка названия задела alias');
    }

    /**
     * Присланные значения уже стоят в разделе: ответ должен сказать «не изменился»,
     * а не «изменён» - иначе агент не поймёт, повторять ли запрос.
     */
    public function testUpdateWithCurrentValuesSaysNothingChanged(): void
    {
        $created = $this->newSection();

        [$code, $data, $text] = $this->post('/api/catalog/update', ['id' => $created['id'], 'name' => $created['name']]);

        $this->assertSame(200, $code, $text);
        $this->assertStringContainsString('не изменился', $data['message'], $text);

        [$code, $data, $text] = $this->post('/api/catalog/update', [
            'id' => $created['id'], 'name' => $created['name'], 'dry_run' => 1,
        ]);

        $this->assertSame(200, $code, $text);
        $this->assertStringContainsString('не изменится', $data['message'], $text);
    }

    public function testHiddenSectionLeavesTheVisibleList(): void
    {
        $created = $this->newSection();

        [$code, $data, $text] = $this->post('/api/catalog/update', ['id' => $created['id'], 'hidden' => 1]);

        $this->assertSame(200, $code, $text);
        $this->assertTrue($data['data']['hidden'], $text);

        [$code, $visible] = $this->get('/api/catalog?parent=' . $this->server() . '&hidden=0');
        $this->assertSame(200, $code);
        $this->assertNotContains((int)$created['id'], array_column($visible['data'], 'id'), 'Скрытый раздел остался в видимом списке');

        [$code, $hidden] = $this->get('/api/catalog?parent=' . $this->server() . '&hidden=1');
        $this->assertSame(200, $code);
        $this->assertContains((int)$created['id'], array_column($hidden['data'], 'id'), 'Скрытый раздел не пришёл в списке hidden=1');

        [$code, $data] = $this->post('/api/catalog/update', ['id' => $created['id'], 'hidden' => 0]);
        $this->assertSame(200, $code, $text);
        $this->assertFalse($data['data']['hidden']);
    }

    public function testOrderChangesPlaceAmongNeighbours(): void
    {
        $first = $this->newSection();
        $second = $this->newSection();
        $parent = $first['parent']['id'];

        [$code, $data, $text] = $this->post('/api/catalog/order', ['id' => $second['id'], 'direction' => 'up']);

        $this->assertSame(200, $code, $text);
        $this->assertSame('Раздел передвинут вверх', $data['message'], $text);

        $tags = array_column($data['data']['neighbours'], 'tag', 'id');
        $this->assertArrayHasKey((int)$first['id'], $tags, 'В отчёте нет соседа: ' . $text);
        $this->assertLessThan((int)$tags[$first['id']], (int)$tags[$second['id']], 'Движение вверх не сделало раздел раньше соседа');

        $order = array_column($this->get('/api/catalog?parent=' . $parent)[1]['data'], 'id');
        $this->assertLessThan(array_search((int)$first['id'], array_map('intval', $order)), array_search((int)$second['id'], array_map('intval', $order)), 'В списке раздела передвинутый идёт не раньше');

        // возвращают как было
        [$code, $data, $text] = $this->post('/api/catalog/order', ['id' => $second['id'], 'direction' => 'down']);
        $this->assertSame(200, $code, $text);
        $this->assertSame('Раздел передвинут вниз', $data['message'], $text);

        $tags = array_column($data['data']['neighbours'], 'tag', 'id');
        $this->assertGreaterThan((int)$tags[$first['id']], (int)$tags[$second['id']], 'Движение вниз не вернуло порядок');
    }

    /** Сосед может быть скрыт: Section пересчитывает номера только видимых разделов */
    public function testOrderAgainstHiddenNeighbourKeepsVisibleOrder(): void
    {
        $first = $this->newSection();
        $hidden = $this->newSection();
        $last = $this->newSection();
        $parent = $first['parent']['id'];

        [$code, $data, $text] = $this->post('/api/catalog/update', ['id' => $hidden['id'], 'hidden' => 1]);
        $this->assertSame(200, $code, $text);

        [$code, $data, $text] = $this->post('/api/catalog/order', ['id' => $last['id'], 'direction' => 'up']);
        $this->assertSame(200, $code, $text);
        $this->assertSame('Раздел передвинут вверх', $data['message'], $text);

        $tags = array_column($data['data']['neighbours'], 'tag', 'id');
        $this->assertLessThan((int)$tags[$first['id']], (int)$tags[$last['id']], 'Передвинутый вверх не встал раньше видимого соседа: ' . $text);
        $this->assertNotSame((int)$tags[$hidden['id']], (int)$tags[$last['id']], 'Скрытый сосед получил номер переставленного раздела: ' . $text);

        $order = array_map('intval', array_column($this->get('/api/catalog?parent=' . $parent . '&hidden=0')[1]['data'], 'id'));
        $this->assertContains((int)$last['id'], $order, 'Передвинутый раздел исчез из видимого списка');
        $this->assertLessThan(
            array_search((int)$first['id'], $order),
            array_search((int)$last['id'], $order),
            'В списке раздела передвинутый идёт не раньше: ' . implode(',', $order)
        );
    }

    public function testMoveSectionIntoAnotherSectionChangesAddress(): void
    {
        $destination = $this->newSection();
        $moved = $this->newSection();

        [$code, $data, $text] = $this->post('/api/catalog/move', [
            'id' => $moved['id'], 'dest' => $destination['id'], 'dry_run' => 1,
        ]);

        $this->assertSame(200, $code, $text);
        $changes = array_column($data['changes'], null, 'field');
        $this->assertArrayHasKey('parent', $changes, $text);
        $this->assertNotSame($changes['parent']['from'], $changes['parent']['to'], 'В отчёте раздел не переехал: ' . $text);
        $this->assertStringContainsString((string)$destination['url'], $changes['parent']['to'], 'В отчёте не назван раздел, куда переставляют');

        [$code, $data, $text] = $this->post('/api/catalog/move', ['id' => $moved['id'], 'dest' => $destination['id']]);

        $this->assertSame(200, $code, $text);
        $this->assertSame('Раздел перемещён', $data['message'], $text);
        $this->assertSame((int)$destination['id'], (int)$data['data']['parent']['id']);
        $this->assertStringContainsString('/' . $destination['alias'] . '/' . $moved['alias'] . '/', $data['data']['url'], 'Адрес раздела не пересчитали');

        [$code, $dry] = $this->post('/api/catalog/move', ['id' => $moved['id'], 'dest' => $destination['id']]);
        $this->assertSame(200, $code, $dry['message'] ?? '');
        $this->assertStringContainsString('уже стоит', $dry['message'], 'Повторный перенос на то же место не описан');
    }

    public function testMoveIntoOwnSubtreeIsRejected(): void
    {
        $outer = $this->newSection();
        $inner = $this->newSection(['parent' => $outer['id']]);

        [$code, $data, $text] = $this->post('/api/catalog/move', ['id' => $outer['id'], 'dest' => $inner['id']]);

        $this->assertSame(422, $code, $text);
        $this->assertStringContainsString('подраздел', $data['errors']['dest'] ?? '', $text);

        [$code, $data, $text] = $this->post('/api/catalog/move', ['id' => $outer['id'], 'dest' => $outer['id']]);

        $this->assertSame(422, $code, $text);
        $this->assertStringContainsString('самого себя', $data['errors']['dest'] ?? '', $text);
    }

    public function testCopySectionGetsFreeAlias(): void
    {
        $origin = $this->newSection();

        [$code, $data, $text] = $this->post('/api/catalog/copy', ['id' => $origin['id'], 'dest' => $origin['parent']['id']]);

        $this->assertSame(200, $code, $text);
        $this->assertSame('Копия раздела создана', $data['message'], $text);

        $copy = $data['data'];
        $this->created[] = (int)$copy['id'];

        $this->assertNotSame((int)$origin['id'], (int)$copy['id']);
        $this->assertNotSame($origin['alias'], $copy['alias'], 'Копия заняла alias оригинала');
        $this->assertStringStartsWith($origin['alias'], $copy['alias'], 'В alias копии не узнать оригинал: ' . $copy['alias']);
        $this->assertSame($origin['name'], $copy['name']);
    }

    /** Ссылку на раздел правят и удаляют те же пользователи, что и оригинал: своих прав у ссылки нет */
    public function testSectionLinkIsEditableAfterCreate(): void
    {
        $target = $this->newSection();

        [$code, $data, $text] = $this->post('/api/catalog/create', [
            'parent' => $this->server(),
            'name'   => 'Ссылка на раздел',
            'alias'  => $this->alias('link'),
            'link'   => 1,
            'target' => $target['id'],
        ]);

        $this->assertSame(200, $code, $text);
        $this->created[] = (int)$data['data']['id'];

        $this->assertTrue($data['data']['is_link'], $text);
        $this->assertSame((int)$target['id'], (int)$data['data']['link_of']['id'], 'Ссылка указывает не на тот раздел');

        [$code, $edited, $text] = $this->post('/api/catalog/update', ['id' => $data['data']['id'], 'name' => 'Ссылка с новым названием']);
        $this->assertSame(200, $code, $text);
        $this->assertSame('Ссылка с новым названием', $edited['data']['name']);

        [$code, $ordered, $text] = $this->post('/api/catalog/order', ['id' => $data['data']['id'], 'direction' => 'up']);
        $this->assertSame(200, $code, $text);
        $this->assertSame('Раздел передвинут вверх', $ordered['message'], $text);
    }

    public function testDeleteSectionRemovesItFromTheTree(): void
    {
        $created = $this->newSection();

        [$code, $data, $text] = $this->post('/api/catalog/delete', ['id' => $created['id']]);

        $this->assertSame(200, $code, $text);
        $this->assertSame((int)$created['id'], (int)$data['deleted'], $text);

        $order = array_map('intval', array_column($this->get('/api/catalog?parent=' . $this->server())[1]['data'], 'id'));
        $this->assertNotContains((int)$created['id'], $order, 'Удалённый раздел остался в списке');

        [$code, $data, $text] = $this->get('/api/catalog/get?id=' . $created['id']);

        $this->assertSame(404, $code, $text);
        $this->assertStringContainsString('не найден', $data['error']['message'], $text);
    }

    /**
     * С разделом уходят подразделы, материалы в них, права и ссылки, поэтому dry_run удаления
     * обязан назвать всё поддерево и не снять ни одной строки.
     */
    public function testDeleteSectionDryRunNamesTheWholeSubtree(): void
    {
        $section  = $this->newSection();
        $sub      = $this->newSection(['parent' => (int)$section['id']]);
        $this->newMaterial((int)$sub['id']);

        $dirs      = $this->countRows('dir_data');
        $materials = $this->countRows('materials');

        [$code, $data, $text] = $this->post('/api/catalog/delete', ['id' => $section['id'], 'dry_run' => 1]);

        $this->assertSame(200, $code, $text);
        $this->assertTrue($data['dry_run'], $text);
        $this->assertStringContainsString('предпросмотр', $data['message'], $text);

        $will = array_column((array)$data['will_delete'], null, 'id');

        $this->assertCount(2, (array)$data['will_delete'], 'Удаление назвало не всё поддерево: ' . $text);
        $this->assertArrayHasKey((int)$sub['id'], $will, 'Подраздел в списке удаления пропал: ' . $text);
        $this->assertSame(1, (int)$will[(int)$section['id']]['subsections'], 'Подразделов в списке удаления не учтено: ' . $text);
        $this->assertSame(1, (int)$will[(int)$sub['id']]['materials'], 'Материал подраздела не учтён: ' . $text);

        [$code, $read] = $this->get('/api/catalog/get?id=' . $sub['id']);

        $this->assertSame(200, $code, 'dry_run удаления снял подраздел: ' . $text);
        $this->assertSame($dirs, $this->countRows('dir_data'), 'dry_run удаления тронул dir_data');
        $this->assertSame($materials, $this->countRows('materials'), 'dry_run удаления тронул materials');

        [$code, $data, $text] = $this->post('/api/catalog/delete', ['id' => $section['id']]);

        $this->assertSame(200, $code, $text);
        $this->assertSame((int)$section['id'], (int)$data['deleted'], $text);
        $this->assertCount(2, (array)$data['removed'], 'Удаление не перечислило, что ушло: ' . $text);
        $this->assertSame($dirs - 2, $this->countRows('dir_data'), 'Подраздел пережил удаление раздела');
        $this->assertSame($materials - 1, $this->countRows('materials'), 'Материал подраздела пережил удаление раздела');

        foreach ([$section['id'], $sub['id']] as $id) {
            $this->created = array_values(array_diff($this->created, [(int)$id]));
        }
    }

    /**
     * Неподходящие значения отвечают 422 с сообщением по каждому полю: агент правит поле
     * и повторяет запрос, вместо разбора текста исключения.
     */
    public function testWrongSectionValuesAnswerPerField(): void
    {
        $taken = $this->newSection();

        $cases = [
            'без родительского раздела' => [['name' => 'Без родителя', 'alias' => $this->alias(), 'typ' => 'materials'], 'parent'],
            'без названия'             => [['parent' => $this->server(), 'alias' => $this->alias(), 'typ' => 'materials'], 'name'],
            'без alias'                => [['parent' => $this->server(), 'name' => 'Без alias', 'typ' => 'materials'], 'alias'],
            'alias занят'              => [['parent' => $this->server(), 'name' => 'Занятый alias', 'alias' => $taken['alias'], 'typ' => 'materials'], 'alias'],
            'alias с пробелом'         => [['parent' => $this->server(), 'name' => 'Плохой alias', 'alias' => 'bad alias', 'typ' => 'materials'], 'alias'],
            'hidden не 0 и не 1'       => [['parent' => $this->server(), 'name' => 'Скрыт abc', 'alias' => $this->alias(), 'typ' => 'materials', 'hidden' => 'abc'], 'hidden'],
            'неизвестный тип'          => [['parent' => $this->server(), 'name' => 'Нет такого типа', 'alias' => $this->alias(), 'typ' => 'nosuchtype'], 'typ'],
            'тип разделов'             => [['parent' => $this->server(), 'name' => 'Разделы типом', 'alias' => $this->alias(), 'typ' => 'dir_data'], 'typ'],
            'поля только для админа'   => [['parent' => $this->server(), 'name' => 'Права групп', 'alias' => $this->alias(), 'typ' => 'materials', 'permissions' => '1:4'], 'permissions'],
            'шаблон вне каталога'      => [['parent' => $this->server(), 'name' => 'Опасный шаблон', 'alias' => $this->alias(), 'typ' => 'materials', 'template' => '../../etc/passwd'], 'template'],
            'ссылка без раздела'       => [['parent' => $this->server(), 'name' => 'Ссылка никуда', 'alias' => $this->alias(), 'link' => 1], 'target'],
            'неизвестное поле'         => [['parent' => $this->server(), 'name' => 'Чужое поле', 'alias' => $this->alias(), 'typ' => 'materials', 'nosuchfield' => 'x'], 'nosuchfield'],
        ];

        $before = $this->countRows('dir_data');

        foreach ($cases as $title => $case) {
            [$body, $field] = $case;

            [$code, $data, $text] = $this->post('/api/catalog/create', $body);

            $this->assertSame(422, $code, $title . ': ' . $text);
            $this->assertArrayHasKey($field, $data['errors'] ?? [], $title . ': в ответе нет поля: ' . $text);
            $this->assertMatchesRegularExpression('/[а-яё]/iu', (string)$data['errors'][$field], $title . ': сообщение не по-русски');
        }

        $this->assertSame($before, $this->countRows('dir_data'), 'отказ проверки что-то записал в dir_data');
    }

    public function testServerAndRootAreOutOfReach(): void
    {
        [$code, $data, $text] = $this->post('/api/catalog/update', ['id' => $this->server(), 'name' => 'Переименовать сервер']);

        $this->assertSame(422, $code, $text);
        $this->assertStringContainsString('сервер', mb_strtolower($data['errors']['id'] ?? $data['error']['message'] ?? ''), $text);

        [$code, $data, $text] = $this->post('/api/catalog/delete', ['id' => $this->server()]);

        $this->assertSame(422, $code, $text);
        $this->assertNotSame(200, $code, 'Сервер сайта удалён через API');
    }

    public function testUnknownSectionIsNotFound(): void
    {
        [$code, $data, $text] = $this->get('/api/catalog/get?id=999999');

        $this->assertSame(404, $code, $text);
        $this->assertStringContainsString('не найден', $data['error']['message'], $text);

        [$code, $data, $text] = $this->get('/api/catalog?parent=nosuchsection');

        $this->assertSame(404, $code, $text);
    }

    public function testWriteWithoutTokenIsUnauthorized(): void
    {
        $before = $this->countRows('dir_data');

        $response = $this->client()->post('/api/catalog/create', [
            'json' => ['parent' => $this->server(), 'name' => 'Без токена', 'alias' => $this->alias(), 'typ' => 'materials'],
        ]);

        $this->assertSame(401, $response->getStatusCode(), (string)$response->getBody());
        $this->assertSame($before, $this->countRows('dir_data'), 'запрос без токена создал раздел');
    }

    public function testDraftMaterialIsNotOnTheSiteButOpensInPreview(): void
    {
        $section = $this->newSection();

        [$code, $data, $text] = $this->post('/api/material/create', [
            'catalog' => $section['id'],
            'name'    => 'Черновик материала',
            'alias'   => $this->alias('draft'),
            'text'    => 'Текст черновика',
            'publish' => 0,
        ]);

        $this->assertSame(200, $code, $text);
        $this->assertSame('Материал создан', $data['message'], $text);

        $material = $data['data'];
        $this->assertFalse($material['published'], 'Черновик пришёл опубликованным');
        $this->assertNotEmpty($material['preview_url'], 'У черновика нет ссылки предпросмотра');
        $this->assertStringContainsString($material['alias'], $material['preview_url']);
        $this->assertStringContainsString($material['alias'], $material['url']);
        $this->assertSame((int)$section['id'], (int)$material['catalog']['id']);

        [$code, $list, $text] = $this->get('/api/material/list?catalog=' . $section['id']);
        $this->assertSame(200, $code, $text);
        $this->assertNotContains((int)$material['id'], array_column($list['data'], 'id'), 'Черновик видно обычному читателю');

        [$code, $preview, $text] = $this->get('/api/material/list?catalog=' . $section['id'] . '&preview=1');
        $this->assertSame(200, $code, $text);
        $this->assertContains((int)$material['id'], array_column($preview['data'], 'id'), 'preview=1 не показал черновик');

        [$code, $data, $text] = $this->post('/api/material/publish', ['id' => $material['id'], 'publish' => 1]);
        $this->assertSame(200, $code, $text);
        $this->assertSame('Материал опубликован', $data['message'], $text);
        $this->assertTrue($data['data']['published']);

        [$code, $list, $text] = $this->get('/api/material/list?catalog=' . $section['id']);
        $this->assertContains((int)$material['id'], array_column($list['data'], 'id'), 'После публикации материала нет в общем списке');

        [$code, $data, $text] = $this->post('/api/material/publish', ['id' => $material['id'], 'publish' => 0]);
        $this->assertSame(200, $code, $text);
        $this->assertSame('Материал снят с публикации', $data['message'], $text);
        $this->assertFalse($data['data']['published']);
    }

    public function testMaterialDryRunWritesNothing(): void
    {
        $section = $this->newSection();
        $material = $this->newMaterial((int)$section['id']);

        $before = $this->countRows('materials');

        [$code, $data, $text] = $this->post('/api/material/create', [
            'catalog' => $section['id'], 'name' => 'Материал без записи', 'alias' => $this->alias('dry'), 'dry_run' => 1,
        ]);
        $this->assertSame(200, $code, $text);
        $this->assertTrue($data['dry_run'], $text);
        $this->assertNotEmpty($data['changes'], $text);
        $this->assertSame($before, $this->countRows('materials'), 'dry_run создания добавил строку в materials');

        [$code, $data, $text] = $this->post('/api/material/update', [
            'id' => $material['id'], 'name' => 'Название из отчёта', 'dry_run' => 1,
        ]);
        $this->assertSame(200, $code, $text);
        $changes = array_column($data['changes'], null, 'field');
        $this->assertArrayHasKey('name', $changes, $text);
        $this->assertSame($material['name'], $changes['name']['from']);
        $this->assertSame('Название из отчёта', $changes['name']['to']);

        [$code, $read] = $this->get('/api/material/get?id=' . $material['id']);
        $this->assertSame($material['name'], $read['data']['name'], 'dry_run правки записал название');

        [$code, $data, $text] = $this->post('/api/material/delete', ['id' => $material['id'], 'dry_run' => 1]);
        $this->assertSame(200, $code, $text);
        $this->assertCount(1, $data['will_delete'], $text);
        $this->assertSame($before, $this->countRows('materials'), 'dry_run удаления тронул materials');
    }

    public function testMaterialUpdateKeepsFieldsThatWereNotSent(): void
    {
        $section = $this->newSection();
        $material = $this->newMaterial((int)$section['id'], ['text' => 'Первый текст', 'meta_title' => 'Мета']);

        [$code, $data, $text] = $this->post('/api/material/update', ['id' => $material['id'], 'name' => 'Новое название']);

        $this->assertSame(200, $code, $text);
        $this->assertSame('Материал изменён', $data['message'], $text);
        $this->assertSame('Новое название', $data['data']['name']);
        $this->assertSame('Первый текст', $data['data']['fields']['text'], 'Правка названия задела текст');
        $this->assertSame('Мета', $data['data']['fields']['meta_title'], 'Правка названия задела мета описание');
        $this->assertSame($material['alias'], $data['data']['alias'], 'Правка названия поменяла alias');
    }

    public function testMaterialMoveToAnotherSection(): void
    {
        $from = $this->newSection();
        $to = $this->newSection();
        $material = $this->newMaterial((int)$from['id']);

        [$code, $data, $text] = $this->post('/api/material/move', ['id' => $material['id']]);
        $this->assertSame(422, $code, $text);
        $this->assertStringContainsString('раздел', $data['errors']['catalog'] ?? '', $text);

        [$code, $data, $text] = $this->post('/api/material/move', ['id' => $material['id'], 'catalog' => $to['id']]);

        $this->assertSame(200, $code, $text);
        $this->assertSame('Материал перемещён', $data['message'], $text);
        $this->assertSame((int)$to['id'], (int)$data['data']['catalog']['id']);

        [$code, $old] = $this->get('/api/material/list?catalog=' . $from['id']);
        $this->assertNotContains((int)$material['id'], array_column($old['data'], 'id'), 'Материал остался в прежнем разделе');

        [$code, $new] = $this->get('/api/material/list?catalog=' . $to['id']);
        $this->assertContains((int)$material['id'], array_column($new['data'], 'id'), 'Материал не пришёл в новом разделе');
    }

    public function testCopyAndDeleteMaterial(): void
    {
        $section = $this->newSection();
        $material = $this->newMaterial((int)$section['id'], ['text' => 'Текст для копии']);
        $before = $this->countRows('materials');

        [$code, $data, $text] = $this->post('/api/material/copy', [
            'id' => $material['id'], 'catalog' => $section['id'], 'dry_run' => 1,
        ]);

        $this->assertSame(200, $code, $text);
        $this->assertTrue($data['dry_run'], $text);
        $this->assertSame($before, $this->countRows('materials'), 'dry_run копирования добавил строку');

        $changes = array_column((array)($data['changes'] ?? []), null, 'field');

        $this->assertSame(
            ['catalog_id', 'alias', 'publish'],
            array_keys($changes),
            'Копирование ответило без пары «было -> станет»: ' . $text
        );
        $this->assertStringContainsString($section['alias'], (string)($changes['catalog_id']['to'] ?? ''), 'Раздел копии не назван: ' . $text);
        $this->assertSame($material['alias'], $changes['alias']['from'] ?? null, 'Адрес оригинала описали неверно: ' . $text);
        $predicted = (string)($changes['alias']['to'] ?? '');
        $this->assertSame($material['alias'] . '_copy', $predicted, 'Занятый адрес копии не дополнили «_copy»: ' . $text);
        $this->assertSame('опубликован', $changes['publish']['from'] ?? null, 'Публикацию оригинала описали неверно: ' . $text);

        [$code, $data, $text] = $this->post('/api/material/copy', ['id' => $material['id'], 'catalog' => $section['id']]);

        $this->assertSame(200, $code, $text);
        $this->assertSame('Копия материала создана', $data['message'], $text);
        $this->assertNotSame((int)$material['id'], (int)$data['data']['id'], 'Копия вернула тот же номер');
        $this->assertSame('Текст для копии', $data['data']['fields']['text'], 'Копия не взяла текст оригинала');
        $this->assertSame($predicted, $data['data']['alias'], 'Запись дала не тот адрес, который обещал dry_run');
        $this->assertTrue((bool)$data['data']['published'], 'Копия опубликованного материала стала черновиком');
        $this->assertSame($before + 1, $this->countRows('materials'), 'Копия не записана');

        $copyId = (int)$data['data']['id'];

        [$code, $data, $text] = $this->post('/api/material/copy', ['id' => $material['id']]);

        $this->assertSame(422, $code, 'Копию без раздела создали: ' . $text);
        $this->assertMatchesRegularExpression('/[а-яё]/iu', (string)($data['errors']['catalog'] ?? ''), $text);
        $this->assertSame($before + 1, $this->countRows('materials'), 'Отказавший запрос записал копию');

        [$code, $data, $text] = $this->post('/api/material/delete', ['id' => $copyId]);
        $this->assertSame(200, $code, $text);
        $this->assertSame('Материал удалён', $data['message'], $text);

        [$code, $data, $text] = $this->post('/api/material/delete', ['id' => $material['id']]);
        $this->assertSame(200, $code, $text);

        [$code, $data, $text] = $this->get('/api/material/get?id=' . $material['id']);
        $this->assertSame(404, $code, $text);
    }

    /**
     * q оставляет в списке материалы, где подстрока встречается в названии, alias,
     * коротком или полном тексте. total считает найденное, поэтому список остаётся
     * постраничным, а маска LIKE из знаков % и _ не получается.
     */
    public function testMaterialsFilterBySubstring(): void
    {
        $section = $this->newSection();
        $needle = $this->alias('q');

        $found = [
            'в названии' => $this->newMaterial((int)$section['id'], ['name' => 'Материал ' . $needle]),
            'в alias'    => $this->newMaterial((int)$section['id'], ['name' => 'Название без строки', 'alias' => $needle . '-alias']),
            'в коротком' => $this->newMaterial((int)$section['id'], ['name' => 'Третье название', 'short' => 'Ищут по строке ' . $needle]),
            'в тексте'   => $this->newMaterial((int)$section['id'], ['name' => 'Четвёртое название', 'text' => '<p>В тексте есть ' . $needle . '</p>']),
        ];
        $this->newMaterial((int)$section['id'], ['name' => 'Под строку не попадает']);

        [$code, $data, $text] = $this->get('/api/material?catalog=' . $section['id'] . '&q=' . $needle);

        $this->assertSame(200, $code, $text);
        $this->assertSame(count($found), (int)$data['total'], $text);
        $this->assertEqualsCanonicalizing(
            array_map('intval', array_column($found, 'id')),
            array_column($data['data'], 'id'),
            'Поиск q оставил не те материалы: ' . $text
        );

        [$code, $upper, $text] = $this->get('/api/material?catalog=' . $section['id'] . '&q=' . strtoupper($needle));
        $this->assertSame(200, $code, $text);
        $this->assertSame(count($found), (int)$upper['total'], 'Поиск в верхнем регистре изменил число найденных');

        // % и _ экранируют: иначе условие превращается в «любой материал»
        [$code, $masked, $text] = $this->get('/api/material?catalog=' . $section['id'] . '&q=' . rawurlencode('%'));
        $this->assertSame(200, $code, $text);
        $this->assertSame(0, (int)$masked['total'], 'Знак % сработал как маска LIKE: ' . $text);

        [$code, $paged, $text] = $this->get('/api/material?catalog=' . $section['id'] . '&q=' . $needle . '&items_per_page=2');
        $this->assertSame(200, $code, $text);
        $this->assertSame(count($found), (int)$paged['total'], 'Постраничность поиска потеряла общий счёт: ' . $text);
        $this->assertCount(2, $paged['data'], $text);

        [$code, $none, $text] = $this->get('/api/material?catalog=' . $section['id'] . '&q=' . $this->alias('none'));
        $this->assertSame(200, $code, $text);
        $this->assertSame(0, (int)$none['total'], $text);

        [$code, $all, $text] = $this->get('/api/material?catalog=' . $section['id']);
        $this->assertSame(200, $code, $text);
        $this->assertSame(count($found) + 1, (int)$all['total'], 'Без q список изменился');
    }

    public function testWrongMaterialValuesAnswerPerField(): void
    {
        $section = $this->newSection();
        $material = $this->newMaterial((int)$section['id']);

        $cases = [
            'материал без alias'    => ['/api/material/create', ['catalog' => $section['id'], 'name' => 'Без alias'], 'alias'],
            'раздел не указан'       => ['/api/material/create', ['name' => 'Без раздела'], 'catalog'],
            'занятый alias'          => ['/api/material/create', ['catalog' => $section['id'], 'name' => 'Двойник', 'alias' => $material['alias']], 'alias'],
            'alias с пробелом'       => ['/api/material/create', ['catalog' => $section['id'], 'name' => 'Плохой alias', 'alias' => 'bad alias'], 'alias'],
            'текст вместо числа'     => ['/api/material/update', ['id' => $material['id'], 'tag' => 'много'], 'tag'],
            'publish не 0 и не 1'    => ['/api/material/create', ['catalog' => $section['id'], 'name' => 'Странный publish', 'alias' => $this->alias(), 'publish' => 'maybe'], 'publish'],
            'чужое поле'             => ['/api/material/update', ['id' => $material['id'], 'nosuchfield' => 'x'], 'nosuchfield'],
            'служебное поле'         => ['/api/material/update', ['id' => $material['id'], 'dat' => '2026-01-01 00:00:00'], 'dat'],
            'нет id'                 => ['/api/material/update', ['name' => 'Без номера'], 'id'],
        ];

        foreach ($cases as $title => $case) {
            [$url, $body, $field] = $case;

            [$code, $data, $text] = $this->post($url, $body);

            $this->assertSame(422, $code, $title . ': ' . $text);
            $this->assertArrayHasKey($field, $data['errors'] ?? [], $title . ': в ответе нет поля: ' . $text);
            $this->assertMatchesRegularExpression('/[а-яё]/iu', (string)$data['errors'][$field], $title . ': сообщение не по-русски');
        }

        [$code, $data, $text] = $this->get('/api/material/get?id=999999');
        $this->assertSame(404, $code, $text);

        // alias прислан, но не подходит: ответ обязан назвать причину, а не «не заполнено»
        [$code, $data, $text] = $this->post('/api/material/create', ['catalog' => $section['id'], 'name' => 'Кириллица в alias', 'alias' => 'имя']);
        $this->assertSame(422, $code, $text);
        $this->assertStringContainsString('латинские буквы', (string)($data['errors']['alias'] ?? ''), $text);

        [$code, $data, $text] = $this->post('/api/material/create', ['catalog' => $this->server(), 'type' => 'dir_data', 'name' => 'Разделы типом']);
        $this->assertSame(422, $code, $text);
        $this->assertStringContainsString('/api/catalog', $data['errors']['type'] ?? $data['error']['message'] ?? '', $text);
    }

    /**
     * Запись идёт штатными классами, поэтому её видно в журнале аудита и помечают
     * запросом API: по метке находят, каким запросом пришло изменение.
     *
     * Ядро пишет не все события - события разделов и материалов включают настройкой сайта,
     * поэтому тест включает нужные и возвращает настройку, какой она была.
     */
    public function testWritesAreMarkedInJournal(): void
    {
        $application = Cms::app();
        $conn = $application->getConn();
        $enabled = Application::configGet('events_log_enabled');
        Application::configSet('events_log_enabled', [EVENT_CORE_DIR_CREATE, EVENT_CORE_MATH_CREATE]);

        try {
            $before = (int)$conn->fetchOne('SELECT MAX(id) FROM event_log');

            $section = $this->newSection();
            $this->newMaterial((int)$section['id']);

            foreach ([EVENT_CORE_DIR_CREATE => 'Раздел', EVENT_CORE_MATH_CREATE => 'Материал'] as $code => $title) {
                $text = $conn->fetchOne(
                    'SELECT text FROM event_log WHERE code = ? AND id > ? ORDER BY id DESC LIMIT 1',
                    [$code, $before]
                );

                $this->assertNotEmpty($text, $title . ' не попал в журнал аудита');
                $this->assertStringStartsWith('[API ', (string)$text, $title . ' записали без метки запроса API');
            }
        } finally {
            if ($enabled === null) {
                Application::configUnset('events_log_enabled');
            } else {
                Application::configSet('events_log_enabled', $enabled);
            }
        }
    }
}
