<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Tests;

use CaptainPbx\Modules\CaptainImport\Source\SqlDumpReader;
use PHPUnit\Framework\TestCase;

final class SqlDumpReaderTest extends TestCase
{
    public function testParsesMultiRowInsertEscapesNullAndHex(): void
    {
        $path = sys_get_temp_dir() . '/ci-sql-' . bin2hex(random_bytes(3)) . '.sql';
        file_put_contents($path, <<<'SQL'
-- comment
INSERT INTO `devices` (`id`,`tech`,`user`) VALUES ('1001','pjsip','1001'),('1002','sip',NULL);
INSERT INTO devices VALUES ('iax1','iax2','x');
INSERT INTO `sip` (`id`,`keyword`,`data`) VALUES ('1001','secret','o\'reilly'),('1001','allow',0x616263);
SQL);
        $reader = new SqlDumpReader();
        $devices = iterator_to_array($reader->rows($path, 'devices'), false);
        self::assertCount(3, $devices);
        self::assertSame('1001', $devices[0]['id']);
        self::assertNull($devices[1]['user']);
        $sip = iterator_to_array($reader->rows($path, 'sip'), false);
        self::assertSame("o'reilly", $sip[0]['data']);
        self::assertSame('abc', $sip[1]['data']);
        unlink($path);
    }

    public function testCreateTableColumnsApplyToInsertWithoutColumnList(): void
    {
        $path = $this->write(<<<'SQL'
CREATE TABLE `devices` (
  `id` varchar(20) NOT NULL DEFAULT '',
  `tech` varchar(10) NOT NULL DEFAULT '',
  `dial` varchar(255) NOT NULL DEFAULT '',
  `devicetype` varchar(5) NOT NULL DEFAULT '',
  `user` varchar(50) DEFAULT NULL,
  `description` varchar(80) DEFAULT NULL,
  `emergency_cid` varchar(100) DEFAULT NULL,
  KEY `id` (`id`)
);
INSERT INTO `devices` VALUES
('1001','pjsip','PJSIP/1001','fixed','1001','Front',NULL);
CREATE TABLE `sip` (
  `id` varchar(20) NOT NULL DEFAULT '',
  `keyword` varchar(30) NOT NULL DEFAULT '',
  `data` varchar(255) NOT NULL,
  `flags` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`,`keyword`)
);
INSERT INTO `sip` VALUES
('1001','secret','sekrit',0),
('1001','transport','0.0.0.0-udp',1);
SQL);
        $reader = new SqlDumpReader();
        $devices = iterator_to_array($reader->rows($path, 'devices'), false);
        self::assertSame('1001', $devices[0]['id']);
        self::assertSame('pjsip', $devices[0]['tech']);
        self::assertSame('1001', $devices[0]['user']);
        $sip = iterator_to_array($reader->rows($path, 'sip'), false);
        self::assertSame('1001', $sip[0]['id']);
        self::assertSame('secret', $sip[0]['keyword']);
        self::assertSame('sekrit', $sip[0]['data']);
        unlink($path);
    }

    public function testReadsGzip(): void
    {
        $path = sys_get_temp_dir() . '/ci-sql-' . bin2hex(random_bytes(3)) . '.sql.gz';
        file_put_contents($path, gzencode("INSERT INTO `cdr` (`uniqueid`,`src`) VALUES ('u1','1001');\n"));
        $rows = iterator_to_array((new SqlDumpReader())->rows($path, 'cdr'), false);
        self::assertSame('u1', $rows[0]['uniqueid']);
        unlink($path);
    }

    public function testSemicolonInsideQuotedValue(): void
    {
        $path = $this->write("INSERT INTO `users` (`id`,`name`) VALUES ('1','a;b;c');\n");
        $rows = iterator_to_array((new SqlDumpReader())->rows($path, 'users'), false);
        self::assertSame('a;b;c', $rows[0]['name']);
        unlink($path);
    }

    public function testNewlineEscape(): void
    {
        $path = $this->write("INSERT INTO `users` (`id`,`name`) VALUES ('1','a\\nb');\n");
        $rows = iterator_to_array((new SqlDumpReader())->rows($path, 'users'), false);
        self::assertSame("a\nb", $rows[0]['name']);
        unlink($path);
    }

    public function testQuotedNullIsString(): void
    {
        $path = $this->write("INSERT INTO `users` (`id`,`name`) VALUES ('1','NULL'),('2',NULL);\n");
        $rows = iterator_to_array((new SqlDumpReader())->rows($path, 'users'), false);
        self::assertSame('NULL', $rows[0]['name']);
        self::assertNull($rows[1]['name']);
        unlink($path);
    }

    public function testTwentyMegabyteInsertLine(): void
    {
        $blob = str_repeat('x', 20 * 1024 * 1024);
        $path = $this->write("INSERT INTO `users` (`id`,`name`) VALUES ('1','" . $blob . "');\n");
        $rows = iterator_to_array((new SqlDumpReader())->rows($path, 'users'), false);
        self::assertSame(20 * 1024 * 1024, strlen((string) $rows[0]['name']));
        unlink($path);
    }

    public function testExactTableNameUsersVsUsersSettings(): void
    {
        $path = $this->write(
            "INSERT INTO `users` (`id`) VALUES ('u1');\n"
            . "INSERT INTO `users_settings` (`id`,`val`) VALUES ('u1','x');\n"
            . "INSERT INTO users_settings VALUES ('u2','y');\n"
        );
        $users = iterator_to_array((new SqlDumpReader())->rows($path, 'users'), false);
        $settings = iterator_to_array((new SqlDumpReader())->rows($path, 'users_settings'), false);
        self::assertCount(1, $users);
        self::assertSame('u1', $users[0]['id']);
        self::assertCount(2, $settings);
        $both = iterator_to_array((new SqlDumpReader())->scan($path, ['users', 'users_settings']), false);
        self::assertCount(3, $both);
        unlink($path);
    }

    private function write(string $sql): string
    {
        $path = sys_get_temp_dir() . '/ci-sql-' . bin2hex(random_bytes(3)) . '.sql';
        file_put_contents($path, $sql);

        return $path;
    }
}
