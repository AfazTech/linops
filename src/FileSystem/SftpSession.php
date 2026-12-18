<?php
declare(strict_types=1);

namespace AfazTech\LinOps\FileSystem;

use AfazTech\LinOps\ServerConfig;
use AfazTech\LinOps\Transport\SshConnector;
use phpseclib3\Net\SFTP;

/** Dedicated authenticated connection. Operations are synchronous; use a dedicated worker. */
final class SftpSession
{
    private SFTP|SuSftpClient|null $client;

    private function __construct(SFTP|SuSftpClient $client)
    {
        $this->client = $client;
        $client->disableStatCache();
    }

    public static function open(#[\SensitiveParameter] ServerConfig $config): self
    {
        if ($config->isLocal()) throw new \InvalidArgumentException('SFTP requires SSH configuration.');
        $client = $config->suUser!==null ? SuSftpClient::open($config) : SshConnector::connectSftp($config);
        try {
            if ($client->pwd() === false) throw new \RuntimeException('SFTP initialization failed.');
            return new self($client);
        } catch (\Throwable $e) {
            $client->disconnect();
            throw $e;
        }
    }

    public function isConnected(): bool
    {
        return $this->client !== null && $this->client->isConnected();
    }

    private function connection(): SFTP|SuSftpClient
    {
        if (!$this->isConnected()) throw new \RuntimeException('SFTP session closed.');
        return $this->client;
    }

    private function parent(string $path): string
    {
        $path = DirectoryListing::path($path);
        if ($path === '/') throw new \InvalidArgumentException('Root cannot be modified.');
        $this->listDirectory(dirname($path));
        return $path;
    }

    private function existing(string $path, int $type): string
    {
        $path = $this->parent($path);
        $stat = $this->connection()->lstat($path);
        if (!is_array($stat) || ($stat['type'] ?? null) !== $type)
            throw new \RuntimeException('Unexpected file type or missing path.');
        return $path;
    }

    private function absent(string $path): string
    {
        $path = DirectoryListing::path($path);
        if ($path === '/') throw new \InvalidArgumentException('Root cannot be modified.');
        foreach ($this->listDirectory(dirname($path)) as $entry) {
            if ($entry['name'] === basename($path)) throw new \RuntimeException('Destination exists.');
        }
        return $path;
    }

    public function listDirectory(string $path): array
    {
        return DirectoryListing::sftp($this->connection(), $path);
    }

    public function readFile(string $path, int $maxBytes = 10485760): string
    {
        if ($maxBytes < 1 || $maxBytes === PHP_INT_MAX) throw new \InvalidArgumentException('Invalid limit.');
        $path = $this->existing($path, 1);
        $data = $this->connection()->get($path, false, 0, $maxBytes + 1);
        if (!is_string($data) || strlen($data) > $maxBytes) throw new \RuntimeException('Read failed or size limit exceeded.');
        return $data;
    }

    public function writeFile(string $path, string $data, bool $overwrite = false): void
    {
        $path = $overwrite ? $this->existing($path, 1) : $this->absent($path);
        if (!($this->connection() instanceof SuSftpClient ? $this->connection()->putFile($path, $data, SFTP::SOURCE_STRING, $overwrite) : $this->connection()->put($path, $data))) throw new \RuntimeException('Write failed.');
    }

    public function upload(string $localPath, string $remotePath): void
    {
        if (!is_file($localPath) || !is_readable($localPath)) throw new \InvalidArgumentException('Local file unavailable.');
        $path = $this->absent($remotePath);
        if (!($this->connection() instanceof SuSftpClient ? $this->connection()->putFile($path, $localPath, SFTP::SOURCE_LOCAL_FILE, false) : $this->connection()->put($path, $localPath, SFTP::SOURCE_LOCAL_FILE))) throw new \RuntimeException('Upload failed.');
    }

    public function download(string $remotePath, string $localPath): void
    {
        $path = $this->existing($remotePath, 1);
        $out = @fopen($localPath, 'xb');
        if ($out === false) throw new \RuntimeException('Local destination unavailable.');
        $ok = false;
        try {
            $ok = $this->connection()->get($path, $out) === true;
            if (!$ok) throw new \RuntimeException('Download failed.');
        } finally {
            fclose($out);
            if (!$ok) @unlink($localPath);
        }
    }

    public function rename(string $from, string $to): void
    {
        $from = $this->parent($from);
        $stat = $this->connection()->lstat($from);
        if (!is_array($stat) || !in_array($stat['type'] ?? null, [1, 2], true)) throw new \RuntimeException('Invalid source.');
        if (!$this->connection()->rename($from, $this->absent($to))) throw new \RuntimeException('Rename failed.');
    }

    public function copy(string $from, string $to): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'linops-');
        if ($tmp === false) throw new \RuntimeException('Cannot create temporary file.');
        try {
            $path = $this->existing($from, 1);
            if (!$this->connection()->get($path, $tmp)) throw new \RuntimeException('Copy read failed.');
            $this->upload($tmp, $to);
        } finally {
            @unlink($tmp);
        }
    }

    public function mkdir(string $path): void
    {
        if (!$this->connection()->mkdir($this->absent($path))) throw new \RuntimeException('Mkdir failed.');
    }

    public function delete(string $path): void
    {
        if (!$this->connection()->delete($this->existing($path, 1), false)) throw new \RuntimeException('Delete failed.');
    }

    public function rmdir(string $path): void
    {
        if (!$this->connection()->rmdir($this->existing($path, 2))) throw new \RuntimeException('Rmdir failed.');
    }

    public function close(): void
    {
        $client = $this->client;
        $this->client = null;
        if ($client !== null) $client->disconnect();
    }

    public function __destruct()
    {
        try { $this->close(); } catch (\Throwable) {}
    }
}
