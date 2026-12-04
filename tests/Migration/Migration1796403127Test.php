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
namespace MuckiFacilityPlugin\tests\Migration;

use Doctrine\DBAL\Connection;
use MuckiFacilityPlugin\Migration\Migration1796403127;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Repositories from before 0.12.1 (and repositories written without the field) have
 * exclude_patterns = NULL; the administration reads the column as a list.
 */
final class Migration1796403127Test extends TestCase
{
    use KernelTestBehaviour;
    use DatabaseTransactionBehaviour;

    public function testNullExcludePatternsBecomeAnEmptyList(): void
    {
        $connection = $this->getContainer()->get(Connection::class);
        $nullId = $this->insertRepository($connection, null);
        $keptId = $this->insertRepository($connection, '["/host/var/lib/docker"]');

        (new Migration1796403127())->update($connection);

        self::assertSame([], $this->excludePatterns($connection, $nullId));
        self::assertSame(['/host/var/lib/docker'], $this->excludePatterns($connection, $keptId));
    }

    public function testMigrationIsIdempotent(): void
    {
        $connection = $this->getContainer()->get(Connection::class);
        $id = $this->insertRepository($connection, null);

        (new Migration1796403127())->update($connection);
        (new Migration1796403127())->update($connection);

        self::assertSame([], $this->excludePatterns($connection, $id));
    }

    private function insertRepository(Connection $connection, ?string $excludePatterns): string
    {
        $id = Uuid::randomBytes();
        $connection->executeStatement(
            'INSERT INTO `muwa_backup_repository` (`id`, `name`, `type`, `repository_path`, `repository_password`,'
            . ' `pre_backup_command_arguments`, `post_backup_command_arguments`, `exclude_patterns`, `created_at`)'
            . " VALUES (:id, 'migration-test', 'files', '/tmp/migration-test', 'secret', '', '', :patterns, NOW(3))",
            ['id' => $id, 'patterns' => $excludePatterns]
        );

        return $id;
    }

    /** @return mixed */
    private function excludePatterns(Connection $connection, string $id): mixed
    {
        $value = $connection->fetchOne('SELECT `exclude_patterns` FROM `muwa_backup_repository` WHERE `id` = :id', ['id' => $id]);
        self::assertIsString($value);

        return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    }
}
