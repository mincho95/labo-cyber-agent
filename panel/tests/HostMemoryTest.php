<?php

namespace App\Tests;

use App\Service\HostMemory;
use PHPUnit\Framework\TestCase;

final class HostMemoryTest extends TestCase
{
    public function testParseVmStat(): void
    {
        $vmStat = <<<TXT
            Mach Virtual Memory Statistics: (page size of 16384 bytes)
            Pages free:                                   100.
            Pages active:                                 10.
            Pages wired down:                             20.
            "Translation faults":                     3861632029.
            Pages occupied by compressor:                 5.
            TXT;

        self::assertSame(['totalBytes' => 64, 'usedBytes' => 35 * 16384], HostMemory::parse($vmStat, 64));
    }
}
