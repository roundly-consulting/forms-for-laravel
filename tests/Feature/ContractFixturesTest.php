<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RoundlyConsulting\Forms\Events\FieldCreated;
use RoundlyConsulting\Forms\Events\FieldDeleted;
use RoundlyConsulting\Forms\Events\FieldUpdated;
use RoundlyConsulting\Forms\Events\FormCreated;
use RoundlyConsulting\Forms\Events\FormDeleted;
use RoundlyConsulting\Forms\Events\FormSubmitted;
use RoundlyConsulting\Forms\Events\FormUpdated;
use RoundlyConsulting\Forms\Events\GroupCreated;
use RoundlyConsulting\Forms\Events\GroupUpdated;
use RoundlyConsulting\Forms\Events\SubmissionApproved;
use RoundlyConsulting\Forms\Events\SubmissionRejected;
use RoundlyConsulting\Forms\Events\SubmissionStatusChanged;
use RoundlyConsulting\Forms\Facades\Forms;
use RoundlyConsulting\Forms\Models\Field;
use RoundlyConsulting\Forms\Models\Form;
use RoundlyConsulting\Forms\Models\FormSubmission;
use RoundlyConsulting\Forms\Models\Group;
use RoundlyConsulting\Forms\Models\Submission;
use RoundlyConsulting\Forms\Resolvers\DefaultResolver;
use RoundlyConsulting\Forms\Resources\FormResource;
use RoundlyConsulting\Forms\Tests\testable\CustomAutofill;
use RoundlyConsulting\Forms\Tests\testable\Reviewer;
use RoundlyConsulting\Forms\Tests\testable\Submitter;
use RoundlyConsulting\PackageToolkit\Enums\KeyType;

/*
 * The contract fixtures the Rust twin (forms-for-rust-laravel) copies byte-identical: the forms
 * tables' SQLite schema, the validation of stored rules (messages, labels, cross-field rules, size
 * rules by type, uploads, the field-type check in en + sk), condition visibility, the typed read
 * of stored values, and the rows, resources, events and errors of a fixed scenario. The cases'
 * inputs live in the fixtures themselves, so the twin replays exactly what PHP ran. Ids are
 * relative to the scenario's first row of each table; uuids are numbered in order of appearance.
 * Run with FORMS_WRITE_CONTRACT=1 to rewrite them. Only bigint keys on SQLite produce them.
 */

function formsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('FORMS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function formsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
}

/**
 * A form `f` from a case's field list: each field names its group (`g1` unless given; groups
 * are created in order of first mention).
 *
 * @param  list<array<string, mixed>>  $fields
 */
function formsContractForm(array $fields): Form
{
    $groups = [];

    foreach ($fields as $field) {
        $groups[$field['group'] ?? 'g1'][] = $field;
    }

    $definition = ['key' => 'f', 'name' => 'F', 'is_public' => true, 'groups' => []];

    foreach ($groups as $key => $groupFields) {
        $definition['groups'][] = [
            'key' => $key,
            'name' => strtoupper($key),
            'fields' => array_map(static fn (array $field): array => array_filter([
                'key' => $field['key'],
                'name' => $field['name'] ?? ucfirst($field['key']),
                'type' => $field['type'] ?? 'text',
                'validations' => $field['validations'] ?? null,
                'messages' => $field['messages'] ?? null,
                'conditions' => $field['conditions'] ?? null,
            ], static fn (mixed $value): bool => $value !== null), $groupFields),
        ];
    }

    Form::query()->where('key', 'f')->get()->each(fn (Form $form): ?bool => $form->forceDelete());

    Forms::sync([$definition]);

    return Forms::find('f');
}

/**
 * The request a case posts: its payload, and each upload (base64 contents) at its dotted path.
 *
 * @param  array<string, mixed>  $case
 */
function formsContractRequest(array $case): Request
{
    $files = [];

    foreach ($case['uploads'] ?? [] as $path => $upload) {
        data_set($files, $path, UploadedFile::fake()->createWithContent($upload['name'], (string) base64_decode($upload['base64'], true)));
    }

    return Request::create('t', 'POST', $case['payload'] ?? [], files: $files);
}

/** A typed value as `[kind, json]`, so a date never reads as a string. */
function formsContractTyped(mixed $value): array
{
    return match (true) {
        $value === null => ['null', null],
        is_bool($value) => ['bool', $value],
        is_int($value) => ['int', $value],
        is_float($value) => ['float', $value],
        is_array($value) => ['array', $value],
        $value instanceof DateTimeInterface => ['datetime', $value->format(DateTimeInterface::ATOM)],
        default => ['string', (string) $value],
    };
}

/** The message of the exception `$call` throws. */
function formsContractError(Closure $call): string
{
    try {
        $call();
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    throw new LogicException('Expected the call to throw.');
}

beforeEach(function (): void {
    if (Schema::getConnection()->getDriverName() !== 'sqlite' || KeyType::fromConfig('forms.key_type') !== KeyType::BigInt) {
        $this->markTestSkipped('The contract fixtures come from SQLite with bigint keys.');
    }
});

it('matches the schema contract fixture', function (): void {
    $tables = [];

    foreach (['forms', 'groups', 'fields', 'submissions', 'form_submissions'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    formsContract('schema.sqlite.json', formsContractJson($tables));
});

it('matches the validation contract fixture', function (): void {
    $png = base64_encode((string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==', true));
    $text = base64_encode(str_repeat('a', 2048));
    $pdf = base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n");

    $text1 = ['key' => 'a', 'validations' => ['required']];

    $cases = [
        ['name' => 'required missing', 'fields' => [$text1], 'payload' => []],
        ['name' => 'required empty string', 'fields' => [$text1], 'payload' => ['f' => ['g1' => ['a' => '']]]],
        ['name' => 'required whitespace', 'fields' => [$text1], 'payload' => ['f' => ['g1' => ['a' => '   ']]]],
        ['name' => 'required null', 'fields' => [$text1], 'payload' => ['f' => ['g1' => ['a' => null]]]],
        ['name' => 'required empty list', 'fields' => [$text1], 'payload' => ['f' => ['g1' => ['a' => []]]]],
        ['name' => 'required filled', 'fields' => [$text1], 'payload' => ['f' => ['g1' => ['a' => 'x']]]],
        ['name' => 'no rules is not validated', 'fields' => [['key' => 'a']], 'payload' => ['f' => ['g1' => ['a' => 'x']]]],
        ['name' => 'pipe string rule', 'fields' => [['key' => 'a', 'validations' => ['required|email']]], 'payload' => ['f' => ['g1' => ['a' => 'nope']]]],
        ['name' => 'email', 'fields' => [['key' => 'a', 'name' => 'Email address', 'validations' => ['required', 'email']]], 'payload' => ['f' => ['g1' => ['a' => 'not-an-email']]]],
        ['name' => 'email ok', 'fields' => [['key' => 'a', 'validations' => ['email']]], 'payload' => ['f' => ['g1' => ['a' => 'ann@example.com']]]],
        ['name' => 'nullable null', 'fields' => [['key' => 'a', 'validations' => ['nullable', 'email']]], 'payload' => ['f' => ['g1' => ['a' => null]]]],
        ['name' => 'null without nullable', 'fields' => [['key' => 'a', 'validations' => ['email']]], 'payload' => ['f' => ['g1' => ['a' => null]]]],
        ['name' => 'missing optional', 'fields' => [['key' => 'a', 'validations' => ['email', 'max:5']]], 'payload' => []],
        ['name' => 'empty string optional', 'fields' => [['key' => 'a', 'validations' => ['email']]], 'payload' => ['f' => ['g1' => ['a' => '']]]],
        ['name' => 'sometimes', 'fields' => [['key' => 'a', 'validations' => ['sometimes', 'required']]], 'payload' => []],
        ['name' => 'sometimes present', 'fields' => [['key' => 'a', 'validations' => ['sometimes', 'required']]], 'payload' => ['f' => ['g1' => ['a' => '']]]],
        ['name' => 'string max', 'fields' => [['key' => 'a', 'validations' => ['string', 'max:5']]], 'payload' => ['f' => ['g1' => ['a' => 'toolong']]]],
        ['name' => 'string min multibyte', 'fields' => [['key' => 'a', 'validations' => ['min:3']]], 'payload' => ['f' => ['g1' => ['a' => 'čšž']]]],
        ['name' => 'string min fails', 'fields' => [['key' => 'a', 'validations' => ['min:4']]], 'payload' => ['f' => ['g1' => ['a' => 'čšž']]]],
        ['name' => 'numeric max', 'fields' => [['key' => 'a', 'validations' => ['numeric', 'max:10']]], 'payload' => ['f' => ['g1' => ['a' => '11']]]],
        ['name' => 'numeric max ok', 'fields' => [['key' => 'a', 'validations' => ['numeric', 'max:10']]], 'payload' => ['f' => ['g1' => ['a' => '9.5']]]],
        ['name' => 'integer min', 'fields' => [['key' => 'a', 'validations' => ['integer', 'min:18']]], 'payload' => ['f' => ['g1' => ['a' => 17]]]],
        ['name' => 'numeric rule non numeric value', 'fields' => [['key' => 'a', 'validations' => ['numeric', 'max:3']]], 'payload' => ['f' => ['g1' => ['a' => 'abcd']]]],
        ['name' => 'size string', 'fields' => [['key' => 'a', 'validations' => ['size:3']]], 'payload' => ['f' => ['g1' => ['a' => 'ab']]]],
        ['name' => 'size numeric', 'fields' => [['key' => 'a', 'validations' => ['integer', 'size:3']]], 'payload' => ['f' => ['g1' => ['a' => '4']]]],
        ['name' => 'between string', 'fields' => [['key' => 'a', 'validations' => ['between:2,4']]], 'payload' => ['f' => ['g1' => ['a' => 'abcde']]]],
        ['name' => 'between numeric', 'fields' => [['key' => 'a', 'validations' => ['numeric', 'between:1,5']]], 'payload' => ['f' => ['g1' => ['a' => 6]]]],
        ['name' => 'array max items', 'fields' => [['key' => 'a', 'type' => 'multiselect', 'validations' => ['array', 'max:2']]], 'payload' => ['f' => ['g1' => ['a' => ['x', 'y', 'z']]]]],
        ['name' => 'array min items', 'fields' => [['key' => 'a', 'validations' => ['array', 'min:2']]], 'payload' => ['f' => ['g1' => ['a' => ['x']]]]],
        ['name' => 'array size', 'fields' => [['key' => 'a', 'validations' => ['array', 'size:2']]], 'payload' => ['f' => ['g1' => ['a' => ['x']]]]],
        ['name' => 'array between', 'fields' => [['key' => 'a', 'validations' => ['array', 'between:2,3']]], 'payload' => ['f' => ['g1' => ['a' => ['x']]]]],
        ['name' => 'string rule on number', 'fields' => [['key' => 'a', 'validations' => ['string']]], 'payload' => ['f' => ['g1' => ['a' => 5]]]],
        ['name' => 'integer rule', 'fields' => [['key' => 'a', 'validations' => ['integer']]], 'payload' => ['f' => ['g1' => ['a' => '1.5']]]],
        ['name' => 'integer rule leading zero', 'fields' => [['key' => 'a', 'validations' => ['integer']]], 'payload' => ['f' => ['g1' => ['a' => '05']]]],
        ['name' => 'integer rule ok', 'fields' => [['key' => 'a', 'validations' => ['integer']]], 'payload' => ['f' => ['g1' => ['a' => '-12']]]],
        ['name' => 'numeric rule', 'fields' => [['key' => 'a', 'validations' => ['numeric']]], 'payload' => ['f' => ['g1' => ['a' => '1e3x']]]],
        ['name' => 'numeric rule ok', 'fields' => [['key' => 'a', 'validations' => ['numeric']]], 'payload' => ['f' => ['g1' => ['a' => ' 1e3']]]],
        ['name' => 'boolean rule', 'fields' => [['key' => 'a', 'validations' => ['boolean']]], 'payload' => ['f' => ['g1' => ['a' => 'yes']]]],
        ['name' => 'boolean rule ok', 'fields' => [['key' => 'a', 'validations' => ['boolean']]], 'payload' => ['f' => ['g1' => ['a' => '0']]]],
        ['name' => 'array rule', 'fields' => [['key' => 'a', 'validations' => ['array']]], 'payload' => ['f' => ['g1' => ['a' => 'x']]]],
        ['name' => 'list rule', 'fields' => [['key' => 'a', 'validations' => ['list']]], 'payload' => ['f' => ['g1' => ['a' => ['k' => 'x']]]]],
        ['name' => 'in', 'fields' => [['key' => 'a', 'validations' => ['in:sm,md,lg']]], 'payload' => ['f' => ['g1' => ['a' => 'xl']]]],
        ['name' => 'in loose number', 'fields' => [['key' => 'a', 'validations' => ['in:1,2']]], 'payload' => ['f' => ['g1' => ['a' => 2]]]],
        ['name' => 'in array', 'fields' => [['key' => 'a', 'validations' => ['array', 'in:a,b']]], 'payload' => ['f' => ['g1' => ['a' => ['a', 'c']]]]],
        ['name' => 'not in', 'fields' => [['key' => 'a', 'validations' => ['not_in:admin,root']]], 'payload' => ['f' => ['g1' => ['a' => 'root']]]],
        ['name' => 'digits', 'fields' => [['key' => 'a', 'validations' => ['digits:4']]], 'payload' => ['f' => ['g1' => ['a' => '123']]]],
        ['name' => 'digits between', 'fields' => [['key' => 'a', 'validations' => ['digits_between:2,3']]], 'payload' => ['f' => ['g1' => ['a' => '1234']]]],
        ['name' => 'regex with pipe', 'fields' => [['key' => 'a', 'validations' => ['regex:/^(sm|md)$/']]], 'payload' => ['f' => ['g1' => ['a' => 'lg']]]],
        ['name' => 'regex ok', 'fields' => [['key' => 'a', 'validations' => ['regex:/^(sm|md)$/']]], 'payload' => ['f' => ['g1' => ['a' => 'md']]]],
        ['name' => 'not regex', 'fields' => [['key' => 'a', 'validations' => ['not_regex:/[0-9]/']]], 'payload' => ['f' => ['g1' => ['a' => 'a1']]]],
        ['name' => 'alpha dash', 'fields' => [['key' => 'a', 'validations' => ['alpha_dash']]], 'payload' => ['f' => ['g1' => ['a' => 'a b']]]],
        ['name' => 'alpha num', 'fields' => [['key' => 'a', 'validations' => ['alpha_num']]], 'payload' => ['f' => ['g1' => ['a' => 'a-1']]]],
        ['name' => 'url', 'fields' => [['key' => 'a', 'validations' => ['url']]], 'payload' => ['f' => ['g1' => ['a' => 'not a url']]]],
        ['name' => 'uuid', 'fields' => [['key' => 'a', 'validations' => ['uuid']]], 'payload' => ['f' => ['g1' => ['a' => 'nope']]]],
        ['name' => 'starts with', 'fields' => [['key' => 'a', 'validations' => ['starts_with:+421,+420']]], 'payload' => ['f' => ['g1' => ['a' => '0905']]]],
        ['name' => 'ends with', 'fields' => [['key' => 'a', 'validations' => ['ends_with:.sk']]], 'payload' => ['f' => ['g1' => ['a' => 'x.cz']]]],
        ['name' => 'lowercase', 'fields' => [['key' => 'a', 'validations' => ['lowercase']]], 'payload' => ['f' => ['g1' => ['a' => 'Abc']]]],
        ['name' => 'accepted', 'fields' => [['key' => 'a', 'validations' => ['accepted']]], 'payload' => ['f' => ['g1' => ['a' => 'no']]]],
        ['name' => 'accepted ok', 'fields' => [['key' => 'a', 'validations' => ['accepted']]], 'payload' => ['f' => ['g1' => ['a' => 'on']]]],
        ['name' => 'date', 'fields' => [['key' => 'a', 'validations' => ['date']]], 'payload' => ['f' => ['g1' => ['a' => 'not-a-date']]]],
        ['name' => 'date ok', 'fields' => [['key' => 'a', 'validations' => ['date']]], 'payload' => ['f' => ['g1' => ['a' => '2024-02-29']]]],
        ['name' => 'date format', 'fields' => [['key' => 'a', 'validations' => ['date_format:Y-m-d']]], 'payload' => ['f' => ['g1' => ['a' => '29.02.2024']]]],
        ['name' => 'after date', 'fields' => [['key' => 'a', 'validations' => ['date', 'after:2024-01-01']]], 'payload' => ['f' => ['g1' => ['a' => '2023-12-31']]]],
        ['name' => 'before or equal date', 'fields' => [['key' => 'a', 'validations' => ['before_or_equal:2024-01-01']]], 'payload' => ['f' => ['g1' => ['a' => '2024-01-02']]]],
        ['name' => 'after field', 'fields' => [
            ['key' => 'start', 'name' => 'Arrival', 'validations' => ['date']],
            ['key' => 'end', 'name' => 'Departure', 'validations' => ['date', 'after:f.g1.start']],
        ], 'payload' => ['f' => ['g1' => ['start' => '2024-05-02', 'end' => '2024-05-01']]]],
        ['name' => 'same field', 'fields' => [
            ['key' => 'p', 'name' => 'Password', 'validations' => ['required']],
            ['key' => 'r', 'name' => 'Repeat', 'validations' => ['same:f.g1.p']],
        ], 'payload' => ['f' => ['g1' => ['p' => 'a', 'r' => 'b']]]],
        ['name' => 'different field unlabelled', 'fields' => [
            ['key' => 'p'],
            ['key' => 'r', 'validations' => ['different:f.g1.p']],
        ], 'payload' => ['f' => ['g1' => ['p' => 'a', 'r' => 'a']]]],
        ['name' => 'confirmed', 'fields' => [['key' => 'pass', 'name' => 'Password', 'validations' => ['confirmed']]], 'payload' => ['f' => ['g1' => ['pass' => 'a', 'pass_confirmation' => 'b']]]],
        ['name' => 'confirmed ok', 'fields' => [['key' => 'pass', 'validations' => ['confirmed']]], 'payload' => ['f' => ['g1' => ['pass' => 'a', 'pass_confirmation' => 'a']]]],
        ['name' => 'required if', 'fields' => [
            ['key' => 'kind', 'name' => 'Kind', 'validations' => ['required']],
            ['key' => 'vat', 'name' => 'VAT', 'validations' => ['required_if:f.g1.kind,business']],
        ], 'payload' => ['f' => ['g1' => ['kind' => 'business']]]],
        ['name' => 'required if other group', 'fields' => [
            ['key' => 'kind', 'group' => 'g1'],
            ['key' => 'vat', 'name' => 'VAT', 'group' => 'g2', 'validations' => ['required_if:f.g1.kind,business']],
        ], 'payload' => ['f' => ['g1' => ['kind' => 'business']]]],
        ['name' => 'required with', 'fields' => [
            ['key' => 'phone', 'name' => 'Phone'],
            ['key' => 'prefix', 'name' => 'Prefix', 'validations' => ['required_with:f.g1.phone']],
        ], 'payload' => ['f' => ['g1' => ['phone' => '123']]]],
        ['name' => 'required without', 'fields' => [
            ['key' => 'email', 'name' => 'Email'],
            ['key' => 'phone', 'name' => 'Phone', 'validations' => ['required_without:f.g1.email']],
        ], 'payload' => []],
        ['name' => 'required unless', 'fields' => [
            ['key' => 'kind', 'name' => 'Kind'],
            ['key' => 'id', 'name' => 'ID', 'validations' => ['required_unless:f.g1.kind,person']],
        ], 'payload' => ['f' => ['g1' => ['kind' => 'company']]]],
        ['name' => 'gt field', 'fields' => [
            ['key' => 'min', 'name' => 'Minimum', 'validations' => ['integer']],
            ['key' => 'max', 'name' => 'Maximum', 'validations' => ['integer', 'gt:f.g1.min']],
        ], 'payload' => ['f' => ['g1' => ['min' => 5, 'max' => 3]]]],
        ['name' => 'bail', 'fields' => [['key' => 'a', 'validations' => ['bail', 'email', 'min:20']]], 'payload' => ['f' => ['g1' => ['a' => 'x']]]],
        ['name' => 'no bail', 'fields' => [['key' => 'a', 'validations' => ['email', 'min:20']]], 'payload' => ['f' => ['g1' => ['a' => 'x']]]],
        ['name' => 'custom messages', 'fields' => [['key' => 'a', 'name' => 'Name', 'validations' => ['required', 'max:3'], 'messages' => ['required' => 'Tell us your :attribute.', 'max' => 'At most :max, please.']]], 'payload' => []],
        ['name' => 'custom max message', 'fields' => [['key' => 'a', 'name' => 'Name', 'validations' => ['required', 'max:3'], 'messages' => ['required' => 'Tell us your :attribute.', 'max' => 'At most :max, please.']]], 'payload' => ['f' => ['g1' => ['a' => 'abcd']]]],
        ['name' => 'two fields two groups', 'fields' => [
            ['key' => 'a', 'group' => 'g1', 'validations' => ['required']],
            ['key' => 'a', 'group' => 'g2', 'validations' => ['required']],
        ], 'payload' => ['f' => ['g1' => ['a' => 'x']]]],
        ['name' => 'validated output', 'fields' => [
            ['key' => 'a', 'validations' => ['required']],
            ['key' => 'b', 'validations' => ['nullable']],
            ['key' => 'c'],
        ], 'payload' => ['f' => ['g1' => ['a' => 'x', 'b' => null, 'c' => 'y', 'd' => 'z']]]],
        ['name' => 'hidden field skipped', 'fields' => [
            ['key' => 'country'],
            ['key' => 'state', 'validations' => ['required'], 'conditions' => [['field' => 'country', 'operator' => '=', 'value' => 'US']]],
        ], 'payload' => ['f' => ['g1' => ['country' => 'CZ']]]],
        ['name' => 'shown field enforced', 'fields' => [
            ['key' => 'country'],
            ['key' => 'state', 'name' => 'State', 'validations' => ['required'], 'conditions' => [['field' => 'country', 'operator' => '=', 'value' => 'US']]],
        ], 'payload' => ['f' => ['g1' => ['country' => 'US']]]],
        ['name' => 'condition across groups', 'fields' => [
            ['key' => 'plan', 'group' => 'g1'],
            ['key' => 'seats', 'name' => 'Seats', 'group' => 'g2', 'validations' => ['required'], 'conditions' => [['field' => 'plan', 'operator' => 'in', 'value' => ['team', 'business']]]],
        ], 'payload' => ['f' => ['g1' => ['plan' => 'team']]]],
        ['name' => 'type number', 'fields' => [['key' => 'a', 'name' => 'Age', 'type' => 'number']], 'payload' => ['f' => ['g1' => ['a' => 'abc']]]],
        ['name' => 'type number decimal', 'fields' => [['key' => 'a', 'name' => 'Age', 'type' => 'number']], 'payload' => ['f' => ['g1' => ['a' => '1.5']]]],
        ['name' => 'type number ok', 'fields' => [['key' => 'a', 'type' => 'number']], 'payload' => ['f' => ['g1' => ['a' => '42']]]],
        ['name' => 'type float', 'fields' => [['key' => 'a', 'name' => 'Price', 'type' => 'decimal']], 'payload' => ['f' => ['g1' => ['a' => '1,5']]]],
        ['name' => 'type checkbox', 'fields' => [['key' => 'a', 'name' => 'Agree', 'type' => 'checkbox']], 'payload' => ['f' => ['g1' => ['a' => 'yes']]]],
        ['name' => 'type date', 'fields' => [['key' => 'a', 'name' => 'Born', 'type' => 'date']], 'payload' => ['f' => ['g1' => ['a' => 'someday']]]],
        ['name' => 'type multiselect', 'fields' => [['key' => 'a', 'name' => 'Tags', 'type' => 'multiselect']], 'payload' => ['f' => ['g1' => ['a' => 'x']]]],
        ['name' => 'type null skipped', 'fields' => [['key' => 'a', 'type' => 'number']], 'payload' => ['f' => ['g1' => ['a' => null]]]],
        ['name' => 'type sk', 'locale' => 'sk', 'fields' => [
            ['key' => 'a', 'name' => 'Vek', 'type' => 'number'],
            ['key' => 'b', 'name' => 'Súhlas', 'type' => 'toggle'],
            ['key' => 'c', 'name' => 'Dátum', 'type' => 'datetime'],
            ['key' => 'd', 'name' => 'Štítky', 'type' => 'tags'],
            ['key' => 'e', 'name' => 'Cena', 'type' => 'float'],
        ], 'payload' => ['f' => ['g1' => ['a' => 'x', 'b' => 'x', 'c' => 'x', 'd' => 'x', 'e' => 'x']]]],
        ['name' => 'rules before types', 'fields' => [
            ['key' => 'a', 'name' => 'Age', 'type' => 'number', 'validations' => ['required']],
            ['key' => 'b', 'name' => 'Size', 'type' => 'number'],
        ], 'payload' => ['f' => ['g1' => ['b' => 'x']]]],
        ['name' => 'file max kilobytes', 'fields' => [['key' => 'cv', 'name' => 'CV', 'type' => 'file', 'validations' => ['file', 'max:1']]], 'uploads' => ['f.g1.cv' => ['name' => 'cv.txt', 'base64' => $text]]],
        ['name' => 'file mimes', 'fields' => [['key' => 'cv', 'name' => 'CV', 'type' => 'file', 'validations' => ['required', 'mimes:pdf']]], 'uploads' => ['f.g1.cv' => ['name' => 'cv.png', 'base64' => $png]]],
        ['name' => 'file mimes ok', 'fields' => [['key' => 'cv', 'type' => 'file', 'validations' => ['required', 'mimes:pdf', 'max:10']]], 'uploads' => ['f.g1.cv' => ['name' => 'cv.pdf', 'base64' => $pdf]]],
        ['name' => 'file image', 'fields' => [['key' => 'photo', 'name' => 'Photo', 'type' => 'image', 'validations' => ['image']]], 'uploads' => ['f.g1.photo' => ['name' => 'a.pdf', 'base64' => $pdf]]],
        ['name' => 'file image ok', 'fields' => [['key' => 'photo', 'type' => 'image', 'validations' => ['required', 'image', 'mimetypes:image/png']]], 'uploads' => ['f.g1.photo' => ['name' => 'a.png', 'base64' => $png]]],
        ['name' => 'file required missing', 'fields' => [['key' => 'cv', 'name' => 'CV', 'type' => 'file', 'validations' => ['required', 'file']]], 'payload' => []],
        ['name' => 'file rule on text', 'fields' => [['key' => 'cv', 'name' => 'CV', 'type' => 'file', 'validations' => ['file']]], 'payload' => ['f' => ['g1' => ['cv' => 'x']]]],
        ['name' => 'file string rule', 'fields' => [['key' => 'cv', 'name' => 'CV', 'type' => 'file', 'validations' => ['string']]], 'uploads' => ['f.g1.cv' => ['name' => 'cv.pdf', 'base64' => $pdf]]],
    ];

    // Every other rule the stored validations may name, one field `a` (and an `Other` field `b`
    // for the rules that read another field).
    $one = static fn (string $name, array $validations, mixed $value, string $type = 'text'): array => [
        'name' => $name,
        'fields' => [['key' => 'a', 'type' => $type, 'validations' => $validations]],
        'payload' => ['f' => ['g1' => ['a' => $value]]],
    ];
    $two = static fn (string $name, array $validations, array $values): array => [
        'name' => $name,
        'fields' => [['key' => 'b', 'name' => 'Other'], ['key' => 'a', 'validations' => $validations]],
        'payload' => ['f' => ['g1' => $values]],
    ];
    $file = static fn (string $name, array $validations, string $client, string $base64): array => [
        'name' => $name,
        'fields' => [['key' => 'a', 'type' => 'file', 'validations' => $validations]],
        'uploads' => ['f.g1.a' => ['name' => $client, 'base64' => $base64]],
    ];

    $cases = [...$cases,
        $two('accepted if', ['accepted_if:f.g1.b,yes'], ['a' => 'no', 'b' => 'yes']),
        $two('accepted if other', ['accepted_if:f.g1.b,yes'], ['a' => 'no', 'b' => 'no']),
        $one('declined', ['declined'], 'yes'),
        $one('declined ok', ['declined'], 'off'),
        $two('declined if', ['declined_if:f.g1.b,yes'], ['a' => 'on', 'b' => 'yes']),
        $one('ascii', ['ascii'], 'čaj'),
        $one('ascii ok', ['ascii'], 'tea'),
        $one('alpha', ['alpha'], 'ab1'),
        $one('alpha unicode ok', ['alpha'], 'čaj'),
        $one('alpha ascii', ['alpha:ascii'], 'čaj'),
        $one('alpha num ascii', ['alpha_num:ascii'], 'č1'),
        $one('alpha dash ok', ['alpha_dash'], 'a-b_c1'),
        $one('after or equal', ['after_or_equal:2024-01-02'], '2024-01-01'),
        $one('before', ['before:2024-01-01'], '2024-01-02'),
        $one('date equals', ['date_equals:2024-01-01'], '2024-01-02'),
        $one('date format many', ['date_format:Y-m-d,d.m.Y'], '29.02.2024'),
        $one('array keys', ['array:x'], ['x' => 1, 'y' => 2]),
        $one('array keys ok', ['array:x,y'], ['x' => 1, 'y' => 2]),
        $one('required array keys', ['required_array_keys:x,y'], ['x' => 1]),
        $one('list ok', ['list'], ['a', 'b']),
        $one('contains', ['array', 'contains:x'], ['y']),
        $one('doesnt contain', ['array', 'doesnt_contain:x'], ['x']),
        $one('decimal', ['decimal:2'], '1.5'),
        $one('decimal ok', ['decimal:2'], '1.50'),
        $one('decimal range', ['decimal:1,3'], '1.2345'),
        $one('max digits', ['max_digits:3'], '12345'),
        $one('min digits', ['min_digits:3'], '12'),
        $one('distinct', ['array', 'distinct'], ['a', 'a'], 'multiselect'),
        $one('email filter', ['email:filter'], 'ann@localhost'),
        $one('email rfc ok', ['email:rfc'], 'ann@example.com'),
        $one('encoding', ['encoding:utf-8'], 'abc'),
        $one('exists', ['exists:forms,key'], 'zzz'),
        $one('exists ok', ['exists:forms,key'], 'f'),
        $one('unique', ['unique:forms,key'], 'f'),
        $one('unique ok', ['unique:forms,key'], 'zzz'),
        $one('filled', ['filled'], ''),
        $one('gt number', ['integer', 'gt:5'], 3),
        $two('lt field', ['integer', 'lt:f.g1.b'], ['a' => 9, 'b' => 3]),
        $two('gte field', ['integer', 'gte:f.g1.b'], ['a' => 2, 'b' => 3]),
        $two('lte field', ['integer', 'lte:f.g1.b'], ['a' => 4, 'b' => 3]),
        $two('gt string field', ['gt:f.g1.b'], ['a' => 'ab', 'b' => 'abc']),
        $one('uppercase', ['uppercase'], 'Ab'),
        $one('hex color', ['hex_color'], '#zzz'),
        $one('hex color ok', ['hex_color'], '#fff'),
        $two('in array', ['in_array:f.g1.b.*'], ['a' => 'x', 'b' => ['y', 'z']]),
        $one('in array keys', ['in_array_keys:x'], ['y' => 1]),
        $one('ip', ['ip'], '999.1.1.1'),
        $one('ipv4', ['ipv4'], '::1'),
        $one('ipv6', ['ipv6'], '1.2.3.4'),
        $one('mac address', ['mac_address'], 'zz'),
        $one('json', ['json'], '{bad'),
        $one('json ok', ['json'], '{"a":1}'),
        $one('missing', ['missing'], 'x'),
        $two('missing if', ['missing_if:f.g1.b,x'], ['a' => 'y', 'b' => 'x']),
        $two('missing unless', ['missing_unless:f.g1.b,x'], ['a' => 'y', 'b' => 'z']),
        $two('missing with', ['missing_with:f.g1.b'], ['a' => 'y', 'b' => 'z']),
        $two('missing with all', ['missing_with_all:f.g1.b'], ['a' => 'y', 'b' => 'z']),
        $one('multiple of', ['multiple_of:5'], 12),
        $one('multiple of ok', ['multiple_of:0.5'], '2.5'),
        ['name' => 'present', 'fields' => [['key' => 'a', 'validations' => ['present']]], 'payload' => []],
        $two('present if', ['present_if:f.g1.b,x'], ['b' => 'x']),
        $two('present unless', ['present_unless:f.g1.b,x'], ['b' => 'y']),
        $two('present with', ['present_with:f.g1.b'], ['b' => 'y']),
        $two('present with all', ['present_with_all:f.g1.b'], ['b' => 'y']),
        $two('required if accepted', ['required_if_accepted:f.g1.b'], ['b' => 'yes']),
        $two('required if declined', ['required_if_declined:f.g1.b'], ['b' => 'no']),
        $two('required with all', ['required_with_all:f.g1.b'], ['b' => 'y']),
        $two('required without all', ['required_without_all:f.g1.b'], []),
        $two('required if null', ['required_if:f.g1.b,null'], ['b' => null]),
        $one('prohibited', ['prohibited'], 'x'),
        $two('prohibited if', ['prohibited_if:f.g1.b,x'], ['a' => 'y', 'b' => 'x']),
        $two('prohibited if accepted', ['prohibited_if_accepted:f.g1.b'], ['a' => 'y', 'b' => 'yes']),
        $two('prohibited if declined', ['prohibited_if_declined:f.g1.b'], ['a' => 'y', 'b' => 'no']),
        $two('prohibited unless', ['prohibited_unless:f.g1.b,x'], ['a' => 'y', 'b' => 'z']),
        $two('prohibits', ['prohibits:f.g1.b'], ['a' => 'y', 'b' => 'z']),
        $one('exclude', ['exclude'], 'x'),
        $two('exclude if', ['exclude_if:f.g1.b,x', 'integer'], ['a' => 'y', 'b' => 'x']),
        $two('exclude unless', ['exclude_unless:f.g1.b,x', 'integer'], ['a' => 'y', 'b' => 'z']),
        $two('exclude with', ['exclude_with:f.g1.b', 'integer'], ['a' => 'y', 'b' => 'z']),
        $two('exclude without', ['exclude_without:f.g1.b', 'integer'], ['a' => 'y']),
        $one('doesnt start with', ['doesnt_start_with:ab'], 'abc'),
        $one('doesnt end with', ['doesnt_end_with:bc'], 'abc'),
        $one('timezone', ['timezone'], 'Mars/Base'),
        $one('timezone ok', ['timezone'], 'Europe/Bratislava'),
        $one('ulid', ['ulid'], 'x'),
        $one('ulid ok', ['ulid'], '01ARZ3NDEKTSV4RRFFQ69G5FAV'),
        $one('url protocol', ['url:https'], 'http://a.com'),
        $one('uuid version', ['uuid:4'], '0193e6a4-0000-7000-8000-000000000001'),
        $one('uuid nil', ['uuid:nil'], '00000000-0000-0000-0000-000000000000'),
        $one('integer strict', ['integer:strict'], '5'),
        $one('numeric strict', ['numeric:strict'], '5'),
        $one('boolean strict', ['boolean:strict'], 1),
        $one('accepted number', ['accepted'], 1),
        $one('not in array', ['array', 'not_in:x'], ['x']),
        $one('nullable string', ['nullable', 'string'], null),
        $one('starts with ok', ['starts_with:a'], 'abc'),
        $one('same missing other', ['same:f.g1.zz'], 'x'),
        $file('file size', ['file', 'size:2'], 'a.txt', $text),
        $file('file between', ['file', 'between:3,4'], 'a.txt', $text),
        $file('file min', ['file', 'min:3'], 'a.txt', $text),
        $file('file extensions', ['extensions:pdf'], 'a.png', $png),
        $file('file mimetypes', ['mimetypes:application/pdf'], 'a.png', $png),
        $file('file dimensions', ['dimensions:min_width=2'], 'a.png', $png),
        $file('file dimensions ok', ['dimensions:width=1,height=1,ratio=1'], 'a.png', $png),
        $file('file image on text', ['image'], 'a.txt', $text),
        $file('file mimes jpg alias', ['mimes:jpg'], 'a.png', $png),
        ['name' => 'unknown rule', 'fields' => [['key' => 'a', 'validations' => ['no_such_rule']]], 'payload' => ['f' => ['g1' => ['a' => 'x']]]],
    ];

    $results = [];

    foreach ($cases as $case) {
        App::setLocale($case['locale'] ?? 'en');
        $form = formsContractForm($case['fields']);

        try {
            $validated = Forms::validate($form, formsContractRequest($case));
            // An upload is not JSON: it reads as its client name.
            array_walk_recursive($validated, static function (mixed &$value): void {
                if ($value instanceof UploadedFile) {
                    $value = ['upload' => $value->getClientOriginalName()];
                }
            });
            $outcome = ['validated' => $validated];
        } catch (ValidationException $e) {
            $outcome = ['errors' => $e->errors()];
        } catch (BadMethodCallException) {
            $outcome = ['unsupported' => true];
        }

        $results[] = array_merge($case, $outcome);
        App::setLocale('en');
    }

    formsContract('validation.json', formsContractJson(['cases' => $results]));
});

it('matches the conditions contract fixture', function (): void {
    $operators = [
        ['operator' => '=', 'value' => 'US'],
        ['operator' => '=', 'value' => '1'],
        ['operator' => '=', 'value' => 1],
        ['operator' => '=', 'value' => true],
        ['operator' => '=', 'value' => null],
        ['operator' => '!=', 'value' => 'US'],
        ['operator' => '!=', 'value' => 0],
        ['operator' => 'in', 'value' => ['US', 'CA']],
        ['operator' => 'in', 'value' => [1, 2]],
        ['operator' => 'in', 'value' => 'US'],
        ['operator' => 'not_in', 'value' => ['US', 'CA']],
        ['operator' => 'not_in', 'value' => 'US'],
        ['operator' => 'filled', 'value' => null],
        ['operator' => 'empty', 'value' => null],
        ['operator' => 'unknown', 'value' => 'US'],
    ];
    $inputs = ['US', 'us', 'CA', '1', 1, '1.0', 0, '0', '', '  ', null, true, false, ['US'], [], 'abc'];

    $cases = [];

    foreach ($operators as $index => $condition) {
        $form = formsContractForm([
            ['key' => 'country'],
            ['key' => 'state', 'conditions' => [['field' => 'country'] + $condition]],
        ]);
        $state = $form->groups->first()->fields->firstWhere('key', 'state');

        foreach ($inputs as $input) {
            $cases[] = [
                'condition' => $condition,
                'input' => $input,
                'visible' => $state->isVisible(['f' => ['g1' => ['country' => $input]]]),
            ];
        }

        $cases[] = ['condition' => $condition, 'input' => '(missing)', 'visible' => $state->isVisible(['f' => ['g1' => []]])];
    }

    // References: a bare key in another group, `group.field`, an unknown key, several conditions.
    $form = formsContractForm([
        ['key' => 'plan', 'group' => 'g1'],
        ['key' => 'plan', 'group' => 'g3'],
        ['key' => 'seats', 'group' => 'g2', 'conditions' => [['field' => 'plan', 'value' => 'team']]],
        ['key' => 'exact', 'group' => 'g2', 'conditions' => [['field' => 'g3.plan', 'value' => 'team']]],
        ['key' => 'ghost', 'group' => 'g2', 'conditions' => [['field' => 'nothing', 'operator' => 'empty']]],
        ['key' => 'both', 'group' => 'g2', 'conditions' => [['field' => 'plan', 'value' => 'team'], ['field' => 'g3.plan', 'operator' => 'filled']]],
        ['key' => 'own', 'group' => 'g3', 'conditions' => [['field' => 'plan', 'value' => 'team']]],
        ['key' => 'junk', 'group' => 'g3', 'conditions' => ['not-a-condition', ['operator' => 'empty']]],
    ]);
    $payloads = [
        ['g1' => ['plan' => 'team']],
        ['g3' => ['plan' => 'team']],
        ['g1' => ['plan' => 'team'], 'g3' => ['plan' => 'solo']],
        [],
    ];
    $references = [];

    foreach ($form->groups as $group) {
        foreach ($group->fields as $field) {
            if ($field->conditions === null) {
                continue;
            }

            foreach ($payloads as $payload) {
                $references[] = [
                    'field' => $group->key.'.'.$field->key,
                    'input' => $payload,
                    'visible' => $field->isVisible(['f' => $payload]),
                ];
            }
        }
    }

    formsContract('conditions.json', formsContractJson(['operators' => $cases, 'references' => [
        'fields' => [
            ['key' => 'plan', 'group' => 'g1'],
            ['key' => 'plan', 'group' => 'g3'],
            ['key' => 'seats', 'group' => 'g2', 'conditions' => [['field' => 'plan', 'value' => 'team']]],
            ['key' => 'exact', 'group' => 'g2', 'conditions' => [['field' => 'g3.plan', 'value' => 'team']]],
            ['key' => 'ghost', 'group' => 'g2', 'conditions' => [['field' => 'nothing', 'operator' => 'empty']]],
            ['key' => 'both', 'group' => 'g2', 'conditions' => [['field' => 'plan', 'value' => 'team'], ['field' => 'g3.plan', 'operator' => 'filled']]],
            ['key' => 'own', 'group' => 'g3', 'conditions' => [['field' => 'plan', 'value' => 'team']]],
            ['key' => 'junk', 'group' => 'g3', 'conditions' => ['not-a-condition', ['operator' => 'empty']]],
        ],
        'cases' => $references,
    ]]));
});

it('matches the casts contract fixture', function (): void {
    config()->set('app.timezone', 'UTC');
    date_default_timezone_set('UTC');

    $raws = [
        null, '', 'abc', '42', '-7', '05', '1.5', '1e3', ' 12', 42, 1.0, 1.5, -0.0, true, false,
        '1', '0', 'true', 'false', 'yes', 'no', 'on', 'off', 'null', '2024-02-29', '2024-02-29 13:45:00',
        '2024-02-29T13:45:00+02:00', 'not a date', '["a","b"]', '{"k":"v"}', '[1', '"x"', ['a', 'b'], ['k' => 'v'], [],
    ];
    $types = ['text', 'number', 'range', 'float', 'decimal', 'checkbox', 'toggle', 'date', 'datetime', 'multiselect', 'tags', 'time', 'unknown'];

    $cases = [];

    foreach ($types as $type) {
        $field = new Field(['type' => $type]);

        foreach ($raws as $raw) {
            $cases[] = ['type' => $type, 'raw' => $raw, 'typed' => formsContractTyped($field->castStoredValue($raw))];
        }
    }

    formsContract('casts.json', formsContractJson(['cases' => $cases]));
});

it('matches the wire contract fixture', function (): void {
    Storage::fake('public');
    Storage::fake('local');
    config()->set('forms.approvals.enabled', true);

    if (! Schema::hasTable('reviewers')) {
        Schema::create('reviewers', function ($table): void {
            $table->id();
            $table->timestamps();
        });
    }

    $events = [];
    $record = static function (string $name, array $payload) use (&$events): void {
        $events[] = ['event' => $name] + $payload;
    };

    Event::listen(FormCreated::class, static fn (FormCreated $e) => $record('FormCreated', ['form' => $e->form->key]));
    Event::listen(FormUpdated::class, static fn (FormUpdated $e) => $record('FormUpdated', ['form' => $e->form->key]));
    Event::listen(FormDeleted::class, static fn (FormDeleted $e) => $record('FormDeleted', ['form' => $e->form->key]));
    Event::listen(GroupCreated::class, static fn (GroupCreated $e) => $record('GroupCreated', ['group' => $e->group->key]));
    Event::listen(GroupUpdated::class, static fn (GroupUpdated $e) => $record('GroupUpdated', ['group' => $e->group->key]));
    Event::listen(FieldCreated::class, static fn (FieldCreated $e) => $record('FieldCreated', ['field' => $e->field->key]));
    Event::listen(FieldUpdated::class, static fn (FieldUpdated $e) => $record('FieldUpdated', ['field' => $e->field->key]));
    Event::listen(FieldDeleted::class, static fn (FieldDeleted $e) => $record('FieldDeleted', ['field' => $e->field->key]));
    Event::listen(FormSubmitted::class, static fn (FormSubmitted $e) => $record('FormSubmitted', ['form' => $e->form->key, 'fields' => $e->fieldCount]));
    Event::listen(SubmissionStatusChanged::class, static fn (SubmissionStatusChanged $e) => $record('SubmissionStatusChanged', ['from' => $e->from->value, 'to' => $e->to->value]));
    Event::listen(SubmissionApproved::class, static fn (SubmissionApproved $e) => $record('SubmissionApproved', ['status' => $e->submission->status->value]));
    Event::listen(SubmissionRejected::class, static fn (SubmissionRejected $e) => $record('SubmissionRejected', ['actor' => $e->actor?->getKey()]));

    $uuids = [];
    $uuid = static function (?string $value) use (&$uuids): ?string {
        if ($value === null) {
            return null;
        }

        if (! array_key_exists($value, $uuids)) {
            $uuids[$value] = 'U'.(count($uuids) + 1);
        }

        return $uuids[$value];
    };

    $wire = [];
    $at = static fn (string $time) => CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-01-01 '.$time, 'UTC'));
    $at('09:00:00');

    // 1. Sync a declared definition (the config shape), then sync a changed copy.
    $definition = [
        'key' => 'contact',
        'name' => 'Contact',
        'is_public' => true,
        'expires_at' => '2099-01-02 03:04:05',
        'groups' => [
            ['key' => 'about', 'name' => 'About you', 'fields' => [
                ['key' => 'name', 'name' => 'Name', 'rules' => ['required', 'max:50'], 'help' => 'Your full name', 'autofill' => CustomAutofill::class],
                ['key' => 'email', 'name' => 'Email', 'type' => 'email', 'validations' => ['required', 'email'], 'messages' => ['email' => 'Check your :attribute.']],
                ['key' => 'size', 'name' => 'Size', 'type' => 'select', 'options' => ['sm' => 'Small', 'md' => 'Medium', 'lg' => 'Large', '10' => 'Ten']],
                ['key' => 'age', 'name' => 'Age', 'type' => 'number', 'autofill' => '30'],
            ]],
            ['key' => 'more', 'name' => 'More', 'order' => 5, 'fields' => [
                ['key' => 'kind', 'name' => 'Kind'],
                ['key' => 'vat', 'name' => 'VAT', 'conditions' => [['field' => 'kind', 'value' => 'business']], 'validations' => ['required'], 'order' => 0],
                ['key' => 'name', 'name' => 'Company name'],
                ['key' => 'agree', 'name' => 'Agree', 'type' => 'checkbox'],
                ['key' => 'born', 'name' => 'Born', 'type' => 'date'],
            ]],
        ],
    ];

    $wire['synced'] = Forms::sync([$definition]);

    $changed = $definition;
    $changed['name'] = 'Contact us';
    $changed['groups'][1]['fields'][2]['name'] = 'Company';
    $changed['groups'][1]['fields'][] = ['key' => 'note', 'name' => 'Note', 'type' => 'textarea'];
    $wire['resynced'] = Forms::sync([$changed]);

    $form = Forms::find('contact');
    $firstForm = (int) $form->getKey();
    $firstGroup = (int) Group::query()->withTrashed()->min('id');
    $firstField = (int) Field::query()->withTrashed()->min('id');

    $wire['rows']['forms'] = Form::query()->withTrashed()->orderBy('id')->get()->map(static fn (Form $f): array => [
        'id' => $f->id - $firstForm + 1,
        'key' => $f->key,
        'name' => $f->name,
        'expires_at' => $f->expires_at?->format('Y-m-d H:i:s'),
        'is_public' => $f->is_public,
        'deleted_token' => $f->deleted_token,
    ])->all();
    $wire['rows']['groups'] = Group::query()->withTrashed()->orderBy('id')->get()->map(static fn (Group $g): array => [
        'id' => $g->id - $firstGroup + 1,
        'key' => $g->key,
        'name' => $g->name,
        'order' => $g->order,
    ])->all();
    $wire['rows']['fields'] = Field::query()->withTrashed()->orderBy('id')->get()->map(static fn (Field $f): array => [
        'id' => $f->id - $firstField + 1,
        'group_id' => $f->group_id - $firstGroup + 1,
        'key' => $f->key,
        'name' => $f->name,
        'help' => $f->help,
        'type' => $f->type,
        'autofill' => $f->autofill,
        'options' => $f->getRawOriginal('options') === null ? null : json_decode((string) $f->getRawOriginal('options'), true),
        'validations' => $f->validations,
        'conditions' => $f->conditions,
        'messages' => $f->messages,
        'order' => $f->order,
    ])->all();

    // 2. The resources.
    $wire['resource'] = (new FormResource($form))->resolve();
    $wire['resource_without_groups'] = (new FormResource(Form::query()->find($form->getKey())))->resolve();

    // 3. Validation errors through submit-time validation of the stored rules.
    $request = static fn (array $values): Request => Request::create('t', 'POST', ['contact' => $values]);

    try {
        Forms::validate($form, $request(['about' => ['email' => 'nope', 'age' => 'x'], 'more' => ['kind' => 'business']]));
    } catch (ValidationException $e) {
        $wire['errors'] = $e->errors();
    }

    // 4. Submit as a sender: the hidden field's value is dropped, the values come back typed.
    $sender = Submitter::query()->create();
    $firstSubmission = null;

    $at('10:00:00');
    $submitted = Forms::submit($form, $request([
        'about' => ['name' => 'Ann', 'email' => 'ann@example.com', 'size' => 'md', 'age' => '41'],
        'more' => ['kind' => 'person', 'vat' => 'SK123', 'name' => 'Acme', 'agree' => '1', 'born' => '1983-04-05'],
    ]), $sender);
    $wire['submitted'] = ['uuid' => $uuid($submitted->uuid), 'field_count' => $submitted->fieldCount];

    // 5. A draft, resumed, then finalized.
    $at('10:01:00');
    $draft = Forms::draft($form, $request(['about' => ['name' => 'Bo']]), $sender);
    $at('10:02:00');
    $resumed = Forms::draft($form, $request(['about' => ['name' => 'Bo', 'email' => 'bo@example.com'], 'more' => ['kind' => 'business', 'vat' => 'CZ9']]), $sender, $draft->uuid);
    $wire['drafted'] = ['uuid' => $uuid($draft->uuid), 'resumed' => $uuid($resumed->uuid), 'field_count' => $resumed->fieldCount];
    $at('10:03:00');
    $wire['finalized'] = ['uuid' => $uuid(Forms::finalize($draft->uuid)->uuid)];

    // 6. A direct row with its own uuid, joining a new final submission.
    $at('10:04:00');
    $direct = Forms::createSubmission($form->groups->first()->fields->first(), ['value' => 'Imported'], null, '0193e6a4-0000-7000-8000-000000000001');
    $uuid($direct->uuid);

    $firstSubmission = (int) Submission::query()->withTrashed()->min('id');
    $firstAggregate = (int) FormSubmission::query()->withTrashed()->min('id');

    $wire['rows']['submissions'] = Submission::query()->with('field')->orderBy('id')->get()->map(static fn (Submission $s): array => [
        'id' => $s->id - $firstSubmission + 1,
        'uuid' => $uuid($s->uuid),
        'form_submission_id' => $s->form_submission_id === null ? null : $s->form_submission_id - $firstAggregate + 1,
        'sender_type' => $s->sender_type === null ? null : 'submitter',
        'sender_id' => $s->sender_id === null ? null : 1,
        'field_id' => $s->field_id - $firstField + 1,
        'value' => $s->value,
        'status' => $s->status?->value,
    ])->all();
    $wire['rows']['form_submissions'] = FormSubmission::query()->orderBy('id')->get()->map(static fn (FormSubmission $s): array => [
        'id' => $s->id - $firstAggregate + 1,
        'uuid' => $uuid($s->uuid),
        'sender_type' => $s->sender_type === null ? null : 'submitter',
        'sender_id' => $s->sender_id === null ? null : 1,
        'status' => $s->status->value,
    ])->all();

    $assembled = static fn ($submission): array => [
        'uuid' => $uuid($submission->uuid),
        'values' => array_map(formsContractTyped(...), $submission->values),
        'sender' => $submission->senderId === null ? null : 1,
    ];
    $wire['assembled'] = Forms::submissions($form)->oldest()->get()->map($assembled)->all();
    $wire['assembled_with_drafts_for_sender'] = Forms::submissions($form)->forSender($sender)->withDrafts()->oldest()->get()->map($assembled)->all();

    $at('10:05:00');

    // 7. The review flow: open, then approve; a second submission rejected.
    $reviewer = Reviewer::query()->create();
    Forms::review($submitted->uuid)->requiring([$reviewer])->open();
    $reviewer->approve(Forms::submission($submitted->uuid)->model());

    $other = Forms::submission($draft->uuid)->model();
    Forms::review($other)->requiring([$reviewer])->any()->open();
    $reviewer->reject($other, 'no');

    $wire['statuses'] = FormSubmission::query()->orderBy('id')->get()->map(static fn (FormSubmission $s): array => [
        'uuid' => $uuid($s->uuid),
        'status' => $s->status->value,
    ])->all();
    $wire['approved'] = Forms::submissions($form)->approved()->count();
    $wire['rejected'] = Forms::submissions($form)->rejected()->count();

    // 8. Soft delete frees the key; the trashed form keeps its token.
    $form->delete();
    $wire['trashed_token_is_id'] = $form->fresh()?->deleted_token === $form->getKey();
    Forms::define('contact', 'Contact again')->public()->create();

    $wire['events'] = $events;

    // 9. Errors, in en and sk.
    $closed = Form::factory()->create(['key' => 'closed', 'is_public' => false]);
    $draftAggregate = FormSubmission::factory()->draft()->create(['uuid' => '0193e6a4-0000-7000-8000-0000000000aa']);
    $errors = [];

    foreach (['en', 'sk'] as $locale) {
        App::setLocale($locale);
        $errors[$locale] = [
            'form_not_found' => formsContractError(static fn () => Forms::find('missing')),
            'submission_closed' => formsContractError(static fn () => Forms::submit($closed, Request::create('t'))),
            'draft_not_found' => formsContractError(static fn () => Forms::finalize('not-a-uuid')),
            'submission_not_found' => formsContractError(static fn () => Forms::submission('0193e6a4-0000-7000-8000-00000000ffff')->model()),
            'unresolvable_field' => formsContractError(static function (): void {
                config()->set('forms.fields', []);

                try {
                    (new Field(['type' => 'odd']))->resolver();
                } finally {
                    config()->set('forms.fields', ['default' => DefaultResolver::class]);
                }
            }),
            'reviews_disabled' => formsContractError(static function () use ($submitted): void {
                config()->set('forms.approvals.enabled', false);

                try {
                    Forms::review($submitted->uuid)->open();
                } finally {
                    config()->set('forms.approvals.enabled', true);
                }
            }),
            'submission_not_reviewable' => formsContractError(static fn () => Forms::review($draftAggregate)->requiring([new Reviewer])->open()),
            'submission_review_without_reviewers' => formsContractError(static fn () => Forms::review($submitted->uuid)->open()),
            'invalid_field_value' => (string) trans('forms::messages.invalid_field_value', ['attribute' => 'Age', 'type' => (string) trans('forms::messages.types.integer')]),
        ];
    }

    App::setLocale('en');
    CarbonImmutable::setTestNow();
    // A uuid reads as its number in order of appearance.
    array_walk_recursive($errors, static function (string &$message) use (&$uuids): void {
        $message = str_replace(array_keys($uuids), array_values($uuids), $message);
    });
    $wire['messages'] = $errors;

    formsContract('wire.json', formsContractJson($wire));
});
