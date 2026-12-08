<?php

declare(strict_types=1);

namespace LaravelLang\Filesystem;

use ErrorException;
use Illuminate\Filesystem\Filesystem;
use LaravelLang\Exceptions\FileWriteException;

use function basename;
use function bin2hex;
use function chmod;
use function clearstatcache;
use function dirname;
use function fclose;
use function fileperms;
use function fopen;
use function is_file;
use function is_link;
use function is_string;
use function lstat;
use function random_bytes;
use function realpath;
use function rename;
use function rtrim;
use function strcasecmp;
use function strlen;
use function umask;

/** @internal */
readonly class FileWriter
{
    public function __construct(
        protected Filesystem $filesystem,
        protected ?ProjectPath $paths = null,
    ) {}

    public function write(string $path, string $content): void
    {
        clearstatcache(true);

        $this->paths?->resolve($path);
        $directory = realpath($this->paths?->resolve(dirname($path)) ?? dirname($path));
        $temporary = null;

        try {
            if ($directory === false || is_link($path) || (@lstat($path) !== false && ! is_file($path))) {
                throw FileWriteException::forPath($path);
            }

            $temporary = static::createTemporaryFile($directory, $this->paths);

            if ($temporary === false || $this->filesystem->put($this->paths?->resolve($temporary) ?? $temporary, $content) !== strlen($content)) {
                throw FileWriteException::forPath($path);
            }

            clearstatcache(true, $path);

            $requested = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . basename($path);
            $target    = realpath($path) ?: $requested;
            $matches   = PHP_OS_FAMILY === 'Windows' ? strcasecmp($target, $requested) === 0 : $target === $requested;

            if (! $matches || is_link($path)) {
                throw FileWriteException::forPath($path);
            }

            $this->paths?->resolve($target);
            $this->paths?->resolve($temporary, $directory);
            $permissions = is_file($target) ? @fileperms($target) : 0o666 & ~umask();

            if ($permissions === false || (PHP_OS_FAMILY !== 'Windows' && ! @chmod($temporary, $permissions & 0o777))) {
                throw FileWriteException::forPath($path);
            }

            $this->paths?->resolve($path);
            $this->paths?->resolve($temporary, $directory);

            if (realpath(dirname($path)) !== $directory || ! @rename($temporary, $target)) {
                throw FileWriteException::forPath($path);
            }

            $temporary = null;
        } catch (ErrorException $exception) {
            throw FileWriteException::forPath($path, $exception);
        } finally {
            if (is_string($temporary)) {
                $this->paths?->resolve($temporary, $directory ?: null);
                $this->filesystem->delete($temporary);
            }
        }
    }

    public static function createTemporaryFile(string $directory, ?ProjectPath $paths = null): false|string
    {
        $directory = $paths?->resolve($directory) ?? $directory;
        $path      = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.mona-' . bin2hex(random_bytes(16)) . '.tmp';
        $paths?->resolve($path, $directory);
        $file = @fopen($path, 'xb');

        if ($file === false) {
            return false;
        }

        fclose($file);

        $paths?->resolve($path, $directory);

        if (PHP_OS_FAMILY !== 'Windows' && ! @chmod($path, 0o600)) {
            $paths?->resolve($path, $directory);
            (new Filesystem)->delete($path);

            return false;
        }

        return $path;
    }
}
