<?php

declare(strict_types=1);

/** @return resource|null */
function mirza_cron_try_host_slot(int $maxSlots, int $waitSeconds)
{
    $dir = '/tmp/mirza-cron-slots';
    if ((!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) || !is_writable($dir)) {
        return null;
    }

    $deadline = microtime(true) + $waitSeconds;
    do {
        for ($i = 0; $i < $maxSlots; $i++) {
            $path = $dir . '/slot-' . $i . '.lock';
            $fh = @fopen($path, 'c+');
            if ($fh === false) {
                continue;
            }
            if (flock($fh, LOCK_EX | LOCK_NB)) {
                return $fh;
            }
            fclose($fh);
        }
        usleep(200000);
    } while (microtime(true) < $deadline);

    return null;
}

/** @param resource|null $slotFh */
function mirza_cron_release_host_slot($slotFh): void
{
    if ($slotFh === null || !is_resource($slotFh)) {
        return;
    }
    flock($slotFh, LOCK_UN);
    fclose($slotFh);
}
