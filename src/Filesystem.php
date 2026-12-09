<?php

declare(strict_types=1);

namespace LaravelLang\Filesystem;

use ErrorException;
use FilesystemIterator;
use Illuminate\Filesystem\Filesystem as BaseFilesystem;
use LaravelLang\Exceptions\FileWriteException;
use LaravelLang\Exceptions\PathSearchException;
use LaravelLang\Filesystem\Processors\JsonProcessor;
use LaravelLang\Filesystem\Processors\PhpProcessor;
use Symfony\Component\Finder\SplFileInfo;

use function array_values;
use function base_path;
use function basename;
use function clearstatcache;
use function dirname;
use function is_link;
use function lang_path;
use function mb_strtolower;
use function pathinfo;
use function realpath;
use function rtrim;
use function str_ends_with;
use function str_replace;
use function strcasecmp;

readonly class Filesystem
{
    public function __construct(
        protected BaseFilesystem $filesystem,
        protected JsonProcessor $jsonProcessor,
        protected PhpProcessor $phpProcessor,
        protected ?ProjectPath $paths = new ProjectPath,
    ) {}

    public function basePath(string $path = ''): string
    {
        return base_path($path);
    }

    public function langPath(string $path = ''): string
    {
        return lang_path($path);
    }

    public function vendorPath(string $path = ''): string
    {
        return $this->basePath('vendor/' . $path);
    }

    public function libraryPath(): ?string
    {
        $path = Composer::packagePath('laravel-lang/library');

        return $path === null ? null : $this->checked($path);
    }

    /** @return array<string> */
    public function glob(string $pattern, int $flags = 0): array
    {
        if ($this->paths !== null) {
            $normalized = PHP_OS_FAMILY === 'Windows' ? str_replace('\\', '/', $pattern) : $pattern;
            $first      = strcspn($normalized, '*?[{');
            $separator  = strrpos(substr($normalized, 0, $first), '/');
            $directory  = $separator === false ? '.' : substr($normalized, 0, $separator + 1);
            $relative   = $separator === false ? $normalized : substr($normalized, $separator + 1);

            return $this->globIn($directory, $relative, $flags);
        }

        return $this->match($pattern, $flags);
    }

    /** @return list<string> */
    public function globIn(string $directory, string $pattern, int $flags = 0): array
    {
        $root    = $this->checked($directory);
        $pattern = PHP_OS_FAMILY === 'Windows' ? str_replace('\\', '/', $pattern) : $pattern;

        return $this->matchIn($root, explode('/', $pattern), $flags);
    }

    /**
     * @param  non-empty-list<string>  $segments
     * @return list<string>
     */
    protected function matchIn(string $directory, array $segments, int $flags): array
    {
        $segment = array_shift($segments);
        $prefix  = rtrim($directory, '/');

        $options = $segments === [] ? $flags : ($flags & (GLOB_BRACE | GLOB_ERR | GLOB_NOESCAPE | GLOB_NOSORT));
        $paths   = $this->matchChildren($prefix, $segment, $options);
        $result  = [];

        foreach ($paths as $path) {
            $checked = $this->checked($path);

            if ($segments === []) {
                $result[] = $path;
            } elseif (is_dir($checked)) {
                array_push($result, ...$this->matchIn($checked, $segments, $flags));
            }
        }

        return $result;
    }

    /** @return list<string> */
    protected function matchChildren(string $directory, string $pattern, int $flags): array
    {
        $path = $directory . '/' . $pattern;

        if (strpbrk($directory, '*?[]{}\\') === false) {
            return $this->match($path, $flags);
        }

        // Using glob here would enumerate the ancestors of a directory with metacharacters.
        if (! is_dir($directory)) {
            return [];
        }

        $entries = @scandir($directory, ($flags & GLOB_NOSORT) !== 0 ? SCANDIR_SORT_NONE : SCANDIR_SORT_ASCENDING);

        if ($entries === false) {
            throw PathSearchException::matching($path);
        }

        $options = FNM_PERIOD | (($flags & GLOB_NOESCAPE) !== 0 ? FNM_NOESCAPE : 0);
        $paths   = [];

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || ! fnmatch($pattern, $entry, $options)) {
                continue;
            }

            $candidate = $directory . '/' . $entry;
            $isDir     = is_dir($this->checked($candidate));

            if ($isDir || ($flags & GLOB_ONLYDIR) === 0) {
                $paths[] = $candidate . ($isDir && ($flags & GLOB_MARK) !== 0 ? '/' : '');
            }
        }

        return $paths;
    }

    /** @return list<string> */
    protected function match(string $pattern, int $flags): array
    {
        $paths = $this->filesystem->glob($pattern, $flags);

        if ($paths === false) {
            throw PathSearchException::matching($pattern);
        }

        return $paths;
    }

    /** @return list<SplFileInfo> */
    public function files(string $path): array
    {
        if ($this->paths === null) {
            return array_values($this->filesystem->allFiles($path));
        }

        return iterator_to_array($this->walkFiles($path, '', []), false);
    }

    /**
     * @param  array<string, true>  $ancestors
     * @return iterable<SplFileInfo>
     */
    protected function walkFiles(string $directory, string $relative, array $ancestors): iterable
    {
        $directory = $this->checked($directory);
        $key       = PHP_OS_FAMILY === 'Windows' ? mb_strtolower($directory) : $directory;

        if (isset($ancestors[$key])) {
            return;
        }

        $ancestors[$key] = true;

        foreach (new FilesystemIterator($directory) as $path => $_entry) {
            $filename = basename($path);

            if (str_starts_with($filename, '.')) {
                continue;
            }

            $checked = $this->checked($path);
            $name    = ltrim($relative . '/' . $filename, '/');

            if (is_dir($checked)) {
                yield from $this->walkFiles($checked, $name, $ancestors);
            } elseif (is_file($checked)) {
                yield new SplFileInfo($checked, $relative, $name);
            }
        }
    }

    /** @phpstan-impure */
    public static function isLink(string $path): bool
    {
        clearstatcache(true, $path);

        $link = is_link($path);

        if ($link || (PHP_OS_FAMILY !== 'Windows' && ! str_ends_with($path, '/'))) {
            return $link;
        }

        $name       = basename($path);
        $parentPath = dirname($path);

        if ($parentPath === $path || $name === '.' || $name === '..') {
            return false;
        }

        // A junction or a directory symlink with a trailing slash can hide from is_link().
        $parent = realpath($parentPath);
        $target = realpath($path);

        if ($parent === false || $target === false) {
            return false;
        }

        $expected = rtrim($parent, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;

        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($target, $expected) !== 0 : $target !== $expected;
    }

    /**
     * @param  array<array-key, mixed>  $default
     * @return array<array-key, mixed>
     */
    public function read(string $path, ?string $key = null, array $default = []): array
    {
        return $this->isJson($path)
            ? $this->fromJson($path, $key, $default)
            : $this->fromPhp($path, $key, $default);
    }

    /**
     * @param  array<array-key, mixed>  $default
     * @return array<array-key, mixed>
     */
    public function fromJson(string $path, ?string $key = null, array $default = [], ?string $within = null): array
    {
        return $this->jsonProcessor->read($this->checked($path, $within), $key, $default);
    }

    public function fromString(string $path): string
    {
        return $this->filesystem->get($this->checked($path));
    }

    /** @param  array<array-key, mixed>  $items */
    public function storeArray(string $path, array $items, bool $merge = false): void
    {
        if ($items === []) {
            return;
        }

        $this->checked($path);
        $this->ensureParentDirectory($path);

        $this->isJson($path)
            ? $this->storeJson($path, $items, $merge)
            : $this->storePhp($path, $items, $merge);
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @param  list<string>  $trailingKeys
     * @param  array<string, array<array-key, mixed>>  $literalSections
     */
    public function storePhpArrayWithTrailingKeys(
        string $path,
        array $items,
        array $trailingKeys,
        bool $merge = false,
        array $literalSections = [],
    ): void {
        $checked = $this->checked($path);

        $this->store($path, $this->phpProcessor->renderWithTrailingKeys($checked, $items, $trailingKeys, $merge, $literalSections));
    }

    public function store(string $path, string $content): void
    {
        if ($content === '') {
            return;
        }

        $this->checked($path);
        $this->ensureParentDirectory($path);

        (new FileWriter($this->filesystem, $this->paths))->write($path, $content);
    }

    protected function ensureParentDirectory(string $path): void
    {
        try {
            $this->filesystem->ensureDirectoryExists($this->checked(dirname($path)));
        } catch (ErrorException $exception) {
            throw FileWriteException::forPath($path, $exception);
        }
    }

    public function isJson(string $filename): bool
    {
        return mb_strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'json';
    }

    /**
     * @param  array<array-key, mixed>  $default
     * @return array<array-key, mixed>
     */
    public function fromPhp(string $path, ?string $key = null, array $default = []): array
    {
        return $this->phpProcessor->read($this->checked($path), $key, $default);
    }

    public function ensureDelete(string $path): void
    {
        if ($this->paths !== null) {
            if (basename($path) !== '') {
                $path = rtrim($path, PHP_OS_FAMILY === 'Windows' ? '/\\' : '/');
            }

            (new DirectoryRemoval($this->filesystem, $this->paths))->remove($path, removeFile: true);

            return;
        }

        $this->filesystem->isFile($path)
            ? $this->filesystem->delete($path)
            : $this->filesystem->deleteDirectory($path);
    }

    /** @param  array<array-key, mixed>  $content */
    protected function storeJson(string $path, array $content, bool $merge = false): void
    {
        $this->jsonProcessor->store($path, $content, $merge, $this->paths);
    }

    /** @param  array<array-key, mixed>  $content */
    protected function storePhp(string $path, array $content, bool $merge = false): void
    {
        $this->phpProcessor->store($path, $content, $merge, $this->paths);
    }

    protected function checked(string $path, ?string $within = null): string
    {
        return $this->paths?->resolve($path, $within) ?? $path;
    }
}
