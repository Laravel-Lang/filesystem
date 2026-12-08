<?php

declare(strict_types=1);

namespace LaravelLang\Filesystem;

use FilesystemIterator;
use Illuminate\Filesystem\Filesystem as BaseFilesystem;
use LaravelLang\Exceptions\DirectoryOperationException;
use UnexpectedValueException;

use function clearstatcache;
use function dirname;
use function lstat;
use function rmdir;

/** @internal */
readonly class DirectoryRemoval
{
    public function __construct(
        protected BaseFilesystem $filesystem,
        protected ProjectPath $paths = new ProjectPath,
    ) {}

    /** @phpstan-impure */
    public static function exists(string $path): bool
    {
        clearstatcache(true, $path);

        return @lstat($path) !== false;
    }

    public function validate(string $path, ?string $within = null): void
    {
        if ($this->check($path, $within) && $this->filesystem->isDirectory($path)) {
            foreach ($this->entries($path) as $entryPath => $_entry) {
                $this->validate($entryPath, $within);
            }
        }
    }

    public function remove(string $path, bool $removeFile, ?string $within = null): void
    {
        $this->validate($path, $within);
        $this->removeChecked($path, $removeFile, $within);
    }

    protected function removeChecked(string $path, bool $removeFile, ?string $within): void
    {
        if (! $this->check($path, $within)) {
            $this->removeLink($path, $within);

            return;
        }

        if (! $this->filesystem->isDirectory($path)) {
            if ($removeFile) {
                $this->filesystem->delete($path);
            }

            return;
        }

        $entries = $this->entries($path);

        foreach ($entries as $entryPath => $_entry) {
            $this->removeChecked($entryPath, true, $within);
        }

        unset($entries);

        if ($this->check($path, $within)) {
            @rmdir($path);
        }
    }

    public function removeLink(string $path, ?string $within = null): void
    {
        if (! $this->check($path, $within) && ! $this->filesystem->delete($path) && ! $this->check($path, $within)) {
            // Windows removes directory symlinks and junctions with rmdir().
            @rmdir($path);
        }
    }

    protected function entries(string $path): FilesystemIterator
    {
        try {
            return new FilesystemIterator($path);
        } catch (UnexpectedValueException) {
            throw DirectoryOperationException::forRemoval($path);
        }
    }

    /**
     * Return false for a link whose entry can be removed without following it.
     *
     * @phpstan-impure
     */
    protected function check(string $path, ?string $within): bool
    {
        $this->paths->resolve($path);

        if (Filesystem::isLink($path)) {
            $this->paths->resolve(dirname($path), $within);

            return false;
        }

        $this->paths->resolve($path, $within);

        return true;
    }
}
