<?php
namespace Cetera\Tests\Smoke;

use PHPUnit\Framework\TestCase;

/**
 * Правила для ИИ-агентов лежат в AGENTS.md рядом с кодом (CCTM-1627), корневой файл — индекс.
 * Проверка держит индекс в рабочем состоянии: ссылки существую, новые файлы попали в карту,
 * тексты остались короткими.
 */
final class AgentsDocsTest extends TestCase
{
    /** каталоги, где искать правила бессмысленно */
    private const SKIP_DIRS = [
        '.git', 'node_modules', 'vendor', 'build', 'tmp',
        'playwright-report', 'test-results',
    ];

    private const MAX_LINES = 60;

    public static function tearDownAfterClass(): void
    {
        self::$files = null;
    }

    /** @var string[]|null пути относительно корня репозитория */
    private static ?array $files = null;

    /** @return string[] все AGENTS.md репозитория */
    private function agentsFiles(): array
    {
        if (self::$files !== null) {
            return self::$files;
        }

        $found = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator(TEST_SRC, \FilesystemIterator::SKIP_DOTS),
                static fn($current) => !($current->isDir() && in_array($current->getBasename(), self::SKIP_DIRS, true))
            )
        );

        foreach ($it as $file) {
            if ($file->getFilename() !== 'AGENTS.md') {
                continue;
            }
            $found[] = str_replace('\\', '/', substr($file->getPathname(), strlen(TEST_SRC) + 1));
        }

        sort($found);
        self::$files = array_values($found);
        return self::$files;
    }

    private function lines(string $path): array
    {
        $text = str_replace("\r\n", "\n", (string)file_get_contents(TEST_SRC . '/' . $path));
        return explode("\n", rtrim($text, "\n"));
    }

    public function testRootIndexExists(): void
    {
        $this->assertFileExists(TEST_SRC . '/AGENTS.md', 'нет корневого AGENTS.md с картой каталогов');
        $this->assertStringStartsWith('# ', $this->lines('AGENTS.md')[0], 'файл должен начинаться с заголовка');
    }

    /** Карта каталогов не должна вести в никуда */
    public function testIndexLinksResolve(): void
    {
        preg_match_all('/\]\(([^)\s]+)\)/u', (string)file_get_contents(TEST_SRC . '/AGENTS.md'), $m);

        $links = array_filter($m[1], static fn($l) => !preg_match('#^(https?:|mailto:|//)#', $l));
        $this->assertNotEmpty($links, 'в корневом AGENTS.md нет ни одной ссылки на вложенные правила');

        foreach ($links as $link) {
            $this->assertFileExists(
                TEST_SRC . '/' . $link,
                "Корневой AGENTS.md ссылается на несуществующий файл: {$link}"
            );
        }
    }

    /** Каждый файл правил должен быть упомянут в карте каталогов */
    public function testNestedFilesAreListedInIndex(): void
    {
        $index = (string)file_get_contents(TEST_SRC . '/AGENTS.md');

        foreach ($this->agentsFiles() as $path) {
            if ($path === 'AGENTS.md') {
                continue;
            }
            $this->assertStringContainsString(
                '(' . $path . ')',
                $index,
                "Файл {$path} не попал в карту каталогов корневого AGENTS.md"
            );
        }
    }

    public function testRulesAreShort(): void
    {
        foreach ($this->agentsFiles() as $path) {
            $lines = $this->lines($path);
            $limit = $path === 'AGENTS.md' ? 90 : self::MAX_LINES;
            $this->assertLessThanOrEqual(
                $limit,
                count($lines),
                "{$path} разросся до " . count($lines) . " строк: правила должны оставаться короткими"
            );
        }
    }

    /** Один текст служит всем агентам: CLAUDE.md только ссылается на AGENTS.md */
    public function testClaudeFilePointsToAgents(): void
    {
        $path = TEST_SRC . '/CLAUDE.md';
        $this->assertFileExists($path);
        $text = (string)file_get_contents($path);

        $this->assertStringContainsString('AGENTS.md', $text, 'CLAUDE.md должен указывать на AGENTS.md');
        $this->assertLessThanOrEqual(15, count($this->lines('CLAUDE.md')), 'CLAUDE.md должен остаться ссылкой');
        $this->assertLessThan(
            strlen((string)file_get_contents(TEST_SRC . '/AGENTS.md')),
            strlen($text),
            'содержание должно жить в AGENTS.md, а не в CLAUDE.md'
        );
    }
}
