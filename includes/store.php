<?php

declare(strict_types=1);

/** Simple JSON snapshot store. Atomic writes keep readers from seeing half a file. */
final class JsonStore
{
    public array $data;
    public bool $lastWasNew = false;
    private string $file;

    public function __construct(string $file)
    {
        $this->file = $file;
        $directory = dirname($file);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException("Cannot create data directory: $directory");
        }

        if (is_file($file)) {
            $contents = file_get_contents($file);
            $decoded = json_decode($contents ?: '', true);
            if (!is_array($decoded)) {
                throw new RuntimeException("Cannot decode snapshot: $file");
            }
            $this->data = $decoded;
        } else {
            $this->data = [
                'meta' => [
                    'schema_version' => 1,
                    'channel_id' => '',
                    'last_sync' => '',
                    'sync_count' => 0,
                ],
                'videos' => [],
                'comments' => [],
            ];
        }

        foreach (['meta', 'videos', 'comments'] as $key) {
            if (!isset($this->data[$key]) || !is_array($this->data[$key])) {
                $this->data[$key] = [];
            }
        }
    }

    public function upsertComment(array $comment): void
    {
        $id = $comment['id'];
        if ($id === '') {
            return;
        }
        $this->lastWasNew = !isset($this->data['comments'][$id]);
        $this->data['comments'][$id] = $comment;
    }

    public function setVideo(string $id, array $video): void
    {
        if ($id !== '') {
            $this->data['videos'][$id] = $video;
        }
    }

    public function save(bool $incrementSyncCount = true): void
    {
        $this->data['meta']['last_sync'] = gmdate('c');
        if ($incrementSyncCount) {
            $this->data['meta']['sync_count'] = (int) ($this->data['meta']['sync_count'] ?? 0) + 1;
        }

        $temporary = $this->file . '.tmp.' . getmypid();
        $json = json_encode(
            $this->data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        if ($json === false) {
            throw new RuntimeException('Could not encode snapshot: ' . json_last_error_msg());
        }
        if (file_put_contents($temporary, $json, LOCK_EX) === false) {
            throw new RuntimeException("Could not write temporary snapshot: $temporary");
        }
        if (!rename($temporary, $this->file)) {
            throw new RuntimeException("Could not replace snapshot: {$this->file}");
        }
    }
}
