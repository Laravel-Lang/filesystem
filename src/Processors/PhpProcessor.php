<?php

declare(strict_types=1);

namespace LaravelLang\Filesystem\Processors;

use Brick\VarExporter\VarExporter;
use Illuminate\Support\Arr;
use LaravelLang\Exceptions\InvalidTranslationFileContentException;

use function array_key_exists;
use function array_replace;
use function array_replace_recursive;
use function compact;
use function is_array;
use function is_int;
use function ksort;
use function sprintf;
use function trim;

class PhpProcessor extends Processor
{
    protected string $template = <<<'PHP'
        <?php

        declare(strict_types=1);

        return %s;

        PHP;

    /**
     * @param  array<array-key, mixed>  $content
     * @param  list<string>  $trailingKeys
     * @param  array<string, array<array-key, mixed>>  $literalSections
     */
    public function renderWithTrailingKeys(
        string $path,
        array $content,
        array $trailingKeys,
        bool $merge = false,
        array $literalSections = [],
    ): string {
        $data     = array_replace($this->sortedContent($path, $content, $merge), $literalSections);
        $trailing = [];

        foreach ($trailingKeys as $key) {
            if (array_key_exists($key, $data)) {
                $trailing[$key] = $data[$key];

                unset($data[$key]);
            }
        }

        return trim($this->storeContent($data + $trailing)) . PHP_EOL;
    }

    protected function getContent(string $path): array
    {
        $content = require $path;

        if (! is_array($content)) {
            throw InvalidTranslationFileContentException::expectedArray($path);
        }

        return $content;
    }

    protected function putContent(string $path, array $content, bool $merge = false): string
    {
        return $this->storeContent($this->sortedContent($path, $content, $merge));
    }

    /** @param array<array-key, mixed> $data */
    protected function storeContent(array $data): string
    {
        return sprintf($this->template, $this->exportArray($data));
    }

    /**
     * @param  array<array-key, mixed>  $content
     * @return array<array-key, mixed>
     */
    protected function merge(string $path, array $content, bool $merge): array
    {
        $current = Arr::dot($content);

        if ($merge) {
            $previous = Arr::dot($this->read($path));

            ksort($previous);
            ksort($current);

            return Arr::dot(array_replace_recursive(Arr::undot($previous), Arr::undot($current)));
        }

        return $current;
    }

    /** @param array<array-key, mixed> $data */
    protected function exportArray(array $data): string
    {
        return VarExporter::export($this->stringifyKeys($data), VarExporter::TRAILING_COMMA_IN_ARRAY);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    protected function stringifyKeys(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            $value = is_array($value) ? $this->stringifyKeys($value) : $value;

            if (is_int($key)) {
                $name    = (string) $key;
                ${$name} = $value;

                // compact() keeps numeric variable names as string array keys.
                $result += compact($name);

                continue;
            }

            $result[$key] = $value;
        }

        return $result;
    }

    /**
     * @param  array<array-key, mixed>  $content
     * @return array<array-key, mixed>
     */
    protected function sortedContent(string $path, array $content, bool $merge): array
    {
        $data = $this->merge($path, $content, $merge);

        ksort($data);

        return Arr::undot($data);
    }
}
