<?php

declare(strict_types=1);

namespace Lack\MailAutomation\Contact;

use Phore\ObjectStore\ObjectStore;
use Phore\ObjectStore\Type\ObjectStoreObject;

/**
 * Contact-scoped object storage with an in-memory write overlay.
 *
 * Only the automation engine commits changes. Paths are relative to the
 * immutable UID, never to an email address. No object inventory in CardDAV.
 */
final class ContactStorage
{
    /** @var array<string,?string> */
    private array $changes = [];
    private readonly string $prefix;
    private ?ObjectStore $backend = null;
    private bool $closed = false;

    public function __construct(private readonly ObjectStore|\Closure $store, string $uid)
    {
        // Encode arbitrary vCard UIDs into a single, safe path component.
        $this->prefix = 'contacts/uid-' . hash('sha256', $uid) . '/';
    }

    /**
     * List relative object names, including staged writes and deletions.
     *
     * @return list<string>
     * @example $files = $contact->getStorage()->files();
     * @see self::read()
     */
    public function files(): array
    {
        $this->assertOpen();
        $files = [];
        $this->backend()->walk(function (ObjectStoreObject $object) use (&$files): bool {
            $id = $object->getObjectId();
            if (str_starts_with($id, $this->prefix)) {
                $name = substr($id, strlen($this->prefix));
                $this->key($name);
                $files[$name] = true;
            }
            return true;
        });
        foreach ($this->changes as $name => $bytes) {
            if ($bytes === null) {
                unset($files[$name]);
            } else {
                $files[$name] = true;
            }
        }
        $names = array_keys($files);
        sort($names);
        return $names;
    }

    /** @example $contact->getStorage()->exists('cv.pdf'); @see self::read() */
    public function exists(string $name): bool
    {
        $key = $this->key($name);
        return array_key_exists($name, $this->changes)
            ? $this->changes[$name] !== null : $this->backend()->has($key);
    }

    /** @example $pdf = $contact->getStorage()->read('cv.pdf'); @see self::write() */
    public function read(string $name): string
    {
        $key = $this->key($name);
        if (array_key_exists($name, $this->changes)) {
            return $this->changes[$name]
                ?? throw new \OutOfBoundsException('Contact object deleted: ' . $name);
        }
        return $this->backend()->object($key)->get();
    }

    /** Stage object bytes. @example $contact->getStorage()->write('cv.pdf', $pdf); @see self::read() */
    public function write(string $name, string $bytes): void
    {
        $this->key($name);
        $this->changes[$name] = $bytes;
    }

    /** Stage deletion. @example $contact->getStorage()->delete('old-cv.pdf'); @see self::write() */
    public function delete(string $name): void
    {
        $this->key($name);
        $this->changes[$name] = null;
    }

    /** @internal Count staged changes without exposing personal file names. */
    public function changeCount(): int
    {
        return count($this->changes);
    }

    /** @internal Commit only after successful action processing. */
    public function commit(): void
    {
        $this->assertOpen();
        foreach ($this->changes as $name => $bytes) {
            $object = $this->backend()->object($this->key($name));
            if ($bytes !== null) {
                $object->put($bytes);
            } elseif ($object->exists()) {
                $object->remove();
            }
        }
        $this->changes = [];
    }

    /** @internal Prevent retained contact references from mutating a later turn. */
    public function close(): void
    {
        $this->changes = [];
        $this->closed = true;
    }

    private function backend(): ObjectStore
    {
        return $this->backend ??= ($this->store instanceof \Closure ? ($this->store)() : $this->store);
    }

    private function assertOpen(): void
    {
        if ($this->closed) {
            throw new \LogicException('Contact storage is outside the active unit of work.');
        }
    }

    private function key(string $name): string
    {
        $this->assertOpen();
        if ($name === '' || strlen($name) > 512 || str_contains($name, '\\')
            || preg_match('/[:\x00-\x1f\x7f]/', $name)) {
            throw new \InvalidArgumentException('Invalid contact object name.');
        }
        foreach (explode('/', $name) as $part) {
            if ($part === '' || $part === '.' || $part === '..' || str_ends_with($part, '.~META~')) {
                throw new \InvalidArgumentException('Invalid contact object path.');
            }
        }
        return $this->prefix . $name;
    }
}
