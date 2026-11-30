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

use MuckiFacilityPlugin\Backup\Database\DumpObjectFilter;
use MuckiFacilityPlugin\Entity\SkippedDatabaseObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DumpObjectFilterTest extends TestCase
{
    /**
     * Exact statements of the orphan objects in both fixtures (identical in MySQL 8.4 and MariaDB 10.11 dumps).
     */
    protected const ORPHAN_STATEMENTS = [
        "/*!50003 CREATE*/ /*!50017 DEFINER=`ghost`@`%`*/ /*!50003 TRIGGER `trg_orphan` BEFORE UPDATE ON `t` FOR EACH ROW SET NEW.d = 'y' */;;\n",
        "/*!50106 CREATE*/ /*!50117 DEFINER=`ghost`@`%`*/ /*!50106 EVENT `e_orphan` ON SCHEDULE EVERY 1 DAY STARTS '2026-11-29 11:11:47' ON COMPLETION NOT PRESERVE ENABLE DO SELECT 1 */ ;;\n",
        "CREATE DEFINER=`ghost`@`%` FUNCTION `f_orphan`() RETURNS int\n    DETERMINISTIC\nRETURN 1 ;;\n",
        "CREATE DEFINER=`ghost`@`%` PROCEDURE `p_orphan`()\nSELECT 1 ;;\n",
    ];

    protected string $workDir;

    protected function setUp(): void
    {
        $this->workDir = sys_get_temp_dir() . '/muwa_dump_object_filter_' . bin2hex(random_bytes(6));
        mkdir($this->workDir);
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->workDir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                unlink($this->workDir . '/' . $entry);
            }
        }
        rmdir($this->workDir);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function fixtures(): array
    {
        return [
            'mysql 8.4' => ['dump-mysql84.sql'],
            'mariadb 10.11' => ['dump-mariadb1011.sql'],
        ];
    }

    #[DataProvider('fixtures')]
    public function testRemovesOnlyOrphanObjects(string $fixture): void
    {
        $original = $this->fixture($fixture);
        $dumpFile = $this->writeDump($original);
        $objects = $this->orphanObjects();

        $removed = (new DumpObjectFilter())->remove($dumpFile, $objects);

        static::assertSame($objects, $removed);
        $result = (string) file_get_contents($dumpFile);
        static::assertStringContainsString('TRIGGER `trg_ok`', $result);
        static::assertStringNotContainsString('TRIGGER `trg_orphan`', $result);
        static::assertStringNotContainsString('PROCEDURE `p_orphan`', $result);
        static::assertStringNotContainsString('FUNCTION `f_orphan`', $result);
        static::assertStringNotContainsString('EVENT `e_orphan`', $result);
        static::assertSame($this->countLines($result, 'DELIMITER ;;'), $this->countLines($result, 'DELIMITER ;'));

        $expected = $original;
        foreach (self::ORPHAN_STATEMENTS as $statement) {
            static::assertSame(1, substr_count($original, $statement));
            $expected = str_replace($statement, '', $expected);
        }
        static::assertSame($expected, $result);
        static::assertSame([basename($dumpFile)], $this->dirEntries());
    }

    #[DataProvider('fixtures')]
    public function testCrlfLineEndingsArePreserved(string $fixture): void
    {
        $original = str_replace("\n", "\r\n", $this->fixture($fixture));
        $dumpFile = $this->writeDump($original);

        $removed = (new DumpObjectFilter())->remove($dumpFile, $this->orphanObjects());

        static::assertCount(4, $removed);
        $expected = $original;
        foreach (self::ORPHAN_STATEMENTS as $statement) {
            $expected = str_replace(str_replace("\n", "\r\n", $statement), '', $expected);
        }
        static::assertSame($expected, file_get_contents($dumpFile));
    }

    public function testLongLinesAndMissingTrailingNewlineStayUntouched(): void
    {
        $content = "-- dump\nINSERT INTO `t` VALUES ('" . str_repeat('x', 5 * 1024 * 1024) . "');";
        $dumpFile = $this->writeDump($content);

        $removed = (new DumpObjectFilter())->remove($dumpFile, $this->orphanObjects());

        static::assertSame([], $removed);
        static::assertSame(md5($content), md5_file($dumpFile));
        static::assertSame([basename($dumpFile)], $this->dirEntries());
    }

    public function testMissingTrailingNewlineAfterRemovedStatementIsKept(): void
    {
        $content = "DELIMITER ;;\nCREATE DEFINER=`ghost`@`%` PROCEDURE `p_orphan`()\nSELECT 1 ;;\nDELIMITER ;";
        $dumpFile = $this->writeDump($content);

        $removed = (new DumpObjectFilter())->remove($dumpFile, [$this->object('procedure', 'p_orphan')]);

        static::assertCount(1, $removed);
        static::assertSame("DELIMITER ;;\nDELIMITER ;", file_get_contents($dumpFile));
    }

    public function testEmptyObjectListDoesNotRewriteTheFile(): void
    {
        $dumpFile = $this->writeDump($this->fixture('dump-mysql84.sql'));
        touch($dumpFile, time() - 3600);
        clearstatcache();
        $inode = fileinode($dumpFile);
        $mtime = filemtime($dumpFile);

        $removed = (new DumpObjectFilter())->remove($dumpFile, []);

        clearstatcache();
        static::assertSame([], $removed);
        static::assertSame($inode, fileinode($dumpFile));
        static::assertSame($mtime, filemtime($dumpFile));
    }

    public function testFileWithoutMatchingStatementIsNotReplaced(): void
    {
        $original = $this->fixture('dump-mysql84.sql');
        $dumpFile = $this->writeDump($original);
        clearstatcache();
        $inode = fileinode($dumpFile);

        $removed = (new DumpObjectFilter())->remove($dumpFile, [$this->object('trigger', 'does_not_exist')]);

        clearstatcache();
        static::assertSame([], $removed);
        static::assertSame($inode, fileinode($dumpFile));
        static::assertSame($original, file_get_contents($dumpFile));
        static::assertSame([basename($dumpFile)], $this->dirEntries());
    }

    public function testTypeAndNameMustBothMatch(): void
    {
        $trigger = "/*!50003 CREATE*/ /*!50017 DEFINER=`ghost`@`%`*/ /*!50003 TRIGGER `same` BEFORE UPDATE ON `t` FOR EACH ROW SET NEW.d = 'y' */;;\n";
        $procedure = "CREATE DEFINER=`ghost`@`%` PROCEDURE `same`()\nSELECT 1 ;;\n";
        $dumpFile = $this->writeDump("DELIMITER ;;\n" . $trigger . "DELIMITER ;\nDELIMITER ;;\n" . $procedure . "DELIMITER ;\n");
        $procedureObject = $this->object('procedure', 'same');

        $removed = (new DumpObjectFilter())->remove($dumpFile, [$procedureObject, $this->object('function', 'same')]);

        static::assertSame([$procedureObject], $removed);
        static::assertSame("DELIMITER ;;\n" . $trigger . "DELIMITER ;\nDELIMITER ;;\nDELIMITER ;\n", file_get_contents($dumpFile));
    }

    public function testMentionsOutsideTheStatementHeadAreIgnored(): void
    {
        $content = "INSERT INTO `t` VALUES ('CREATE DEFINER=`ghost`@`%` PROCEDURE `p_orphan`() ;;');\n"
            . "CREATE DEFINER=`ghost`@`%` PROCEDURE `p_orphan`()\n"
            . "SELECT 1 ;;\n"
            . "DELIMITER ;;\n"
            . "/*!50003 SET @x = 'CREATE DEFINER=`ghost`@`%` PROCEDURE `p_orphan`()' */ ;;\n"
            . "/*!50003 SET @y = '/*!50003 CREATE*/ /*!50003 TRIGGER `trg_orphan`' */ ;;\n"
            . "/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`%`*/ /*!50003 TRIGGER `trg_ok` BEFORE INSERT ON `t` FOR EACH ROW SET NEW.d = 'TRIGGER `trg_orphan`' */;;\n"
            . "CREATE DEFINER=`root`@`%` PROCEDURE `p_ok`()\n"
            . "-- PROCEDURE `p_orphan`\n"
            . "CREATE DEFINER=`ghost`@`%` PROCEDURE `p_orphan`()\n"
            . "SELECT 1 ;;\n"
            . "DELIMITER ;\n";
        $dumpFile = $this->writeDump($content);

        $removed = (new DumpObjectFilter())->remove($dumpFile, [
            $this->object('procedure', 'p_orphan'),
            $this->object('trigger', 'trg_orphan'),
        ]);

        static::assertSame([], $removed);
        static::assertSame($content, file_get_contents($dumpFile));
    }

    public function testBacktickQuotedNamesAreUnquoted(): void
    {
        $dumpFile = $this->writeDump("DELIMITER ;;\nCREATE DEFINER=`gh``ost`@`%` FUNCTION `we``ird`() RETURNS int\nRETURN 1 ;;\nDELIMITER ;\n");
        $object = $this->object('function', 'we`ird');

        $removed = (new DumpObjectFilter())->remove($dumpFile, [$object]);

        static::assertSame([$object], $removed);
        static::assertSame("DELIMITER ;;\nDELIMITER ;\n", file_get_contents($dumpFile));
    }

    public function testEachRemovedObjectIsReturnedOnceInInputOrder(): void
    {
        $dumpFile = $this->writeDump($this->fixture('dump-mysql84.sql'));
        $procedure = $this->object('procedure', 'p_orphan');
        $trigger = $this->object('trigger', 'trg_orphan');

        $removed = (new DumpObjectFilter())->remove($dumpFile, [
            $procedure,
            $this->object('view', 'v_ok'),
            $trigger,
            $this->object('procedure', 'p_orphan'),
        ]);

        static::assertSame([$procedure, $trigger], $removed);
    }

    public function testUnterminatedDelimiterBlockAtEndOfFileIsKept(): void
    {
        $content = "INSERT INTO `t` VALUES (1);\nDELIMITER ;;\nCREATE DEFINER=`ghost`@`%` PROCEDURE `p_orphan`()\nSELECT 1\n";
        $dumpFile = $this->writeDump($content);

        $removed = (new DumpObjectFilter())->remove($dumpFile, [$this->object('procedure', 'p_orphan')]);

        static::assertSame([], $removed);
        static::assertSame($content, file_get_contents($dumpFile));
    }

    public function testUnterminatedStatementBeforeBlockEndIsKept(): void
    {
        $content = "DELIMITER ;;\nCREATE DEFINER=`ghost`@`%` PROCEDURE `p_orphan`()\nSELECT 1\nDELIMITER ;\n"
            . "DELIMITER ;;\nCREATE DEFINER=`ghost`@`%` FUNCTION `f_orphan`() RETURNS int\nRETURN 1 ;;\nDELIMITER ;\n";
        $dumpFile = $this->writeDump($content);
        $function = $this->object('function', 'f_orphan');

        $removed = (new DumpObjectFilter())->remove($dumpFile, [$this->object('procedure', 'p_orphan'), $function]);

        static::assertSame([$function], $removed);
        static::assertSame(
            "DELIMITER ;;\nCREATE DEFINER=`ghost`@`%` PROCEDURE `p_orphan`()\nSELECT 1\nDELIMITER ;\nDELIMITER ;;\nDELIMITER ;\n",
            file_get_contents($dumpFile)
        );
    }

    public function testDelimiterInsideStringOfRemovedProcedureDoesNotEndTheStatement(): void
    {
        $rest = "DELIMITER ;\nCREATE TABLE `x` (`id` int);\nINSERT INTO `x` VALUES (1,'a;;');\n";
        $dumpFile = $this->writeDump(
            "DELIMITER ;;\nCREATE DEFINER=`ghost`@`%` PROCEDURE `p_orphan`()\nBEGIN\nSELECT 'a;;\nb';\nEND ;;\n" . $rest
        );
        $object = $this->object('procedure', 'p_orphan');

        $removed = (new DumpObjectFilter())->remove($dumpFile, [$object]);

        static::assertSame([$object], $removed);
        static::assertSame("DELIMITER ;;\n" . $rest, file_get_contents($dumpFile));
    }

    public function testDelimiterInsideStringOfRemovedTriggerDoesNotEndTheStatement(): void
    {
        $rest = "DELIMITER ;\nINSERT INTO `t` VALUES (1);\n";
        $dumpFile = $this->writeDump(
            "DELIMITER ;;\n/*!50003 CREATE*/ /*!50017 DEFINER=`ghost`@`%`*/ /*!50003 TRIGGER `trg_orphan` BEFORE UPDATE ON `t` "
            . "FOR EACH ROW SET NEW.d = 'x;;\ny' */;;\n" . $rest
        );
        $object = $this->object('trigger', 'trg_orphan');

        $removed = (new DumpObjectFilter())->remove($dumpFile, [$object]);

        static::assertSame([$object], $removed);
        static::assertSame("DELIMITER ;;\n" . $rest, file_get_contents($dumpFile));
    }

    public function testDelimiterInsideCommentsAndEscapedQuotesDoesNotEndTheStatement(): void
    {
        $rest = "DELIMITER ;\nINSERT INTO `t` VALUES (1);\n";
        $dumpFile = $this->writeDump(
            "DELIMITER ;;\nCREATE DEFINER=`ghost`@`%` PROCEDURE `p_orphan`()\nBEGIN\n"
            . "-- comment ;;\n"
            . "# note ;;\n"
            . "/* block ;;\n*/\n"
            . "SELECT 'it\\'s;;\nok', 'a''b;;\nc', \"q\"\";;\nx\", `col;;\n`;\n"
            . "END ;;\n" . $rest
        );
        $object = $this->object('procedure', 'p_orphan');

        $removed = (new DumpObjectFilter())->remove($dumpFile, [$object]);

        static::assertSame([$object], $removed);
        static::assertSame("DELIMITER ;;\n" . $rest, file_get_contents($dumpFile));
    }

    public function testKeptProcedureWithDelimiterInsideStringStaysByteIdentical(): void
    {
        $content = "DELIMITER ;;\nCREATE DEFINER=`root`@`%` PROCEDURE `p_ok`()\nBEGIN\nSELECT 'a;;\n"
            . "CREATE DEFINER=`ghost`@`%` PROCEDURE `p_orphan`()\nb;;\n';\nEND ;;\nDELIMITER ;\nINSERT INTO `t` VALUES (1);\n";
        $dumpFile = $this->writeDump($content);

        $removed = (new DumpObjectFilter())->remove($dumpFile, [$this->object('procedure', 'p_orphan')]);

        static::assertSame([], $removed);
        static::assertSame($content, file_get_contents($dumpFile));
    }

    public function testCandidateWithDelimiterInTheMiddleOfALineIsKept(): void
    {
        $content = "DELIMITER ;;\nCREATE DEFINER=`ghost`@`%` PROCEDURE `p_orphan`()\nSELECT 1;; SELECT 2 ;;\nDELIMITER ;\n";
        $dumpFile = $this->writeDump($content);

        $removed = (new DumpObjectFilter())->remove($dumpFile, [$this->object('procedure', 'p_orphan')]);

        static::assertSame([], $removed);
        static::assertSame($content, file_get_contents($dumpFile));
    }

    public function testNoBackslashEscapesEventDoesNotSwallowTheFollowingEventOfTheSameBlock(): void
    {
        $orphan = "/*!50106 CREATE*/ /*!50117 DEFINER=`ghost`@`%`*/ /*!50106 EVENT `e_orphan` ON SCHEDULE EVERY 1 DAY "
            . "STARTS '2026-11-29 11:11:47' ON COMPLETION NOT PRESERVE ENABLE DO SELECT 'C:\\' */ ;;\n";
        $before = "/*!50106 SET @save_time_zone= @@TIME_ZONE */ ;\n"
            . "DELIMITER ;;\n"
            . "/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;;\n"
            . "/*!50003 SET sql_mode              = 'NO_BACKSLASH_ESCAPES' */ ;;\n";
        $after = "/*!50003 SET sql_mode              = @saved_sql_mode */ ;;\n"
            . "/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;;\n"
            . "/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES' */ ;;\n"
            . "/*!50106 CREATE*/ /*!50117 DEFINER=`root`@`%`*/ /*!50106 EVENT `e_good` ON SCHEDULE EVERY 1 DAY "
            . "STARTS '2026-11-29 11:11:47' ON COMPLETION NOT PRESERVE ENABLE DO SELECT ('a\\'b') */ ;;\n"
            . "/*!50003 SET sql_mode              = @saved_sql_mode */ ;;\n"
            . "DELIMITER ;\n"
            . "/*!50106 SET TIME_ZONE= @save_time_zone */ ;\n";
        $dumpFile = $this->writeDump($before . $orphan . $after);
        $object = $this->object('event', 'e_orphan');

        $removed = (new DumpObjectFilter())->remove($dumpFile, [$object]);

        static::assertSame([$object], $removed);
        static::assertSame($before . $after, file_get_contents($dumpFile));
    }

    public function testNoBackslashEscapesModeBeforeTheBlockAppliesToARoutine(): void
    {
        $before = "/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;\n"
            . "/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES' */ ;\n"
            . "DELIMITER ;;\n";
        $after = "DELIMITER ;\n"
            . "/*!50003 SET sql_mode              = @saved_sql_mode */ ;\n"
            . "DELIMITER ;;\nCREATE DEFINER=`root`@`%` PROCEDURE `p_ok`()\nSELECT 'it\\'s;;\nok' ;;\nDELIMITER ;\n";
        $dumpFile = $this->writeDump(
            $before . "CREATE DEFINER=`ghost`@`%` PROCEDURE `p_orphan`()\nSELECT 'C:\\' ;;\n" . $after
        );
        $object = $this->object('procedure', 'p_orphan');

        $removed = (new DumpObjectFilter())->remove($dumpFile, [$object]);

        static::assertSame([$object], $removed);
        static::assertSame($before . $after, file_get_contents($dumpFile));
    }

    public function testCandidateSpanningAnotherStatementHeadIsKept(): void
    {
        // the backslash mode is unknown here (e.g. a server default): the orphan's statement would swallow the
        // following lines up to the next ";;" outside of quotes, which contain further statement heads
        $content = "DELIMITER ;;\n"
            . "/*!50106 CREATE*/ /*!50117 DEFINER=`ghost`@`%`*/ /*!50106 EVENT `e_orphan` ON SCHEDULE EVERY 1 DAY "
            . "DO SELECT 'C:\\' */ ;;\n"
            . "/*!50003 SET time_zone             = 'SYSTEM' */ ;;\n"
            . "/*!50106 CREATE*/ /*!50117 DEFINER=`root`@`%`*/ /*!50106 EVENT `e_good` ON SCHEDULE EVERY 1 DAY "
            . "DO SELECT 'a\\'b' */ ;;\n"
            . "DELIMITER ;\n";
        $dumpFile = $this->writeDump($content);

        $removed = (new DumpObjectFilter())->remove($dumpFile, [$this->object('event', 'e_orphan')]);

        static::assertSame([], $removed);
        static::assertSame($content, file_get_contents($dumpFile));
    }

    public function testCandidateSpanningARoutineHeadIsKept(): void
    {
        $content = "DELIMITER ;;\n"
            . "CREATE DEFINER=`ghost`@`%` PROCEDURE `p_orphan`()\nSELECT 'C:\\' ;;\n"
            . "CREATE DEFINER=`root`@`%` FUNCTION `f_ok`() RETURNS varchar(3)\nRETURN 'a\\'b' ;;\n"
            . "DELIMITER ;\n";
        $dumpFile = $this->writeDump($content);

        $removed = (new DumpObjectFilter())->remove($dumpFile, [$this->object('procedure', 'p_orphan')]);

        static::assertSame([], $removed);
        static::assertSame($content, file_get_contents($dumpFile));
    }

    public function testWarningConvertedToExceptionLeavesNoTempFileAndKeepsTheOriginal(): void
    {
        $original = $this->fixture('dump-mysql84.sql');
        $dumpFile = $this->writeDump($original);
        $impossibleTarget = $this->workDir . '/missing/dir/dump.sql';
        $filter = new class($impossibleTarget) extends DumpObjectFilter {
            public function __construct(protected string $impossibleTarget)
            {
            }

            protected function moveFile(string $from, string $to): bool
            {
                return rename($from, $this->impossibleTarget);
            }
        };

        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            $filter->remove($dumpFile, $this->orphanObjects());
            static::fail('Expected a RuntimeException');
        } catch (\RuntimeException $exception) {
            static::assertInstanceOf(\ErrorException::class, $exception->getPrevious());
        } finally {
            restore_error_handler();
        }

        static::assertSame($original, file_get_contents($dumpFile));
        static::assertSame([basename($dumpFile)], $this->dirEntries());
    }

    public function testMissingFileThrowsRuntimeException(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not readable');

        (new DumpObjectFilter())->remove($this->workDir . '/missing.sql', $this->orphanObjects());
    }

    /**
     * @return array<int, SkippedDatabaseObject>
     */
    protected function orphanObjects(): array
    {
        return [
            $this->object(SkippedDatabaseObject::TYPE_TRIGGER, 'trg_orphan'),
            $this->object(SkippedDatabaseObject::TYPE_PROCEDURE, 'p_orphan'),
            $this->object(SkippedDatabaseObject::TYPE_FUNCTION, 'f_orphan'),
            $this->object(SkippedDatabaseObject::TYPE_EVENT, 'e_orphan'),
        ];
    }

    protected function object(string $type, string $name): SkippedDatabaseObject
    {
        return new SkippedDatabaseObject($type, $name, 1449, 'definer missing');
    }

    protected function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__ . '/_fixtures/' . $name);
    }

    protected function writeDump(string $content): string
    {
        $file = $this->workDir . '/dump.sql';
        file_put_contents($file, $content);

        return $file;
    }

    protected function countLines(string $content, string $line): int
    {
        return count(array_keys(preg_split('/\r?\n/', $content) ?: [], $line, true));
    }

    /**
     * @return array<int, string>
     */
    protected function dirEntries(): array
    {
        return array_values(array_diff(scandir($this->workDir) ?: [], ['.', '..']));
    }
}
