<?php

namespace Foziluff\AiHelper\Tests;

use Foziluff\AiHelper\Support\Tool;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

enum Period: string
{
    case QUARTER = '3';
    case HALF = '6';
    case YEAR = '12';
}

class ToolTest extends TestCase
{
    public function test_the_builder_declares_every_type_as_aihelper_takes_it(): void
    {
        $tool = Tool::make('sales_report', 'Apartments sold.')
            ->integer('building_id', 'One building.', 1, 999_999)
            ->number('share', 'A share.', 0, 0.5, required: true)
            ->string('note', 'A note.', 200)
            ->enum('period', 'Months back.', ['3', '6', '12'], required: true)
            ->date('from', 'First day.')
            ->boolean('paid', 'Paid only.');

        $this->assertSame([
            'name' => 'sales_report',
            'description' => 'Apartments sold.',
            'parameters' => [
                'building_id' => ['type' => 'integer', 'description' => 'One building.', 'min' => 1, 'max' => 999_999],
                'share' => ['type' => 'number', 'description' => 'A share.', 'required' => true, 'min' => 0, 'max' => 0.5],
                'note' => ['type' => 'string', 'description' => 'A note.', 'max' => 200],
                'period' => ['type' => 'enum', 'description' => 'Months back.', 'required' => true, 'values' => ['3', '6', '12']],
                'from' => ['type' => 'date', 'description' => 'First day.'],
                'paid' => ['type' => 'boolean', 'description' => 'Paid only.'],
            ],
        ], $tool->toArray());
    }

    public function test_a_tool_without_parameters_has_none_in_its_declaration(): void
    {
        $this->assertSame(['name' => 'now', 'description' => 'The time.'], Tool::make('now', 'The time.')->toArray());
    }

    public function test_enum_values_may_be_a_backed_enum(): void
    {
        $this->assertSame(['3', '6', '12'], Tool::make('t', 'T.')->enum('period', 'P.', Period::class)->toArray()['parameters']['period']['values'] ?? null);
        $this->assertSame(['3', '12'], Tool::make('t', 'T.')->enum('period', 'P.', [Period::QUARTER, Period::YEAR])->toArray()['parameters']['period']['values'] ?? null);
    }

    public function test_a_tool_is_immutable(): void
    {
        $base = Tool::make('t', 'T.');
        $with = $base->boolean('flag', 'F.');

        $this->assertSame([], $base->parameters);
        $this->assertCount(1, $with->parameters);
        $this->assertNull($base->handler);
        $this->assertNotNull($with->using(fn () => null)->handler);
        $this->assertNull($with->handler);
    }

    public function test_the_verdict_file_is_declared_as_is(): void
    {
        $file = $this->verdictFile();
        $tool = Tool::fromFile($file);

        $this->assertEquals(json_decode((string) file_get_contents($file), true), $tool->toArray());
        $this->assertSame('verdict', $tool->name);
        $this->assertEquals($tool, Tool::fromJson((string) file_get_contents($file)));
        $this->assertEquals($tool, Tool::from($tool->toArray()));
    }

    public function test_a_string_min_is_accepted_and_dropped_as_aihelper_does(): void
    {
        $tool = Tool::fromArray(['name' => 't', 'description' => 'T.', 'parameters' => ['s' => ['type' => 'string', 'description' => 'S.', 'min' => 1, 'max' => 10]]]);

        $this->assertSame(['type' => 'string', 'description' => 'S.', 'max' => 10], $tool->parameters['s']);
    }

    /** @return array<string, array{array<array-key, mixed>}> */
    public static function badDeclarations(): array
    {
        $parameter = fn (array $parameter) => ['name' => 't', 'description' => 'T.', 'parameters' => ['p' => $parameter]];

        return [
            'name with capitals' => [['name' => 'Sales', 'description' => 'T.']],
            'name with a dash' => [['name' => 'sales-report', 'description' => 'T.']],
            'no description' => [['name' => 't']],
            'blank description' => [['name' => 't', 'description' => ' ']],
            'description too long' => [['name' => 't', 'description' => str_repeat('a', 2_001)]],
            'unknown key' => [['name' => 't', 'description' => 'T.', 'strict' => true]],
            'parameters not an object' => [['name' => 't', 'description' => 'T.', 'parameters' => 'x']],
            'unknown type' => [$parameter(['type' => 'array', 'description' => 'P.'])],
            'no type' => [$parameter(['description' => 'P.'])],
            'no parameter description' => [$parameter(['type' => 'boolean'])],
            'unknown parameter key' => [$parameter(['type' => 'boolean', 'description' => 'P.', 'default' => true])],
            'required not a bool' => [$parameter(['type' => 'boolean', 'description' => 'P.', 'required' => 'yes'])],
            'integer without bounds' => [$parameter(['type' => 'integer', 'description' => 'P.'])],
            'integer with a float bound' => [$parameter(['type' => 'integer', 'description' => 'P.', 'min' => 0.5, 'max' => 2])],
            'min over max' => [$parameter(['type' => 'number', 'description' => 'P.', 'min' => 5, 'max' => 1])],
            'bound too wide' => [$parameter(['type' => 'integer', 'description' => 'P.', 'min' => 0, 'max' => PHP_INT_MAX])],
            'string without max' => [$parameter(['type' => 'string', 'description' => 'P.'])],
            'string with max 0' => [$parameter(['type' => 'string', 'description' => 'P.', 'max' => 0])],
            'enum without values' => [$parameter(['type' => 'enum', 'description' => 'P.'])],
            'enum with empty values' => [$parameter(['type' => 'enum', 'description' => 'P.', 'values' => []])],
            'enum with numbers' => [$parameter(['type' => 'enum', 'description' => 'P.', 'values' => [3, 6]])],
            'enum with repeats' => [$parameter(['type' => 'enum', 'description' => 'P.', 'values' => ['a', 'a']])],
            'bad argument name' => [['name' => 't', 'description' => 'T.', 'parameters' => ['1st' => ['type' => 'boolean', 'description' => 'P.']]]],
        ];
    }

    /** @param  array<array-key, mixed>  $declaration */
    #[DataProvider('badDeclarations')]
    public function test_a_wrong_declaration_is_refused_at_once(array $declaration): void
    {
        $this->expectException(InvalidArgumentException::class);

        Tool::fromArray($declaration);
    }

    public function test_more_than_20_parameters_are_refused(): void
    {
        $tool = Tool::make('t', 'T.');
        for ($n = 1; $n <= 20; $n++) {
            $tool = $tool->boolean("p$n", 'P.');
        }
        $this->expectException(InvalidArgumentException::class);

        $tool->boolean('p21', 'P.');
    }

    public function test_a_parameter_declared_twice_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Tool::make('t', 'T.')->boolean('p', 'P.')->date('p', 'P.');
    }

    public function test_a_missing_or_broken_file_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Tool::fromFile(__DIR__.'/fixtures/missing.json');
    }

    public function test_broken_json_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Tool::fromJson('{"name": "t",');
    }
}
