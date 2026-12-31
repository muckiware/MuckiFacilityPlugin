<?php declare(strict_types=1);

namespace MuckiFacilityPlugin\tests\Migration;

use Doctrine\DBAL\Connection;
use MuckiFacilityPlugin\Migration\Migration1798300000;
use MuckiFacilityPlugin\Migration\Migration1798303600;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

final class Migration1798303600Test extends TestCase
{
    use KernelTestBehaviour;

    public function testAddsColumnsIdempotentlyAndExistingRowsAreLocal(): void
    {
        $connection = $this->getContainer()->get(Connection::class);
        (new Migration1798300000())->update($connection);

        (new Migration1798303600())->update($connection);
        (new Migration1798303600())->update($connection);

        $columns = array_column($connection->fetchAllAssociative(
            'SELECT COLUMN_NAME, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'muwa_backup_repository\''
        ), null, 'COLUMN_NAME');
        foreach (['location_type', 'ssh_connection_id', 's3_connection_id', 's3_bucket'] as $column) {
            self::assertArrayHasKey($column, $columns, $column);
        }
        self::assertSame('NO', $columns['location_type']['IS_NULLABLE']);
        self::assertSame('local', $columns['location_type']['COLUMN_DEFAULT']);

        $id = Uuid::randomBytes();
        try {
            $connection->executeStatement(
                'INSERT INTO `muwa_backup_repository` (`id`, `name`, `type`, `repository_path`, `repository_password`,'
                . ' `pre_backup_command_arguments`, `post_backup_command_arguments`, `created_at`)'
                . " VALUES (:id, 'migration-test-location', 'files', '/tmp/x', 'secret', '', '', NOW(3))",
                ['id' => $id]
            );
            self::assertSame('local', $connection->fetchOne('SELECT `location_type` FROM `muwa_backup_repository` WHERE `id` = :id', ['id' => $id]));
        } finally {
            $connection->executeStatement('DELETE FROM `muwa_backup_repository` WHERE `id` = :id', ['id' => $id]);
        }
    }

    public function testForeignKeysRestrictDeletingUsedConnections(): void
    {
        $connection = $this->getContainer()->get(Connection::class);
        (new Migration1798300000())->update($connection);
        (new Migration1798303600())->update($connection);

        foreach (['ssh_connection_id' => 'muwa_ssh_connection', 's3_connection_id' => 'muwa_s3_connection'] as $column => $table) {
            $rule = $connection->fetchOne(
                'SELECT k.DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS k'
                . ' JOIN information_schema.KEY_COLUMN_USAGE u ON u.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND u.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA'
                . ' WHERE k.CONSTRAINT_SCHEMA = DATABASE() AND u.TABLE_NAME = \'muwa_backup_repository\' AND u.COLUMN_NAME = :c AND k.REFERENCED_TABLE_NAME = :t',
                ['c' => $column, 't' => $table]
            );
            self::assertSame('RESTRICT', $rule, $column);
        }
    }
}
