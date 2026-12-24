<?php

namespace Illuminate\Support;

use Closure;
use Dotenv\Repository\Adapter\PutenvAdapter;
use Dotenv\Repository\RepositoryBuilder;
use Illuminate\Filesystem\Filesystem;
use PhpOption\Option;
use RuntimeException;

use function array_slice;
use function count;
use function is_null;
use function is_string;

class Env
{
    /**
     * Indicates if the putenv adapter is enabled.
     *
     * @var bool
     */
    protected static $putenv = true;

    /**
     * The environment repository instance.
     *
     * @var \Dotenv\Repository\RepositoryInterface|null
     */
    protected static $repository;

    /**
     * The list of custom adapters for loading environment variables.
     *
     * @var array<Closure>
     */
    protected static $customAdapters = [];

    /**
     * Enable the putenv adapter.
     *
     * @return void
     */
    public static function enablePutenv()
    {
        static::$putenv = true;
        static::$repository = null;
    }

    /**
     * Disable the putenv adapter.
     *
     * @return void
     */
    public static function disablePutenv()
    {
        static::$putenv = false;
        static::$repository = null;
    }

    /**
     * Register a custom adapter creator Closure.
     */
    public static function extend(Closure $callback, ?string $name = null): void
    {
        if (! is_null($name)) {
            static::$customAdapters[$name] = $callback;
        } else {
            static::$customAdapters[] = $callback;
        }

        static::$repository = null;
    }

    /**
     * Get the environment repository instance.
     *
     * @return \Dotenv\Repository\RepositoryInterface
     */
    public static function getRepository()
    {
        if (static::$repository === null) {
            $builder = RepositoryBuilder::createWithDefaultAdapters();

            if (static::$putenv) {
                $builder = $builder->addAdapter(PutenvAdapter::class);
            }

            foreach (static::$customAdapters as $adapter) {
                $builder = $builder->addAdapter($adapter());
            }

            static::$repository = $builder->immutable()->make();
        }

        return static::$repository;
    }

    /**
     * Get the value of an environment variable.
     *
     * @param  string  $key
     * @param  mixed  $default
     * @return mixed
     */
    public static function get($key, $default = null)
    {
        return self::getOption($key)->getOrCall(fn () => value($default));
    }

    /**
     * Get the value of a required environment variable.
     *
     * @param  string  $key
     * @return mixed
     *
     * @throws \RuntimeException
     */
    public static function getOrFail($key)
    {
        return self::getOption($key)->getOrThrow(new RuntimeException("Environment variable [$key] has no value."));
    }

    /**
     * Write an array of key-value pairs to the environment file.
     *
     * @param  array<string, mixed>  $variables
     *
     * @throws \RuntimeException
     * @throws \Illuminate\Contracts\Filesystem\FileNotFoundException
     */
    public static function writeVariables(array $variables, string $pathToFile, bool $overwrite = false): void
    {
        $filesystem = new Filesystem;

        if ($filesystem->missing($pathToFile)) {
            throw new RuntimeException("The file [{$pathToFile}] does not exist.");
        }

        $lines = explode(PHP_EOL, $filesystem->get($pathToFile));

        foreach ($variables as $key => $value) {
            $lines = self::addVariableToEnvContents($key, $value, $lines, $overwrite);
        }

        $filesystem->put($pathToFile, implode(PHP_EOL, $lines));
    }

    /**
     * Write a single key-value pair to the environment file.
     *
     * @throws \RuntimeException
     * @throws \Illuminate\Contracts\Filesystem\FileNotFoundException
     */
    public static function writeVariable(string $key, mixed $value, string $pathToFile, bool $overwrite = false): void
    {
        $filesystem = new Filesystem;

        if ($filesystem->missing($pathToFile)) {
            throw new RuntimeException("The file [{$pathToFile}] does not exist.");
        }

        $envContent = $filesystem->get($pathToFile);

        $lines = explode(PHP_EOL, $envContent);
        $lines = self::addVariableToEnvContents($key, $value, $lines, $overwrite);

        $filesystem->put($pathToFile, implode(PHP_EOL, $lines));
    }

    /**
     * Add a variable to the environment file contents.
     *
     * @param  array<int, string>  $envLines
     * @return array<int, string>
     */
    protected static function addVariableToEnvContents(string $key, mixed $value, array $envLines, bool $overwrite): array
    {
        $prefix = explode('_', $key)[0].'_';
        $lastPrefixIndex = -1;

        $shouldQuote = is_string($value) && preg_match('/^[a-zA-Z0-9]+$/', $value) === 0;

        $formattedValue = match (true) {
            $value === '' => '',
            $shouldQuote => self::prepareQuotedValue($value),
            default => (string) $value,
        };

        $lineToAdd = $key.'='.$formattedValue;

        $existing = [];

        for ($index = 0; $index < count($envLines); $index++) {
            $definition = self::parseEnvLine($envLines[$index]);

            if ($definition === null) {
                continue;
            }

            // A double-quoted value may span multiple lines. The lines it
            // spans are part of its value, not definitions of their own, so
            // they must be skipped when looking for existing variables...
            $endIndex = $index;
            $trimmedValue = $definition['value'] === null ? '' : ltrim($definition['value']);

            if (str_starts_with($trimmedValue, '"')
                && ! self::containsUnescapedDoubleQuote($trimmedValue, 1)) {
                while ($endIndex + 1 < count($envLines)) {
                    $endIndex++;

                    if (self::containsUnescapedDoubleQuote($envLines[$endIndex])) {
                        break;
                    }
                }
            }

            if (str_starts_with($definition['name'], $prefix)) {
                $lastPrefixIndex = $endIndex;
            }

            if ($definition['name'] === $key) {
                $existing[] = [
                    'start' => $index,
                    'end' => $endIndex,
                    'prefix' => $definition['prefix'],
                    'value' => $definition['value'],
                    'empty' => $definition['value'] === null
                        || preg_match('/^(?:""|\'\')?\s*(?:#.*)?$/', trim($definition['value'])) === 1,
                ];
            }

            $index = $endIndex;
        }

        if ($existing !== []) {
            // Without overwriting, an existing non-empty value (in any of
            // its definitions) is left untouched. Empty definitions are
            // placeholders that may be filled...
            if (! $overwrite && array_filter($existing, fn ($definition) => ! $definition['empty']) !== []) {
                return $envLines;
            }

            if (count($existing) === 1
                && $existing[0]['value'] !== null
                && trim($existing[0]['value']) === $formattedValue) {
                return $envLines;
            }

            // Replace the first definition, preserving its "export" prefix
            // and spacing, and remove any duplicate definitions so a stale
            // value cannot win when the file is loaded again...
            $result = [];
            $replaced = false;

            for ($index = 0; $index < count($envLines); $index++) {
                $duplicate = null;

                foreach ($existing as $definition) {
                    if ($definition['start'] === $index) {
                        $duplicate = $definition;
                        break;
                    }
                }

                if ($duplicate === null) {
                    $result[] = $envLines[$index];
                    continue;
                }

                if (! $replaced) {
                    $result[] = $duplicate['prefix'].$formattedValue;
                    $replaced = true;
                }

                $index = $duplicate['end'];
            }

            return $result;
        }

        if ($lastPrefixIndex === -1) {
            if (count($envLines) && $envLines[count($envLines) - 1] !== '') {
                $envLines[] = '';
            }

            return array_merge($envLines, [$lineToAdd]);
        }

        return array_merge(
            array_slice($envLines, 0, $lastPrefixIndex + 1),
            [$lineToAdd],
            array_slice($envLines, $lastPrefixIndex + 1)
        );
    }

    /**
     * Get the possible option for this environment variable.
     *
     * @param  string  $key
     * @return \PhpOption\Option|\PhpOption\Some
     */
    protected static function getOption($key)
    {
        return Option::fromValue(static::getRepository()->get($key))
            ->map(function ($value) {
                switch (strtolower($value)) {
                    case 'true':
                    case '(true)':
                        return true;
                    case 'false':
                    case '(false)':
                        return false;
                    case 'empty':
                    case '(empty)':
                        return '';
                    case 'null':
                    case '(null)':
                        return;
                }

                if (preg_match('/\A([\'"])(.*)\1\z/', $value, $matches)) {
                    return $matches[2];
                }

                return $value;
            });
    }

    /**
     * Parse a line of the environment file into a variable definition.
     *
     * Recognises the forms phpdotenv accepts, such as "export KEY=value",
     * "KEY = value" and quoted names. Returns null for comments, blank
     * lines and anything else that does not define a variable.
     *
     * @return array{name: string, prefix: string, value: string|null}|null
     */
    protected static function parseEnvLine(string $line): ?array
    {
        if (preg_match('/^(\s*(?:export\s+)?)(["\']?)([^\s=\'\"]+)\2(\s*)(?:=(\s*)(.*))?$/', $line, $matches, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }

        [, $leading, $quote, $name, $beforeEquals, $afterEquals, $value] = $matches;

        return [
            'name' => $name,
            'prefix' => $value === null
                ? $leading.$quote.$name.$quote.'='
                : $leading.$quote.$name.$quote.$beforeEquals.'='.$afterEquals,
            'value' => $value,
        ];
    }

    /**
     * Determine if the given string contains an unescaped double quote.
     */
    protected static function containsUnescapedDoubleQuote(string $value, int $offset = 0): bool
    {
        for ($index = $offset; $index < strlen($value); $index++) {
            if ($value[$index] === '\\') {
                $index++;
            } elseif ($value[$index] === '"') {
                return true;
            }
        }

        return false;
    }

    /**
     * Wrap a string in double quotes, escaping it for the environment file.
     *
     * Single-quoted values have no escape sequences in phpdotenv, so a value
     * containing both quote characters cannot be represented with them.
     * Double-quoted values support the escapes used here, including "\$",
     * which prevents "${VAR}" interpolation when the file is loaded. Other
     * control characters have no phpdotenv escape sequence and are left
     * as-is rather than written as an invalid escape.
     *
     * @return string
     */
    protected static function prepareQuotedValue(string $input)
    {
        return '"'.strtr($input, [
            '\\' => '\\\\',
            '"' => '\\"',
            '$' => '\\$',
            "\n" => '\\n',
            "\r" => '\\r',
            "\t" => '\\t',
            "\v" => '\\v',
            "\f" => '\\f',
        ]).'"';
    }

    /**
     * Escape a string using addslashes, excluding the specified characters from being escaped.
     *
     * @param  array<string>  $except
     * @return string
     */
    protected static function addSlashesExceptFor(string $value, array $except = [])
    {
        $escaped = addslashes($value);

        foreach ($except as $character) {
            $escaped = str_replace('\\'.$character, $character, $escaped);
        }

        return $escaped;
    }
}
