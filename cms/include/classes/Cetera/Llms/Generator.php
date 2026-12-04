<?php
/**
 * Fastsite CMS 3
 *
 * @package FastsiteCMS
 */

namespace Cetera\Llms;

use Cetera\Application;
use Cetera\Cache\Slot;
use Cetera\Cache\Tag;
use Cetera\Material;
use Cetera\Section;

/**
 * Карта сайта для языковых моделей: адреса /llms.txt и /llms-full.txt.
 *
 * Формат задан сообществом (llmstxt.org): заголовок сайта, блок-цитата с описанием,
 * далее разделы "##" и ссылки вида "- [имя](адрес): аннотация". Карту берут модели,
 * которым нельзя отдать весь сайт: /llms.txt называет разделы и свежие материалы,
 * /llms-full.txt добавляет их тексты.
 *
 * В карту попадают только видимые разделы и опубликованные материалы - ядро отдаёт их
 * без токена, как robots.txt. Скрытые разделы и черновики остаются закрытыми: адрес
 * строит сама CMS, и доступ к нему совпадает с доступом браузера.
 *
 * Настройки в .prefs: llms_off, llms_texts_off, llms_section_limit, llms_full_limit,
 * llms_text_limit, llms_ttl.
 **/
class Generator
{
    /** Разделов глубже этого уровня в карте не будет: узел мог вернуться в себя через связку */
    private const MAX_DEPTH = 8;

    /** Сколько материалов называть под разделом, если в .prefs нет llms_section_limit */
    private const DEFAULT_SECTION_LIMIT = 20;

    /** Сколько материалов выкладывать текстом, если в .prefs нет llms_full_limit */
    private const DEFAULT_FULL_LIMIT = 100;

    /** Сколько знаков текста брать у одного материала, если в .prefs нет llms_text_limit */
    private const DEFAULT_TEXT_LIMIT = 15000;

    /** Длина аннотации в строке карты */
    private const ANNOTATION_LIMIT = 220;

    /** @var Section корень дерева - сервер сайта */
    private $root;

    /** @var int */
    private $sectionLimit;

    /** @var int */
    private $fullLimit;

    /** @var int */
    private $textLimit;

    /** @var bool выкладывать ли тексты материалов - значение параметра build() */
    private $withTexts = false;

    /** @var string[] тексты материалов для /llms-full.txt */
    private $texts = [];

    /** @var array<int,bool> уже пройденные разделы, защита от связок */
    private $walked = [];

    /** @var int материалов названо в карте */
    private $listed = 0;

    /** @var int разделов названо в карте */
    private $sections = 0;

    /**
     * @param Section|null $root раздел, от которого строим карту; по умолчанию - текущий сервер сайта
     * @param int|null $sectionLimit сколько материалов называть под разделом
     * @param int|null $fullLimit сколько материалов выкладывать текстом
     */
    public function __construct(?Section $root = null, ?int $sectionLimit = null, ?int $fullLimit = null)
    {
        $application = Application::getInstance();

        $this->root = $root ?: $application->getServer();
        $this->sectionLimit = $sectionLimit ?: $this->pref('llms_section_limit', self::DEFAULT_SECTION_LIMIT);
        $this->fullLimit = $fullLimit ?: $this->pref('llms_full_limit', self::DEFAULT_FULL_LIMIT);
        $this->textLimit = $this->pref('llms_text_limit', self::DEFAULT_TEXT_LIMIT);
    }

    /**
     * Короткая карта: разделы и свежие материалы со ссылками.
     *
     * @return string
     */
    public static function map(): string
    {
        if (Application::getInstance()->getVar('llms_off')) {
            throw new \Cetera\Exception\HTTP(404, 'Карта сайта для языковых моделей выключена настройкой llms_off');
        }

        return self::cached('map', static function (): string {
            return (new self())->build(false);
        });
    }

    /**
     * Карта с полными текстами материалов.
     *
     * @return string
     */
    public static function full(): string
    {
        $application = Application::getInstance();

        if ($application->getVar('llms_off') || $application->getVar('llms_texts_off')) {
            throw new \Cetera\Exception\HTTP(404, 'Полные тексты материалов закрыты настройкой llms_off или llms_texts_off');
        }

        return self::cached('full', static function (): string {
            return (new self())->build(true);
        });
    }

    /**
     * Собирает файл.
     *
     * @param bool $withTexts выкладывать ли тексты материалов
     * @return string
     */
    public function build(bool $withTexts): string
    {
        $this->withTexts = $withTexts;
        $this->texts = [];

        $lines = $this->head();
        $this->sections($this->root, 1, $lines);
        $lines = array_merge($lines, $this->foot());

        $result = implode("\n", $lines) . "\n";

        if ($this->texts) {
            $result .= "\n---\n\n" . implode("\n\n", $this->texts) . "\n";
        }

        return $result;
    }

    /**
     * Шапка файла: имя сайта, описание и служебные строки.
     *
     * @return string[]
     */
    private function head(): array
    {
        $lines = [];
        $lines[] = '# ' . self::plainText($this->root->getName());
        $lines[] = '';

        $description = $this->annotation($this->root);
        $lines[] = '> ' . ($description !== '' ? $description : 'Карта сайта собрана FastSite CMS.');
        $lines[] = '';

        return $lines;
    }

    /**
     * Служебные строки после обхода дерева: в них итоговое число разделов и материалов
     * и адрес самого файла.
     *
     * @return string[]
     */
    private function foot(): array
    {
        $application = Application::getInstance();
        $lines = [];

        $lines[] = sprintf(
            'На сайте разделов: %d, материалов названо: %d.',
            $this->sections,
            $this->listed
        );
        $lines[] = '';
        $lines[] = 'URL: ' . $this->root->getFullUrl() . ($this->withTexts ? 'llms-full.txt' : 'llms.txt');
        $lines[] = 'Generator: FastSite CMS ' . $application->getVersion();
        $lines[] = 'Updated: ' . date('Y-m-d H:i:s');

        return $lines;
    }

    /**
     * Обходит видимые разделы и дописывает их в карту.
     *
     * @param Section  $parent раздел, из которого идём глубже
     * @param int      $depth  уровень вложенности, 1 - разделы при сервере
     * @param string[] $lines  карта, в которую пишем
     * @return void
     */
    private function sections(Section $parent, int $depth, array &$lines): void
    {
        if ($depth > self::MAX_DEPTH) {
            return;
        }

        foreach ($parent->getChildren() as $section) {
            /** @var Section $section */
            if ($section->isHidden()) {
                continue;
            }
            if (isset($this->walked[$section->id])) {
                continue;
            }
            $this->walked[$section->id] = true;

            $url = (string)$section->getFullUrl();
            $annotation = $this->annotation($section);

            $lines[] = str_repeat('#', min(1 + $depth, 6)) . ' ' . self::plainText($section->getName());
            $lines[] = '';
            $lines[] = 'URL: ' . $url;
            if ($annotation !== '') {
                $lines[] = '';
                $lines[] = $annotation;
            }
            $lines[] = '';

            $this->sections++;

            $materials = $this->materials($section);
            foreach ($materials['items'] as $material) {
                $line = '- [' . self::linkText($material->name) . '](' . (string)$material->getFullUrl() . ')';
                $note = $this->annotation($material);
                if ($note !== '') {
                    $line .= ': ' . $note;
                }
                $lines[] = $line;
                $this->listed++;

                if ($this->withTexts && count($this->texts) < $this->fullLimit) {
                    $this->texts[] = $this->text($section, $material);
                }
            }

            if ($materials['rest'] > 0) {
                $lines[] = '- ещё материалов: ' . $materials['rest'] . ' - ' . $url;
            }

            $lines[] = '';

            if (!$section->isLink()) {
                // связанный раздел показывает чужое дерево: в него не идём, иначе обход зациклится
                $this->sections($section, $depth + 1, $lines);
            }
        }
    }

    /**
     * Опубликованные материалы раздела.
     *
     * @param Section $section
     * @return array{items:Material[],rest:int}
     */
    private function materials(Section $section): array
    {
        if (!$section->materialsType) {
            return ['items' => [], 'rest' => 0];
        }

        $iterator = $section->getMaterials()->orderBy('dat', 'DESC');
        $total = (int)$iterator->getCountAll();
        $items = [];

        foreach ($iterator->setItemCountPerPage($this->sectionLimit) as $material) {
            /** @var Material $material */
            $items[] = $material;
        }

        return ['items' => $items, 'rest' => max(0, $total - count($items))];
    }

    /**
     * Заголовок и текст материала для /llms-full.txt.
     *
     * @param Section  $section  раздел материала
     * @param Material $material
     * @return string
     */
    private function text(Section $section, Material $material): string
    {
        $lines = [];
        $lines[] = '### ' . self::plainText($material->name) . ' / ' . self::plainText($section->getName());
        $lines[] = '';
        $lines[] = 'URL: ' . (string)$material->getFullUrl();

        if ($material->dat) {
            $lines[] = 'Дата: ' . date('Y-m-d', strtotime((string)$material->dat));
        }

        $annotation = $this->annotation($material);
        if ($annotation !== '') {
            $lines[] = '';
            $lines[] = $annotation;
        }

        $body = Markdown::fromHtml((string)$material->text, $this->textLimit);
        if ($body === '') {
            $body = $annotation;
        }
        if ($body !== '') {
            $lines[] = '';
            $lines[] = $body;
        }

        return implode("\n", $lines);
    }

    /**
     * Аннотация раздела или материала: описание из мета-тегов, иначе краткое поле.
     *
     * @param Section|Material $object
     * @return string
     */
    private function annotation($object): string
    {
        $value = (string)($object->meta_description ?? '');
        if (trim($value) === '') {
            $value = (string)($object->short ?? '');
        }

        return self::cut(self::plainText($value), self::ANNOTATION_LIMIT);
    }

    /**
     * Значение настройки из .prefs
     *
     * @param string $name
     * @param int $default
     * @return int
     */
    private function pref(string $name, int $default): int
    {
        $value = (int)Application::getInstance()->getVar($name);

        return $value > 0 ? $value : $default;
    }

    /**
     * Карта живёт в кеше столько, сколько задано настройкой llms_ttl. По умолчанию
     * настройки нет - файл собирается на каждый запрос, и правка контента видна сразу.
     * Работает при включённом кеше CMS: без него слот ничего не хранит.
     *
     * @param string   $name  имя файла для ключа кеша
     * @param callable $build сборщик текста
     * @return string
     */
    private static function cached(string $name, callable $build): string
    {
        $ttl = (int)Application::getInstance()->getVar('llms_ttl');
        if ($ttl <= 0) {
            return $build();
        }

        $server = Application::getInstance()->getServer();
        $slot = new Slot\Cms('llms_' . $name);
        $slot->addTag(new Tag\CatalogID($server->id));

        // слот ядра хранит сутки, а срок карты считает по метке сборки - им правит llms_ttl
        $cached = $slot->load();
        if (is_array($cached) && $cached['at'] + $ttl > time()) {
            return (string)$cached['text'];
        }

        $text = $build();
        $slot->save(['at' => time(), 'text' => $text]);

        return $text;
    }

    /**
     * Текст без разметки и переносов: имя материала или раздела в карте всегда одна строка.
     *
     * @param string $html
     * @return string
     */
    public static function plainText(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);

        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Имя ссылки для markdown: скобки ломают структуру строки.
     *
     * @param string $name
     * @return string
     */
    private static function linkText($name): string
    {
        return str_replace(['[', ']', "\n"], ['(', ')', ' '], self::plainText((string)$name));
    }

    /**
     * Обрезка по границе слова с многоточием.
     *
     * @param string $text
     * @param int $limit
     * @return string
     */
    private static function cut(string $text, int $limit): string
    {
        if (mb_strlen($text, 'UTF-8') <= $limit) {
            return $text;
        }

        $cut = mb_substr($text, 0, $limit, 'UTF-8');
        $space = mb_strrpos($cut, ' ', 0, 'UTF-8');
        if ($space !== false && $space > $limit / 2) {
            $cut = mb_substr($cut, 0, $space, 'UTF-8');
        }

        return rtrim($cut, " \t.,;:-") . '...';
    }
}
