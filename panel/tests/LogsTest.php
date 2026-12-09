<?php

namespace App\Tests;

use App\Service\Logs;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class LogsTest extends TestCase
{
    public function testCutsOnlyWhatIsOlderThanRetention(): void
    {
        $root = sys_get_temp_dir().'/logs-test-'.uniqid();
        mkdir("$root/logs", 0o777, true);
        $f = "$root/logs/lab.log";
        $logs = new Logs($root, 7, $this->createStub(EntityManagerInterface::class));
        $day = 86400;
        $t = 1_000_000_000;

        file_put_contents($f, "jour 0 a\njour 0 b\n");
        $this->assertSame(0, $logs->purgeFiles($t));                    // première mesure
        file_put_contents($f, "jour 3\n", \FILE_APPEND);
        $logs->purgeFiles($t + 3 * $day);
        file_put_contents($f, "jour 8\n", \FILE_APPEND);
        $this->assertSame(18, $logs->purgeFiles($t + 8 * $day));        // le jour 0 a plus de 7 jours
        $this->assertSame("jour 3\njour 8\n", file_get_contents($f));
        $logs->purgeFiles($t + 9 * $day);
        $this->assertSame("jour 3\njour 8\n", file_get_contents($f));    // jour 3 : 6 jours, gardé
        $logs->purgeFiles($t + 11 * $day);
        $this->assertSame("jour 8\n", file_get_contents($f));

        file_put_contents($f, "remplacé\n");                             // fichier recréé plus petit
        $logs->purgeFiles($t + 12 * $day);
        $logs->purgeFiles($t + 30 * $day);
        $this->assertSame('', file_get_contents($f));
    }
}
