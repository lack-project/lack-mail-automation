<?php

declare(strict_types=1);

namespace Lack\MailAutomation\Contact;

/**
 * @internal Isolated local workspace for the existing AI filesystem and PDF
 * tools. Only one agent namespace is materialized; the rest of the contact
 * store, including internal documents, remains inaccessible to those tools.
 */
final class ContactWorkspace
{
    public readonly string $path;
    private array $original = [];

    public function __construct(private ContactStorage $storage, private string $prefix)
    {
        $this->path = sys_get_temp_dir() . '/lack-contact-' . bin2hex(random_bytes(16));
        if (!mkdir($this->path, 0700)) {
            throw new \RuntimeException('Cannot create temporary contact workspace.');
        }
        try {
            $total = 0;
            foreach ($storage->files() as $name) {
                if (!str_starts_with($name, $prefix)) {
                    continue;
                }
                $relative = substr($name, strlen($prefix));
                $bytes = $storage->read($name);
                $total += strlen($bytes);
                if ($total > 100_000_000) {
                    throw new \RuntimeException('Contact agent workspace exceeds 100 MB.');
                }
                $file = $this->path . '/' . $relative;
                if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0700, true)) {
                    throw new \RuntimeException('Cannot create workspace directory.');
                }
                if (file_put_contents($file, $bytes) !== strlen($bytes) || !chmod($file, 0600)) {
                    throw new \RuntimeException('Cannot materialize contact workspace object.');
                }
                $this->original[$relative] = hash('sha256', $bytes);
            }
        } catch (\Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    /** Stage only changed objects; unchanged files are not rewritten. */
    public function stage(): void
    {
        $remaining = $this->original;
        foreach ($this->entries() as $entry) {
            if ($entry->isLink()) {
                throw new \RuntimeException('Symlinks are not allowed in contact workspaces.');
            }
            if (!$entry->isFile()) {
                continue;
            }
            $name = substr($entry->getPathname(), strlen($this->path) + 1);
            $hash = hash_file('sha256', $entry->getPathname());
            if ($hash === false) {
                throw new \RuntimeException('Cannot hash workspace object.');
            }
            if (($this->original[$name] ?? null) !== $hash) {
                $bytes = file_get_contents($entry->getPathname());
                if ($bytes === false) {
                    throw new \RuntimeException('Cannot read staged workspace object.');
                }
                $this->storage->write($this->prefix . $name, $bytes);
            }
            unset($remaining[$name]);
        }
        foreach (array_keys($remaining) as $name) {
            $this->storage->delete($this->prefix . $name);
        }
    }

    public function close(): void
    {
        foreach ($this->entries() as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($this->path);
    }

    private function entries(): \RecursiveIteratorIterator
    {
        return new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
    }
}
