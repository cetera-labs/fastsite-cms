<?php
/**
 * Fastsite CMS 3
 *
 * @package FastsiteCMS
 */

namespace Cetera\Llms;

/**
 * Сведение html-текста материала в markdown.
 *
 * Файл /llms-full.txt читают языковые модели, а им нужен текст без вёрстки. Конвертер
 * сознательно простой: он сохраняет заголовки, списки, таблицы, ссылки, картинки и
 * выделение, а остальную разметку убирает. Вложенные списки сворачиваются в строку,
 * вложенные таблицы и формы теряются вместе с тегами - для карты сайта это приемлемо,
 * читателю остаётся адрес оригинальной страницы.
 **/
class Markdown
{
    /** Сколько знаков текста брать по умолчанию */
    public const DEFAULT_LIMIT = 15000;

    /**
     * @param string|null $html текст материала
     * @param int $limit сколько знаков оставить, 0 - без ограничения
     * @return string
     */
    public static function fromHtml(?string $html, int $limit = self::DEFAULT_LIMIT): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        $text = $html;

        // служебные блоки теряют и содержимое
        $text = self::replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $text);
        $text = self::replace('/<!--.*?-->/s', '', $text);

        $text = self::preformatted($text);
        $text = self::headings($text);
        $text = self::links($text);
        $text = self::images($text);
        $text = self::lists($text);
        $text = self::tables($text);
        $text = self::quotes($text);

        $text = self::replace('#</?(strong|b)\b[^>]*>#i', '**', $text);
        $text = self::replace('#</?(em|i)\b[^>]*>#i', '*', $text);
        $text = self::replace('#<br\s*/?>#i', "\n", $text);
        $text = self::replace('#</?(p|div|section|article|header|footer|aside|ul|ol|li|table|thead|tbody|tr|td|th|hr|span)\b[^>]*>#i', "\n", $text);

        $text = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
        $text = str_replace(["\u{00A0}", "\u{00AD}"], [' ', ''], $text);

        $result = self::lines($text);
        if ($limit > 0) {
            $result = self::cut($result, $limit);
        }

        return trim($result);
    }

    /**
     * Заголовки: уровень сдвигаем так, чтобы текст остался под названием материала. В
     * /llms-full.txt `#` занимает карта сайта, `##` - разделы, `###` - сам материал, поэтому
     * h1 становится `####`; уровни глубже сжимаются к `######`.
     */
    private static function headings(string $text): string
    {
        return (string)preg_replace_callback('#<h([1-6])\b[^>]*>(.*?)</h\1>#is', static function (array $m): string {
            return "\n\n" . str_repeat('#', min((int)$m[1] + 3, 6)) . ' ' . self::inline($m[2]) . "\n\n";
        }, $text);
    }

    /**
     * Ссылки в форме [текст](адрес).
     */
    private static function links(string $text): string
    {
        return (string)preg_replace_callback(
            '#<a\b[^>]*\bhref\s*=\s*["\']([^"\']*)["\'][^>]*>(.*?)</a>#is',
            static function (array $m): string {
                $caption = self::inline($m[2]);
                if ($caption === '') {
                    $caption = trim($m[1]);
                }

                return '[' . $caption . '](' . trim($m[1]) . ')';
            },
            $text
        );
    }

    /**
     * Картинки в форме ![описание](адрес).
     */
    private static function images(string $text): string
    {
        return (string)preg_replace_callback('#<img\b[^>]*>#i', static function (array $m): string {
            $src = preg_match('#\bsrc\s*=\s*["\']([^"\']*)["\']#i', $m[0], $a) ? trim($a[1]) : '';
            if ($src === '') {
                return '';
            }
            $alt = preg_match('#\balt\s*=\s*["\']([^"\']*)["\']#i', $m[0], $b) ? self::inline($b[1]) : '';

            return '![' . $alt . '](' . $src . ')';
        }, $text);
    }

    /**
     * Списки. Идём от вложенных к внешним, чтобы маркеры не съели друг друга.
     */
    private static function lists(string $text): string
    {
        $pattern = '#<(ul|ol)\b[^>]*>((?:(?!<(?:ul|ol)\b).)*?)</\1>#is';

        for ($pass = 0; $pass < 5; $pass++) {
            if (!preg_match($pattern, $text)) {
                break;
            }

            $text = (string)preg_replace_callback($pattern, static function (array $m): string {
                $ordered = strtolower($m[1]) === 'ol';
                $items = [];

                if (preg_match_all('#<li\b[^>]*>(.*?)</li>#is', $m[2], $found)) {
                    $number = 0;
                    foreach ($found[1] as $item) {
                        $number++;
                        $body = self::inline($item);
                        if ($body === '') {
                            continue;
                        }
                        $items[] = ($ordered ? $number . '. ' : '- ') . $body;
                    }
                }

                return $items ? "\n\n" . implode("\n", $items) . "\n\n" : '';
            }, $text);
        }

        // что осталось от вложенных списков - просто строки с маркерами
        return self::replace('#</?(ul|ol)\b[^>]*>#i', "\n", $text);
    }

    /**
     * Таблицы: строка таблицы становится строкой с разделителями. Строку заголовков,
     * помеченную th, отделяем чертой - без неё markdown-таблицы не существует.
     */
    private static function tables(string $text): string
    {
        return (string)preg_replace_callback('#<table\b[^>]*>(.*?)</table>#is', static function (array $m): string {
            $rows = [];

            if (preg_match_all('#<tr\b[^>]*>(.*?)</tr>#is', $m[1], $found)) {
                foreach ($found[1] as $row) {
                    $cells = [];
                    $header = false;
                    if (preg_match_all('#<(t[hd])\b[^>]*>(.*?)</\1>#is', $row, $cols)) {
                        foreach ($cols[2] as $index => $cell) {
                            $cells[] = self::inline($cell);
                            if (strtolower($cols[1][$index]) === 'th') {
                                $header = true;
                            }
                        }
                    }
                    if (!array_filter($cells, static fn(string $c): bool => $c !== '')) {
                        continue;
                    }

                    $rows[] = '| ' . implode(' | ', $cells) . ' |';
                    if ($header && count($rows) === 1) {
                        $rows[] = '|' . str_repeat(' --- |', count($cells));
                    }
                }
            }

            return $rows ? "\n\n" . implode("\n", $rows) . "\n\n" : '';
        }, $text);
    }

    /**
     * Цитаты.
     */
    private static function quotes(string $text): string
    {
        return (string)preg_replace_callback('#<blockquote\b[^>]*>(.*?)</blockquote>#is', static function (array $m): string {
            $body = self::inline($m[1]);

            return $body !== '' ? "\n\n> " . $body . "\n\n" : '';
        }, $text);
    }

    /**
     * Моноширинные вставки сохраняем блоком кода: их правки и команды читают как есть.
     */
    private static function preformatted(string $text): string
    {
        return (string)preg_replace_callback('#<pre\b[^>]*>(.*?)</pre>#is', static function (array $m): string {
            $body = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8'));

            return $body !== '' ? "\n\n```\n" . $body . "\n```\n\n" : '';
        }, $text);
    }

    /**
     * Фрагмент разметки в одну строку. Мягкий перенос убираем: знак невидим, а в тексте
     * остаётся и мешает поиску.
     */
    private static function inline(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');
        $text = str_replace(["\u{00A0}", "\u{00AD}", "\n", "\r", "\t"], [' ', '', ' ', ' ', ' '], $text);

        return trim((string)preg_replace('/ {2,}/', ' ', $text));
    }

    /**
     * Пустых строк подряд не оставляем, висячий пробел в конце строки убираем.
     */
    private static function lines(string $text): string
    {
        $kept = [];

        foreach (explode("\n", str_replace("\r\n", "\n", $text)) as $line) {
            $line = rtrim($line, " \t");
            if ($line === '') {
                if (!$kept || end($kept) === '') {
                    continue;
                }
            }
            $kept[] = $line;
        }

        return implode("\n", $kept);
    }

    /**
     * Обрезка по границе абзаца с пометкой, что текст сокращён.
     */
    private static function cut(string $text, int $limit): string
    {
        if (mb_strlen($text, 'UTF-8') <= $limit) {
            return $text;
        }

        $part = mb_substr($text, 0, $limit, 'UTF-8');
        $paragraph = mb_strrpos($part, "\n\n", 0, 'UTF-8');
        if ($paragraph !== false && $paragraph > $limit / 2) {
            $part = mb_substr($part, 0, $paragraph, 'UTF-8');
        }

        return rtrim($part) . "\n\n... текст обрезан, полностью - на странице материала";
    }

    /**
     * preg_replace без null в ответ: битая кодировка не должна ронять карту.
     */
    private static function replace(string $pattern, string $replacement, string $text): string
    {
        $result = preg_replace($pattern, $replacement, $text);

        return $result === null ? $text : $result;
    }
}
