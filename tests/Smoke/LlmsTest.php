<?php
namespace Cetera\Tests\Smoke;

use Cetera\Catalog;
use Cetera\Llms\Generator;
use Cetera\Llms\Markdown;
use Cetera\Material;
use Cetera\Server;
use Cetera\Tests\Support\Cms;
use PHPUnit\Framework\TestCase;

/**
 * Карта сайта для языковых моделей (CCTM-1635): адреса /llms.txt и /llms-full.txt, сведение
 * html-текста в markdown и разметка schema.org в шаблонах материала и хлебных крошек.
 *
 * Раздел и материалы тест заводит на dev-сайте сам и убирает за собой: на пустом сайте карте
 * нечего называть, а сверять пришлось бы чужой контент.
 */
final class LlmsTest extends TestCase
{
    /** Алиасы разделов: по ним карта выдаёт ссылки, а уборка ищет созданные строки */
    private const ALIAS = 'llms-smoke';
    private const HIDDEN_ALIAS = 'llms-smoke-hidden';

    /** Название видимого раздела: по нему проверяют, что карта его перечислила */
    private const SECTION_NAME = 'Раздел для llms.txt';

    /** @var bool чем FrontOffice был до проверки шаблонов */
    private static bool $wasFrontOffice = false;

    /** @var int[] id разделов, созданных проверкой */
    private static array $sections = [];

    /** @var int[] id материалов: [опубликованный, опубликованный, черновик] */
    private static array $materials = [];

    public static function setUpBeforeClass(): void
    {
        $app = Cms::app();
        // и виджет, и карта читают URI запроса: в cli его задают вручную
        $_SERVER['REQUEST_URI'] = '/';

        $server = self::server();
        $type = (int)$app->getConn()->fetchColumn("select id from types where alias='materials'");

        // скрытый раздел убирают первым: delete() идёт по дереву и не должен потерять родителя
        self::$sections = [
            (int)$server->createChild(self::sectionFields('Скрытый раздел llms', self::HIDDEN_ALIAS, $type, 1)),
            (int)$server->createChild(self::sectionFields(self::SECTION_NAME, self::ALIAS, $type, 0)),
        ];

        $section = Catalog::getById(self::$sections[1]);

        self::$materials = [
            self::material($section, [
                'name' => 'Опубликованный материал',
                'alias' => self::ALIAS . '-one',
                'short' => 'Краткое описание, которое карта ставит аннотацией.',
                'pic' => '/uploads/pic.png',
                'text' => '<h2>Заголовок внутри</h2><p>Абзац с <strong>важным</strong> словом.</p>',
                'publish' => 1,
            ]),
            self::material($section, [
                'name' => 'Второй материал',
                'alias' => self::ALIAS . '-two',
                'text' => '<ul><li>первый пункт</li><li>второй пункт</li></ul>',
                'publish' => 1,
            ]),
            self::material($section, [
                'name' => 'Черновик вне карты',
                'alias' => self::ALIAS . '-draft',
                'text' => '<p>Текст неопубликованного материала.</p>',
            ]),
        ];
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$sections as $id) {
            Catalog::getById($id)->delete();
        }
        self::$sections = [];
        self::$materials = [];
    }

    protected function setUp(): void
    {
        // виджет собирает свой путь по разделам только на фронт-офисе: без него крошки пусты
        self::$wasFrontOffice = Cms::app()->isFrontOffice();
        Cms::app()->setFrontOffice(true);
    }

    protected function tearDown(): void
    {
        Cms::app()->setFrontOffice(self::$wasFrontOffice);
    }

    private static function server(): Server
    {
        $server = Server::getDefault();
        self::assertInstanceOf(Server::class, $server, 'На сайте нет сервера по умолчанию');

        return $server;
    }

    /**
     * Поля нового раздела: createChild() требует alias, name и тип материалов. Видимому
     * разделу кладут описание - его карта ставит аннотацией.
     *
     * @return array<string,mixed>
     */
    private static function sectionFields(string $name, string $alias, int $type, int $hidden): array
    {
        $fields = [
            'alias'   => $alias,
            'name'    => $name,
            'typ'     => $type,
            'server'  => 0,
            'link'    => 0,
            'autoalias' => 0,
            'hidden'  => $hidden,
        ];
        if (!$hidden) {
            $fields['meta_description'] = 'Описание раздела, которое карта берёт аннотацией.';
        }

        return $fields;
    }

    /**
     * Материал раздела, сохранённый теми же классами, что и форма админки.
     *
     * @param array<string,mixed> $fields
     */
    private static function material(Catalog $section, array $fields): int
    {
        $material = $section->createMaterial();
        $material->setFields($fields);
        $material->save();

        return (int)$material->id;
    }

    public function testMapNamesVisibleSectionsAndPublishedMaterials(): void
    {
        $map = (new Generator(self::server(), 20, 5))->build(false);

        $this->assertStringContainsString('# ' . self::server()->name, $map);
        $this->assertStringContainsString('## ' . self::SECTION_NAME, $map);
        $this->assertStringContainsString('URL: ' . self::server()->getFullUrl() . self::ALIAS . '/', $map);
        $this->assertStringContainsString('Описание раздела, которое карта берёт аннотацией.', $map);
        $this->assertStringContainsString(
            '- [Опубликованный материал](' . self::server()->getFullUrl() . self::ALIAS . '/llms-smoke-one)',
            $map
        );
        $this->assertStringContainsString('Краткое описание, которое карта ставит аннотацией.', $map);

        // скрытый раздел и черновик в карту не попадают: адрес строит сама CMS
        $this->assertStringNotContainsString(self::HIDDEN_ALIAS, $map);
        $this->assertStringNotContainsString('Черновик вне карты', $map);

        // служебные строки: по ним видно, чем и когда карта собрана
        $this->assertStringContainsString('Generator: FastSite CMS', $map);
        $this->assertMatchesRegularExpression('/На сайте разделов: \d+, материалов названо: 2\./', $map);

        // без второго файла текстов нет
        $this->assertStringNotContainsString('Заголовок внутри', $map);
    }

    public function testMapCountsRestOfSectionMaterials(): void
    {
        $map = (new Generator(self::server(), 1, 5))->build(false);

        $this->assertStringContainsString('- ещё материалов: 1 - ', $map);
    }

    public function testFullAddsMaterialTextsAfterMap(): void
    {
        $full = (new Generator(self::server(), 20, 5))->build(true);

        $this->assertStringContainsString('## ' . self::SECTION_NAME, $full, 'полная карта потеряла карту разделов');
        $this->assertStringContainsString("\n---\n", $full);
        $this->assertStringContainsString('### Опубликованный материал / ', $full);
        $this->assertStringContainsString('##### Заголовок внутри', $full, 'h2 текста не стал заголовком markdown');
        $this->assertStringContainsString('**важным**', $full);
        $this->assertStringContainsString('- первый пункт', $full);
        $this->assertStringContainsString('llms-full.txt', $full);
        $this->assertStringNotContainsString('Черновик вне карты', $full);
    }

    public function testFullLimitStopsListingTexts(): void
    {
        $one = (new Generator(self::server(), 20, 1))->build(true);

        // блок текста материала выдаёт строка даты - по ней и считают
        $this->assertSame(1, substr_count($one, "\nДата: "));
    }

    public function testSettingsCloseTheFiles(): void
    {
        $app = Cms::app();

        $app->setVar('llms_texts_off', 1, false);
        try {
            $this->assertStringContainsString(self::ALIAS, Generator::map());
            $this->expectException(\Cetera\Exception\HTTP::class);
            Generator::full();
        } finally {
            $app->setVar('llms_texts_off', null, false);
        }
    }

    public function testSettingTurnsOffWholeMap(): void
    {
        $app = Cms::app();
        $app->setVar('llms_off', 1, false);

        try {
            $this->expectException(\Cetera\Exception\HTTP::class);
            Generator::map();
        } finally {
            $app->setVar('llms_off', null, false);
        }
    }

    public function testSiteServesBothFilesAndPointsAtTheMap(): void
    {
        $map = Cms::client()->get('/llms.txt');
        $this->assertSame(200, $map->getStatusCode());
        $this->assertStringContainsString('text/plain', $map->getHeaderLine('content-type'));
        $this->assertStringContainsString(self::SECTION_NAME, (string)$map->getBody());

        $full = Cms::client()->get('/llms-full.txt');
        $this->assertSame(200, $full->getStatusCode());
        $this->assertStringContainsString('### Опубликованный материал / ', (string)$full->getBody());

        // ссылка в шапке страницы: модель находит карту, не угадывая адрес
        $page = Cms::client()->get('/');
        $this->assertStringContainsString('rel="describedby"', (string)$page->getBody());
    }

    public function testMarkdownKeepsStructureOfMaterialText(): void
    {
        $html = '<h1>Заголовок материала</h1>'
            . '<script>alert(1)</script><style>.a{color:red}</style>'
            . '<p>Абзац с <b>жирным</b>, <a href="/a/">ссылкой</a>, &nbsp;пробелом и не&shy;рваным словом.</p>'
            . '<ul><li>первый</li><li>второй<ul><li>вложенный</li></ul></li></ul>'
            . '<table><tr><th>Поле</th><th>Значение</th></tr><tr><td>Цена</td><td>100</td></tr></table>'
            . '<blockquote>Цитата</blockquote><pre>code();</pre>';

        $markdown = Markdown::fromHtml($html);

        $this->assertStringContainsString('#### Заголовок материала', $markdown);
        $this->assertStringNotContainsString('alert', $markdown);
        $this->assertStringNotContainsString('color:red', $markdown);
        $this->assertStringContainsString('**жирным**', $markdown);
        $this->assertStringContainsString('[ссылкой](/a/)', $markdown);
        $this->assertStringContainsString("- первый\n- второй", $markdown);
        $this->assertStringContainsString('вложенный', $markdown);
        $this->assertStringContainsString("| Поле | Значение |\n| --- | --- |\n| Цена | 100 |", $markdown);
        $this->assertStringContainsString('> Цитата', $markdown);
        $this->assertStringContainsString("```\ncode();\n```", $markdown);
        $this->assertStringNotContainsString("\u{00A0}", $markdown);
        $this->assertStringNotContainsString("\u{00AD}", $markdown);
        $this->assertStringNotContainsString('<', $markdown);

        $this->assertSame('', Markdown::fromHtml(null));
        $this->assertSame('', Markdown::fromHtml('   '));
    }

    public function testMarkdownCutsLongTextOnParagraph(): void
    {
        $html = str_repeat('<p>Длинный абзац текста материала, который обрезан.</p>', 10);

        $markdown = Markdown::fromHtml($html, 60);

        $this->assertLessThanOrEqual(60 + mb_strlen("\n\n... текст обрезан, полностью - на странице материала"),
            mb_strlen($markdown));
        $this->assertStringContainsString('текст обрезан', $markdown);
    }

    public function testPlainTextIsOneLine(): void
    {
        $this->assertSame('Три слова в одну строку', Generator::plainText("<b>Три\nслова</b> в&nbsp;одну&nbsp;строку"));
    }

    public function testMaterialWidgetCarriesSchemaOrgArticle(): void
    {
        $material = Material::getById(self::$materials[0], 'materials');

        $html = (string)Cms::app()->getWidget('Material', ['material' => $material, 'show_pic' => true])->getHtml();

        $this->assertStringContainsString('itemscope itemtype="https://schema.org/Article"', $html);
        $this->assertStringContainsString('itemprop="headline"', $html);
        $this->assertStringContainsString('itemprop="articleBody"', $html);
        $this->assertStringContainsString('itemprop="datePublished"', $html);
        $this->assertStringContainsString('itemprop="image"', $html);
        $this->assertStringContainsString('Опубликованный материал', $html);
        $this->assertStringNotContainsString('widget-error', $html);
    }

    public function testBreadcrumbsWidgetCarriesSchemaOrgBreadcrumbList(): void
    {
        $html = (string)Cms::app()->getWidget('Breadcrumbs', [
            'catalog' => Catalog::getById(self::$sections[1]),
        ])->getHtml();

        $this->assertStringContainsString('itemtype="https://schema.org/BreadcrumbList"', $html);
        $this->assertStringContainsString('itemtype="https://schema.org/ListItem"', $html);
        $this->assertStringContainsString('itemprop="itemListElement"', $html);
        $this->assertStringContainsString('itemprop="name"', $html);
        $this->assertStringContainsString('content="1"', $html);
        $this->assertStringContainsString(self::SECTION_NAME, $html);
        $this->assertStringNotContainsString('widget-error', $html);
    }
}
