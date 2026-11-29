<?php declare(strict_types=1);
/**
 * MuckiFacilityPlugin
 *
 * @category   SW6 Plugin
 * @package    MuckiFacility
 * @copyright  Copyright (c) 2024-2026 by Muckiware
 * @license    MIT
 * @author     Muckiware
 *
 */
namespace MuckiFacilityPlugin\Tests\Backup\Database;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Spatie\DbDumper\Databases\MySql;

use MuckiFacilityPlugin\Backup\Database\MuwaMySql;

class MuwaMySqlTest extends TestCase
{
    public function testWithoutIgnoredObjectsContentIsIdenticalToSpatie(): void
    {
        $spatie = MySql::create()->setUserName('u')->setPassword('p')->setHost('h');
        $muwa = MuwaMySql::create()->setUserName('u')->setPassword('p')->setHost('h');

        static::assertInstanceOf(MuwaMySql::class, $muwa);
        static::assertSame($spatie->getContentsOfCredentialsFile(), $muwa->getContentsOfCredentialsFile());
    }

    public function testIgnoredObjectsAreAppendedAsMysqldumpGroup(): void
    {
        $muwa = MuwaMySql::create()->setUserName('u')->setPassword('p')->setHost('h');
        $muwa->setIgnoredObjects('db', ['frontend', 'we`ird name$-ä']);

        static::assertStringEndsWith(
            PHP_EOL . '[mysqldump]' . PHP_EOL . 'ignore-table = "db.frontend"' . PHP_EOL . 'ignore-table = "db.we`ird name$-ä"',
            $muwa->getContentsOfCredentialsFile()
        );
    }

    public function testEmptyListResetsToNoBlock(): void
    {
        $spatie = MySql::create()->setUserName('u')->setPassword('p')->setHost('h');
        $muwa = MuwaMySql::create()->setUserName('u')->setPassword('p')->setHost('h');
        $muwa->setIgnoredObjects('db', ['a']);
        $muwa->setIgnoredObjects('db', []);

        static::assertSame($spatie->getContentsOfCredentialsFile(), $muwa->getContentsOfCredentialsFile());
    }

    #[DataProvider('backslashNames')]
    public function testBackslashesAreEscaped(string $name, string $expectedLine): void
    {
        $muwa = MuwaMySql::create()->setUserName('u')->setPassword('p')->setHost('h');
        $muwa->setIgnoredObjects('db', [$name]);

        static::assertStringEndsWith(PHP_EOL . '[mysqldump]' . PHP_EOL . $expectedLine, $muwa->getContentsOfCredentialsFile());
    }

    public function testBackslashesInDatabaseNameAreEscaped(): void
    {
        $muwa = MuwaMySql::create()->setUserName('u')->setPassword('p')->setHost('h');
        $muwa->setIgnoredObjects('d\\b', ['v']);

        static::assertStringEndsWith('ignore-table = "d\\\\b.v"', $muwa->getContentsOfCredentialsFile());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function backslashNames(): array
    {
        return [
            'backslash n' => ['a\\nb', 'ignore-table = "db.a\\\\nb"'],
            'double backslash' => ['a\\\\b', 'ignore-table = "db.a\\\\\\\\b"'],
            'trailing backslash' => ['a\\', 'ignore-table = "db.a\\\\"'],
        ];
    }

    #[DataProvider('unsafeNames')]
    public function testUnsafeNamesAreRejected(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MuwaMySql::create()->setIgnoredObjects('db', ['ok', $name]);
    }

    #[DataProvider('unsafeNames')]
    public function testUnsafeDatabaseNameIsRejected(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MuwaMySql::create()->setIgnoredObjects($name, ['ok']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafeNames(): array
    {
        return [
            'newline' => ["a\nb"],
            'carriage return' => ["a\rb"],
            'nul' => ["a\0b"],
            'double quote' => ['a"b'],
        ];
    }
}
