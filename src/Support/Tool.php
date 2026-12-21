<?php

namespace Foziluff\AiHelper\Support;

use BackedEnum;
use Closure;
use InvalidArgumentException;
use JsonException;

/**
 * A function the model may call, declared in AIHelper's types:
 *
 *     Tool::make('sales_report', 'Apartments sold over the last months.')
 *         ->enum('period', 'Months back.', ['3', '6', '12'], required: true)
 *         ->integer('building_id', 'One building.', 1, 999_999);
 *
 * or as is from an array or a JSON file (`Tool::fromFile('verdict-tool.json')`). Immutable: every method
 * returns a new tool, so a tool can be kept in a constant or a static and reused across requests.
 * A mistake in the declaration throws InvalidArgumentException at once, not as a 422 later.
 */
final readonly class Tool
{
    private const string INTEGER = 'integer';

    private const string NUMBER = 'number';

    private const string STRING = 'string';

    private const string ENUM = 'enum';

    private const string DATE = 'date';

    private const string BOOLEAN = 'boolean';

    /** Keys of a parameter AIHelper accepts. */
    private const array PARAMETER_KEYS = ['type', 'description', 'required', 'min', 'max', 'values'];

    /**
     * @param  array<string, array<string, mixed>>  $parameters  declarations as AIHelper takes them
     * @param  (Closure(array<string, mixed>, AiToolCall): mixed)|null  $handler
     */
    private function __construct(
        public string $name,
        public string $description,
        public array $parameters = [],
        public ?Closure $handler = null,
    ) {
        if (preg_match(Limits::TOOL_NAME, $name) !== 1) {
            throw new InvalidArgumentException("Tool name `$name` must match ".Limits::TOOL_NAME.'.');
        }
        self::assertText("Tool `$name` description", $description, Limits::MAX_TOOL_DESCRIPTION);
        if (count($parameters) > Limits::MAX_PARAMETERS) {
            throw new InvalidArgumentException("Tool `$name` has more than ".Limits::MAX_PARAMETERS.' parameters.');
        }
    }

    public static function make(string $name, string $description): self
    {
        return new self($name, $description);
    }

    /**
     * A declaration as AIHelper takes it: `{name, description, parameters: {arg: {type, description, …}}}`.
     *
     * @param  array<array-key, mixed>  $declaration
     */
    public static function fromArray(array $declaration): self
    {
        $unknown = array_diff(array_map('strval', array_keys($declaration)), ['name', 'description', 'parameters']);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown tool keys: '.implode(', ', $unknown).'.');
        }
        $name = $declaration['name'] ?? null;
        $description = $declaration['description'] ?? null;
        $parameters = $declaration['parameters'] ?? [];
        if (! is_string($name) || ! is_string($description) || ! is_array($parameters)) {
            throw new InvalidArgumentException('A tool needs a string `name`, a string `description` and an object `parameters`.');
        }

        $tool = new self($name, $description);
        foreach ($parameters as $argument => $parameter) {
            if (! is_array($parameter)) {
                throw new InvalidArgumentException("Parameter `$argument` of tool `$name` must be an object.");
            }
            $tool = $tool->parameter((string) $argument, $parameter);
        }

        return $tool;
    }

    /** A declaration in JSON, as in AIHelper's docs. */
    public static function fromJson(string $json): self
    {
        try {
            $declaration = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('The tool declaration is not valid JSON: '.$e->getMessage(), 0, $e);
        }
        if (! is_array($declaration)) {
            throw new InvalidArgumentException('The tool declaration must be a JSON object.');
        }

        return self::fromArray($declaration);
    }

    /** A declaration from a JSON file (`verdict-tool.json`). */
    public static function fromFile(string $path): self
    {
        $json = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if ($json === false) {
            throw new InvalidArgumentException("The tool file `$path` cannot be read.");
        }

        return self::fromJson($json);
    }

    /** @param  self|array<array-key, mixed>  $tool */
    public static function from(self|array $tool): self
    {
        return $tool instanceof self ? $tool : self::fromArray($tool);
    }

    /** A whole number from `$min` to `$max`. */
    public function integer(string $name, string $description, int $min, int $max, bool $required = false): self
    {
        return $this->parameter($name, ['type' => self::INTEGER, 'description' => $description, 'required' => $required, 'min' => $min, 'max' => $max]);
    }

    /** Any number from `$min` to `$max`. */
    public function number(string $name, string $description, int|float $min, int|float $max, bool $required = false): self
    {
        return $this->parameter($name, ['type' => self::NUMBER, 'description' => $description, 'required' => $required, 'min' => $min, 'max' => $max]);
    }

    /** Text of at most `$max` characters (control characters are refused, the text is trimmed). */
    public function string(string $name, string $description, int $max, bool $required = false): self
    {
        return $this->parameter($name, ['type' => self::STRING, 'description' => $description, 'required' => $required, 'max' => $max]);
    }

    /**
     * One value of a list: strings, or the cases of a backed enum.
     *
     * @param  list<string|int|BackedEnum>|class-string<BackedEnum>  $values
     */
    public function enum(string $name, string $description, array|string $values, bool $required = false): self
    {
        if (is_string($values)) {
            if (! is_subclass_of($values, BackedEnum::class)) {
                throw new InvalidArgumentException("Values of `$name` must be a list or a backed enum class.");
            }
            $values = $values::cases();
        }

        return $this->parameter($name, [
            'type' => self::ENUM,
            'description' => $description,
            'required' => $required,
            'values' => array_map(fn (string|int|BackedEnum $value) => (string) ($value instanceof BackedEnum ? $value->value : $value), $values),
        ]);
    }

    /** A day `YYYY-MM-DD` from 2000-01-01 to 2100-12-31. */
    public function date(string $name, string $description, bool $required = false): self
    {
        return $this->parameter($name, ['type' => self::DATE, 'description' => $description, 'required' => $required]);
    }

    public function boolean(string $name, string $description, bool $required = false): self
    {
        return $this->parameter($name, ['type' => self::BOOLEAN, 'description' => $description, 'required' => $required]);
    }

    /**
     * Run the function here when the model calls it: AiHelper::ask() sends the result and returns the
     * model's next answer. Return any JSON value; throw ToolRefusedException to tell the model why not.
     * A tool without a handler comes back to you in AiAnswer::$calls.
     *
     * @param  Closure(array<string, mixed>, AiToolCall): mixed  $handler
     */
    public function using(Closure $handler): self
    {
        return new self($this->name, $this->description, $this->parameters, $handler);
    }

    /**
     * The declaration AIHelper takes.
     *
     * @return array{name: string, description: string, parameters?: array<string, array<string, mixed>>}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'description' => $this->description] + ($this->parameters === [] ? [] : ['parameters' => $this->parameters]);
    }

    /**
     * A parameter checked as AIHelper checks it, in the form it takes.
     *
     * @param  array<array-key, mixed>  $declaration
     */
    private function parameter(string $name, array $declaration): self
    {
        $where = "Parameter `$name` of tool `$this->name`";
        if (preg_match(Limits::ARGUMENT_NAME, $name) !== 1) {
            throw new InvalidArgumentException("$where: the name must match ".Limits::ARGUMENT_NAME.'.');
        }
        if (isset($this->parameters[$name])) {
            throw new InvalidArgumentException("$where is declared twice.");
        }
        $unknown = array_diff(array_map('strval', array_keys($declaration)), self::PARAMETER_KEYS);
        if ($unknown !== []) {
            throw new InvalidArgumentException("$where: unknown keys ".implode(', ', $unknown).'.');
        }

        $type = $declaration['type'] ?? null;
        $description = $declaration['description'] ?? null;
        $required = $declaration['required'] ?? false;
        if (! is_string($description)) {
            throw new InvalidArgumentException("$where needs a string `description`.");
        }
        self::assertText($where.' description', $description, Limits::MAX_PARAMETER_DESCRIPTION);
        if (! is_bool($required)) {
            throw new InvalidArgumentException("$where: `required` must be true or false.");
        }

        $parameter = ['type' => $type, 'description' => $description] + ($required ? ['required' => true] : []);
        $parameter += match ($type) {
            self::INTEGER => $this->bounds($where, $declaration, true),
            self::NUMBER => $this->bounds($where, $declaration, false),
            self::STRING => ['max' => $this->length($where, $declaration['max'] ?? null)],
            self::ENUM => ['values' => $this->values($where, $declaration['values'] ?? null)],
            self::DATE, self::BOOLEAN => [],
            default => throw new InvalidArgumentException("$where: the type must be one of integer, number, string, enum, date, boolean."),
        };

        return new self($this->name, $this->description, [...$this->parameters, $name => $parameter], $this->handler);
    }

    /**
     * @param  array<array-key, mixed>  $declaration
     * @return array{min: int|float, max: int|float}
     */
    private function bounds(string $where, array $declaration, bool $integer): array
    {
        $min = $this->bound($declaration['min'] ?? null, $integer);
        $max = $this->bound($declaration['max'] ?? null, $integer);
        if ($min === null || $max === null || $min > $max) {
            $kind = $integer ? 'integers' : 'numbers';
            throw new InvalidArgumentException("$where: `min` and `max` must be $kind within ±".Limits::MAX_NUMBER.', min ≤ max.');
        }

        return ['min' => $min, 'max' => $max];
    }

    /** A bound of a number, or null when it is not one. */
    private function bound(mixed $value, bool $integer): int|float|null
    {
        $number = is_int($value) || (! $integer && is_float($value)) ? $value : null;

        return $number !== null && is_finite((float) $number) && abs($number) <= Limits::MAX_NUMBER ? $number : null;
    }

    private function length(string $where, mixed $max): int
    {
        if (! is_int($max) || $max < 1 || $max > Limits::MAX_NUMBER) {
            throw new InvalidArgumentException("$where: `max` must be a positive integer (the most characters).");
        }

        return $max;
    }

    /** @return list<string> */
    private function values(string $where, mixed $values): array
    {
        if (! is_array($values) || ! array_is_list($values) || $values === [] || count($values) > Limits::MAX_ENUM_VALUES) {
            throw new InvalidArgumentException("$where: `values` must be a list of 1-".Limits::MAX_ENUM_VALUES.' strings.');
        }
        foreach ($values as $value) {
            if (! is_string($value) || mb_strlen($value) > Limits::MAX_ENUM_VALUE) {
                throw new InvalidArgumentException("$where: every value must be a string of at most ".Limits::MAX_ENUM_VALUE.' characters.');
            }
        }
        if (count(array_unique($values)) !== count($values)) {
            throw new InvalidArgumentException("$where: values repeat.");
        }

        return $values;
    }

    private static function assertText(string $what, string $text, int $max): void
    {
        if (trim($text) === '' || mb_strlen($text) > $max) {
            throw new InvalidArgumentException("$what must be 1-$max characters.");
        }
    }
}
