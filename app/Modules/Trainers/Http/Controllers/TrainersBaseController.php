<?php

namespace App\Modules\Trainers\Http\Controllers;

use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Http\Controllers\AccessController;
use App\Modules\Trainers\Models\Trainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Shared by the trainers module's staff controllers: the route's permission is checked by access.gate, and again here
 * on the record (AccessEngine::can). Every record is looked up inside the person's organization: another
 * organization's trainer (or its work) is "not found".
 */
abstract class TrainersBaseController extends AccessController
{
    /** The organization's trainer the person may act on with this permission: 404 when not found, 403 when not allowed */
    protected function trainer(Request $request, $id, string $permission): Trainer
    {
        $organizationId = $this->organizationId($request);
        $trainer = is_numeric($id) ? Trainer::where('organization_id', $organizationId)->with(['user', 'topics'])->find((int) $id) : null;
        if (! $trainer) {
            throw new AccessRefused('Trainer not found.', 'not_found', 404);
        }
        $this->allow($request, $permission, $trainer);

        return $trainer;
    }

    protected function allow(Request $request, string $permission, Model $record): void
    {
        if (! AccessEngine::can($request->user(), $permission, $record)) {
            throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => $permission]);
        }
    }

    /** The trainers a list may show for the permission (organization-wide, or the ones the person added) */
    protected function scoped(Request $request, string $permission): Builder
    {
        $organizationId = $this->organizationId($request);
        $scope = AccessEngine::scopeOf($request->user(), $permission);
        $query = Trainer::where('organization_id', $organizationId);
        if ($scope['all']) {
            return $query;
        }
        if ($scope['own']) {
            return $query->where('created_by', $request->user()->id);
        }

        return $query->whereRaw('1 = 0');
    }

    /** A child record of the trainer (assignment, material, deliverable, contract), or 404 */
    protected function child(string $class, Trainer $trainer, $id): Model
    {
        $record = is_numeric($id) ? $class::where('trainer_id', $trainer->id)->where('organization_id', $trainer->organization_id)->find((int) $id) : null;
        if (! $record) {
            throw new AccessRefused('Not found.', 'not_found', 404);
        }

        return $record;
    }

    protected static function profileRules(): array
    {
        return [
            'headline' => ['sometimes', 'nullable', 'string', 'max:160'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'timezone' => ['sometimes', 'nullable', 'timezone'],
            'expertise' => ['sometimes', 'array', 'max:20'],
            'expertise.*' => ['string', 'max:80'],
            'topics' => ['sometimes', 'array', 'max:30'],
            'topics.*' => ['string', 'max:80'],
        ];
    }

    protected static function availabilityRules(): array
    {
        $time = ['required', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'];

        return [
            'timezone' => ['sometimes', 'nullable', 'timezone'],
            'slots' => ['present', 'array', 'max:50'],
            'slots.*.weekday' => ['required', 'integer', 'between:1,7'],
            'slots.*.starts_at' => $time,
            'slots.*.ends_at' => $time,
            'exceptions' => ['sometimes', 'array', 'max:100'],
            'exceptions.*.date' => ['required', 'date_format:Y-m-d'],
            'exceptions.*.available' => ['sometimes', 'boolean'],
            'exceptions.*.starts_at' => ['nullable', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'exceptions.*.ends_at' => ['nullable', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'exceptions.*.reason' => ['nullable', 'string', 'max:200'],
        ];
    }
}
