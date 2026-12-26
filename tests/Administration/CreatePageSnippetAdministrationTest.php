<?php declare(strict_types=1);

namespace MuckiFacilityPlugin\tests\Administration;

use PHPUnit\Framework\TestCase;

/**
 * A missing snippet is shown as its raw key, e.g. in the notification after creating a repository.
 */
final class CreatePageSnippetAdministrationTest extends TestCase
{
    private const MODULE = __DIR__ . '/../../src/Resources/app/administration/src/module/muwa-backup-repository/';
    private const PAGE = self::MODULE . 'page/muwa-backup-repository-create/';

    public function testEverySnippetOfTheCreatePageExistsInBothLanguages(): void
    {
        $source = $this->read(self::PAGE . 'index.js') . $this->read(self::PAGE . 'muwa-backup-repository-create.html.twig');
        preg_match_all("/(?:\\\$tc?\\(\\s*|label: )'(muwa-[^']+)'/", $source, $matches);
        self::assertNotEmpty($matches[1]);

        foreach (['de-DE', 'en-GB'] as $locale) {
            $snippets = json_decode($this->read(self::MODULE . 'snippet/' . $locale . '.json'), true, 512, JSON_THROW_ON_ERROR);
            $missing = array_filter(
                array_unique($matches[1]),
                static fn (string $key): bool => !is_string(array_reduce(
                    explode('.', $key),
                    static fn (mixed $node, string $part): mixed => is_array($node) ? ($node[$part] ?? null) : null,
                    $snippets
                ))
            );

            self::assertSame([], array_values($missing), $locale);
        }
    }

    private function read(string $path): string
    {
        $content = file_get_contents($path);
        self::assertIsString($content, $path);

        return $content;
    }
}
