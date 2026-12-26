<?php

namespace App\Monitoring;

/**
 * Free and total space of the filesystem a path is on (P04). Its own class so tests can say how full the disk is.
 */
class DiskUsage
{
    /**
     * @return array{free: int, total: int}|null Null when the system won't say.
     */
    public function of(string $path): ?array
    {
        $free = @disk_free_space($path);
        $total = @disk_total_space($path);

        if ($free === false || $total === false || $total <= 0) {
            return null;
        }

        return ['free' => (int) $free, 'total' => (int) $total];
    }
}
