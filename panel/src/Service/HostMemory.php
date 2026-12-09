<?php

namespace App\Service;

/** Télémétrie RAM de l'hôte macOS (lecture seule). */
final class HostMemory
{
    /** @return array{totalBytes: int, usedBytes: int} */
    public static function read(): array
    {
        return self::parse((string) shell_exec('/usr/bin/vm_stat'), (int) shell_exec('/usr/sbin/sysctl -n hw.memsize'));
    }

    // ponytail: used = active + wired + compressor, proche du « Mémoire utilisée » du Moniteur d'activité à quelques % près.
    public static function parse(string $vmStat, int $totalBytes): array
    {
        preg_match('/page size of (\d+) bytes/', $vmStat, $m);
        preg_match_all('/^"?([^:"]+)"?:\s+(\d+)\.$/m', $vmStat, $rows);
        $pages = array_combine($rows[1], array_map('intval', $rows[2]));
        $used = ($pages['Pages active'] ?? 0) + ($pages['Pages wired down'] ?? 0) + ($pages['Pages occupied by compressor'] ?? 0);

        return ['totalBytes' => $totalBytes, 'usedBytes' => $used * (int) ($m[1] ?? 16384)];
    }
}
