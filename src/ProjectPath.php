<?php

declare(strict_types=1);

namespace LaravelLang\Filesystem;

use LaravelLang\Exceptions\SourcePathException;

/** @internal */
class ProjectPath
{
    public function resolve(string $path, ?string $within = null): string
    {
        clearstatcache(true);

        $base = $this->absolute(base_path());
        $root = $this->canonical($base);

        if ($root === false || ! is_dir($root)) {
            throw SourcePathException::inspectionFailed($base);
        }

        $path = $this->absolute($path);

        if ($within === null) {
            return $this->walk($path, $base, $root);
        }

        $scope    = $this->absolute($within);
        $boundary = $this->walk($scope, $base, $root);
        $resolved = $this->walk($path, $scope, $boundary);

        if (! $this->inside($path, $scope) && ! $this->inside($path, $boundary)) {
            $this->walk($path, $base, $root);
        }

        return $resolved;
    }

    protected function walk(string $path, string $base, string $root): string
    {
        $prefix = $this->inside($path, $base) ? $base : $root;

        if (! $this->inside($path, $prefix)) {
            // Composer install paths can spell an in-project source through another alias.
            $actual = $this->canonical($path);

            if ($actual === false || ! $this->inside($actual, $root)) {
                throw SourcePathException::outsideProjectRoot($path);
            }

            $path = $actual;
        }

        $relative = trim(substr($path, strlen(rtrim($prefix, '/'))), '/');
        $current  = $root;
        $missing  = [];
        $redirect = false;

        foreach (explode('/', $relative) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if ($missing !== [] || $redirect || $current === $root || ! is_dir($current)) {
                    throw SourcePathException::outsideProjectRoot($path);
                }

                $current = $this->normalize(dirname($current));

                continue;
            }

            if ($missing !== []) {
                $missing[] = $segment;

                continue;
            }

            if (! is_dir($current)) {
                if ($current === $root && ! DirectoryRemoval::exists($current)) {
                    $missing[] = $segment;

                    continue;
                }

                throw SourcePathException::inspectionFailed($current);
            }

            $entry  = rtrim($current, '/') . '/' . $segment;
            $actual = $this->canonical($entry);

            if ($actual !== false) {
                if (! $this->inside($actual, $root)) {
                    throw SourcePathException::outsideProjectRoot($path);
                }

                // Win32 can collapse ".." before resolving a junction.
                $redirect = $redirect || (PHP_OS_FAMILY === 'Windows' && $actual !== $entry);
                $current  = $actual;

                continue;
            }

            $this->assertMissing($entry, $current, $segment);
            $missing[] = $segment;
        }

        return $missing === [] ? $current : rtrim($current, '/') . '/' . implode('/', $missing);
    }

    protected function assertMissing(string $entry, string $parent, string $segment): void
    {
        if (DirectoryRemoval::exists($entry) || ($entries = @scandir($parent, SCANDIR_SORT_NONE)) === false) {
            throw SourcePathException::inspectionFailed($entry);
        }

        // On Windows a dangling junction can be visible in its parent even when stat fails.
        foreach ($entries as $name) {
            if ($name === $segment || (PHP_OS_FAMILY === 'Windows' && strcasecmp($name, $segment) === 0)) {
                throw SourcePathException::inspectionFailed($entry);
            }
        }
    }

    protected function absolute(string $path): string
    {
        if ($path === '' || str_contains($path, "\0") || preg_match('~^[\w+.-]+://~', $path)) {
            throw SourcePathException::unsafeRelativePath($path);
        }

        $path = $this->normalize($path);

        $absolute = PHP_OS_FAMILY === 'Windows' ? WindowsPath::isAbsolute($path) : str_starts_with($path, '/');

        if ($absolute) {
            return $path;
        }

        $cwd = getcwd();

        if ($cwd === false) {
            throw SourcePathException::workingDirectoryUnavailable();
        }

        return rtrim($this->normalize($cwd), '/') . '/' . $path;
    }

    protected function canonical(string $path): false|string
    {
        // Windows resolves junctions one level at a time.
        for ($depth = 0; $depth < 32; $depth++) {
            $resolved = @realpath($path);

            if ($resolved === false) {
                return false;
            }

            $resolved = $this->normalize($resolved);

            if (PHP_OS_FAMILY !== 'Windows' || $path === $resolved) {
                return $resolved;
            }

            $path = $resolved;
        }

        return false;
    }

    protected function normalize(string $path): string
    {
        return PHP_OS_FAMILY === 'Windows' ? str_replace('\\', '/', $path) : $path;
    }

    protected function inside(string $path, string $root): bool
    {
        // NTFS can be case-sensitive per directory. Compare physical spellings.
        return $path === $root || str_starts_with($path, rtrim($root, '/') . '/');
    }
}
