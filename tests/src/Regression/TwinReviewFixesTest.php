<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RoundlyConsulting\Forms\Exceptions\ReviewsDisabledException;
use RoundlyConsulting\Forms\Facades\Forms;
use RoundlyConsulting\Forms\GroupBuilder;
use RoundlyConsulting\Forms\Models\Field;
use RoundlyConsulting\Forms\Models\Group;
use RoundlyConsulting\Forms\Models\Submission;
use RoundlyConsulting\MediaLibrary\Models\Media;

it('never lets an upload stand in for a plain value', function () {
    Storage::fake('local');
    Forms::define('cv', 'CV')
        ->public()
        ->group('apply', 'Apply', function (GroupBuilder $g): void {
            $g->field('name', 'Name')->rules(['required', 'max:10']);
        })
        ->create();

    // A blank value lets the file win in `all()`: `required` would pass while '' is stored.
    $request = Request::create(
        't',
        'POST',
        ['cv' => ['apply' => ['name' => '']]],
        files: ['cv' => ['apply' => ['name' => UploadedFile::fake()->create('a.txt', 1)]]],
    );

    expect(fn () => Forms::validate(Forms::find('cv'), $request))
        ->toThrow(ValidationException::class);
});

it('purges the uploads of a force-deleted form, group or field', function () {
    Storage::fake('local');

    foreach (['a', 'b', 'c'] as $key) {
        Forms::define($key, 'Uploads')
            ->public()
            ->group('g', 'G', function (GroupBuilder $g): void {
                $g->field('doc', 'Doc')->type('file');
            })
            ->create();

        Forms::submit(Forms::find($key), Request::create('t', 'POST', files: [
            $key => ['g' => ['doc' => UploadedFile::fake()->create('a.pdf', 4, 'application/pdf')]],
        ]));
    }

    $paths = Media::query()->get()->map(fn (Media $media): string => $media->getPath());
    expect($paths)->toHaveCount(3);
    $paths->each(fn (string $path) => Storage::disk('local')->assertExists($path));

    Forms::find('a')->forceDelete();
    Group::query()->whereHas('form', fn ($q) => $q->where('key', 'b'))->sole()->forceDelete();
    Field::query()->whereHas('group.form', fn ($q) => $q->where('key', 'c'))->sole()->forceDelete();

    expect(Submission::query()->withTrashed()->count())->toBe(0)
        ->and(Media::query()->count())->toBe(0);
    $paths->each(fn (string $path) => Storage::disk('local')->assertMissing($path));
});

it('locks the draft it resumes', function () {
    Forms::define('apply', 'Application')
        ->public()
        ->group('g', 'G', function (GroupBuilder $g): void {
            $g->field('name', 'Name');
        })
        ->create();
    $form = Forms::find('apply');
    $draft = Forms::draft($form, Request::create('t', 'POST', ['apply' => ['g' => ['name' => 'Ann']]]));

    $locked = [];
    DB::listen(function ($query) use (&$locked): void {
        if (str_contains($query->sql, 'form_submissions') && str_contains(strtolower($query->sql), 'for update')) {
            $locked[] = $query->sql;
        }
    });
    Forms::draft($form, Request::create('t', 'POST', ['apply' => ['g' => ['name' => 'Bob']]]), uuid: $draft->uuid);

    expect($locked)->not->toBeEmpty();
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite has no row locks');

it('names the setting that turns reviews on', function () {
    expect(ReviewsDisabledException::make()->getMessage())->toContain('forms.approvals.enabled');
    app()->setLocale('sk');
    expect(ReviewsDisabledException::make()->getMessage())->toContain('forms.approvals.enabled');
});
