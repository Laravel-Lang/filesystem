<?php

declare(strict_types=1);

namespace LaravelLang\Filesystem;

use Closure;
use LaravelLang\Exceptions\DirectoryOperationException;
use Throwable;

use function dirname;
use function fclose;
use function flock;
use function fopen;
use function fstat;
use function is_dir;
use function is_file;
use function lstat;
use function mkdir;

/** @internal */
final class DirectoryLock
{
    protected bool $held = false;

    protected bool $clearAfterOperation = false;

    /**
     * @param  string  $lockPath  Lock file inside the directory being cleared.
     * @param  string  $cleanupPath  Lock file outside the directory being cleared.
     */
    public function __construct(
        protected DirectoryRemoval $removal,
        protected string $lockPath,
        protected string $cleanupPath,
        protected ProjectPath $paths = new ProjectPath,
    ) {}

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $operation
     * @return TResult
     */
    public function run(Closure $operation): mixed
    {
        if ($this->held) {
            return $operation();
        }

        $cleanup = $this->acquire($this->cleanupPath, LOCK_SH);

        try {
            $file       = $this->acquire($this->lockPath, LOCK_EX);
            $this->held = true;

            try {
                return $operation();
            } finally {
                $this->held = false;
                fclose($file);
            }
        } finally {
            fclose($cleanup);

            if ($this->clearAfterOperation) {
                $this->clearAfterOperation = false;
                $this->clear();
            }
        }
    }

    public function clear(): void
    {
        if ($this->held) {
            $this->clearAfterOperation = true;

            return;
        }

        $directory = dirname($this->lockPath);
        $this->paths->resolve($directory);

        if (! DirectoryRemoval::exists($directory)) {
            return;
        }

        $cleanup = $this->acquire($this->cleanupPath, LOCK_EX);

        try {
            $this->removal->remove($directory, removeFile: false);

            if (DirectoryRemoval::exists($directory)) {
                throw DirectoryOperationException::forRemoval($directory);
            }
        } finally {
            fclose($cleanup);
        }
    }

    /**
     * @param  LOCK_EX|LOCK_SH  $operation
     * @return resource
     */
    protected function acquire(string $path, int $operation)
    {
        $directory = dirname($path);
        $this->paths->resolve($directory);

        if (Filesystem::isLink($directory) || (! is_dir($directory) && ! @mkdir($directory, 0o755, true) && ! is_dir($directory))) {
            throw DirectoryOperationException::forCreation($directory);
        }

        $checked = $this->paths->resolve($path);

        if (Filesystem::isLink($path) || (DirectoryRemoval::exists($path) && ! is_file($path))) {
            throw DirectoryOperationException::forLock($path);
        }

        if (($file = @fopen($checked, 'c+b')) === false) {
            throw DirectoryOperationException::forLock($path);
        }

        try {
            if (! @flock($file, $operation) || Filesystem::isLink($directory) || Filesystem::isLink($path)) {
                throw DirectoryOperationException::forLock($path);
            }

            $opened  = fstat($file);
            $current = @lstat($this->paths->resolve($path));

            if ($opened === false || $current === false || $opened['dev'] !== $current['dev'] || $opened['ino'] !== $current['ino']) {
                throw DirectoryOperationException::forLock($path);
            }

            return $file;
        } catch (Throwable $exception) {
            fclose($file);

            throw $exception;
        }
    }
}
