<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use RoundlyConsulting\Forms\Exceptions\DraftNotFoundException;
use RoundlyConsulting\Forms\Exceptions\SubmissionNotFoundException;
use RoundlyConsulting\Forms\Facades\Forms;
use RoundlyConsulting\Forms\GroupBuilder;
use RoundlyConsulting\Forms\Models\FormSubmission;

function trashableForm(): void
{
    Forms::define('trash', 'Trash')
        ->public()
        ->group('g', 'G', function (GroupBuilder $g): void {
            $g->field('name', 'Name');
        })
        ->create();
}

it('answers not found when a trashed draft is resumed', function () {
    trashableForm();
    $form = Forms::find('trash');
    $draft = Forms::draft($form, Request::create('t', parameters: ['trash' => ['g' => ['name' => 'Ann']]]));
    FormSubmission::query()->where('uuid', $draft->uuid)->firstOrFail()->delete();

    expect(fn () => Forms::draft($form, Request::create('t'), uuid: $draft->uuid))
        ->toThrow(DraftNotFoundException::class);
});

it('answers not found when a row joins a trashed submission', function () {
    trashableForm();
    $form = Forms::find('trash');
    $result = Forms::submit($form, Request::create('t', parameters: ['trash' => ['g' => ['name' => 'Ann']]]));
    FormSubmission::query()->where('uuid', $result->uuid)->firstOrFail()->delete();

    expect(fn () => Forms::createSubmission($form->fields()->firstOrFail(), ['value' => 'x'], uuid: $result->uuid))
        ->toThrow(SubmissionNotFoundException::class);
});
