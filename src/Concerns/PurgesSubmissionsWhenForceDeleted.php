<?php

declare(strict_types=1);

namespace RoundlyConsulting\Forms\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use RoundlyConsulting\Forms\Models\Submission;
use RoundlyConsulting\Forms\Support\SubmissionModel;

/**
 * Force-deletes a form's, group's or field's submission rows (trashed ones too) one model at a
 * time before the model itself goes, so each row's `forceDeleted` hook purges its uploads. The
 * database cascade that would remove the rows otherwise fires no model event, leaving the files
 * and media rows behind.
 *
 * @internal
 *
 * @mixin Model
 */
trait PurgesSubmissionsWhenForceDeleted
{
    public static function bootPurgesSubmissionsWhenForceDeleted(): void
    {
        static::forceDeleting(static function (Model $model): void {
            /** @var Model&self $model */
            SubmissionModel::class()::query()
                ->withTrashed()
                ->where($model->submissionsColumn(), $model->getKey())
                ->chunkById(500, static function (Collection $rows): void {
                    $rows->each(static fn (Submission $row): ?bool => $row->forceDelete());
                });
        });
    }

    /** The submission rows' column holding this model's key (`form_id`, `group_id`, `field_id`). */
    abstract protected function submissionsColumn(): string;
}
