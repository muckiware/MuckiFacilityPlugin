<?php declare(strict_types=1);

namespace MuckiFacilityPlugin\tests\Migration;

use Doctrine\DBAL\Connection;
use MuckiFacilityPlugin\Migration\Migration1798300000;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;

final class Migration1798300000Test extends TestCase
{
    use KernelTestBehaviour;

    public function testCreatesTableAndIsIdempotent(): void
    {
        $connection = $this->getContainer()->get(Connection::class);

        (new Migration1798300000())->update($connection);
        (new Migration1798300000())->update($connection);

        $columns = $connection->fetchAllAssociative(
            'SELECT COLUMN_NAME, IS_NULLABLE, COLUMN_DEFAULT, CHARACTER_MAXIMUM_LENGTH, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'muwa_ssh_connection\''
        );
        $byName = array_column($columns, null, 'COLUMN_NAME');
        foreach (['id', 'name', 'host', 'port', 'username', 'private_key', 'private_key_source', 'host_key', 'host_key_fingerprint', 'custom_fields', 'created_at', 'updated_at'] as $column) {
            self::assertArrayHasKey($column, $byName, $column);
        }
        self::assertSame('22', (string) $byName['port']['COLUMN_DEFAULT']);
        self::assertSame('NO', $byName['host']['IS_NULLABLE']);
        self::assertSame('NO', $byName['username']['IS_NULLABLE']);
        self::assertSame('longtext', $byName['private_key']['DATA_TYPE']);
        self::assertSame('longtext', $byName['host_key']['DATA_TYPE']);
        self::assertSame(255, (int) $byName['host']['CHARACTER_MAXIMUM_LENGTH']);
        self::assertSame(64, (int) $byName['username']['CHARACTER_MAXIMUM_LENGTH']);
        self::assertSame(16, (int) $byName['private_key_source']['CHARACTER_MAXIMUM_LENGTH']);
    }
}
