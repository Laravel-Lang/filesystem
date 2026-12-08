<?php

declare(strict_types=1);

namespace LaravelLang\Filesystem;

use LaravelLang\Exceptions\SourcePathException;

/** @internal */
class WindowsPath
{
    /**
     * Validate a path with forward-slash separators and determine whether it has a root.
     *
     * @throws SourcePathException If the path has invalid Windows syntax.
     */
    public static function isAbsolute(string $path): bool
    {
        $drive = preg_match('~^[a-z]:/~i', $path) === 1;

        foreach (explode('/', $drive ? substr($path, 3) : $path) as $segment) {
            if ($segment !== '.' && $segment !== '..'
                                 && (preg_match('~[<>:"|?*\x00-\x1f]|[. ]$~', $segment)
                    || preg_match('~^(?:CON|PRN|AUX|NUL|CONIN\$|CONOUT\$|COM[1-9¹²³]|LPT[1-9¹²³]) *(?:\.|$)~iu', $segment))) {
                throw SourcePathException::unsafeRelativePath($path);
            }
        }

        if ($drive || preg_match('~^//[^/]+/[^/]+~', $path)) {
            return true;
        }

        if (str_starts_with($path, '/')) {
            throw SourcePathException::unsafeRelativePath($path);
        }

        return false;
    }
}
