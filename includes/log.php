<?php

declare(strict_types=1);

/** Append a timestamped line to the sync log and echo it for cron output. */
function yt_log(array $config, string $message): void
{
    $line = date('Y-m-d H:i:s') . '  ' . $message . PHP_EOL;
    echo $line;

    $file = $config['log_file'] ?? '';
    if ($file === '') {
        return;
    }
    $directory = dirname($file);
    if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
        return;
    }
    file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}
