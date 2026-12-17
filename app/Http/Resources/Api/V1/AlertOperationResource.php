<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Fields\Field;
use App\Models\AlertOperation;
use App\Models\AlertOperationSegment;
use Illuminate\Http\Request;

/**
 * @mixin AlertOperation
 */
class AlertOperationResource extends JsonApiResource
{
    public static string $model = AlertOperation::class;

    public function toType(Request $request): string
    {
        return 'alert-operations';
    }

    /**
     * @return list<Field>
     */
    public function fields(): array
    {
        return [
            Field::attribute('name', 'name')->sortable()->filterable(),
            Field::attribute('defaultStepDuration', 'default_operation_step_duration_seconds'),
            Field::boolean('isMuted', 'notifications_suppressed')->filterable(),
            Field::computed('segments', $this->segmentList(...)),
        ];
    }

    /**
     * @return list<Relationship>
     */
    public static function relationships(): array
    {
        return [
            Relationship::toMany('alertRules', AlertRuleResource::class),
        ];
    }

    /**
     * Segments are part of the operation, they are replaced as a whole and have no endpoint of their own.
     *
     * @return list<array{escalationStepFrom: int, escalationStepTo: ?int, startIn: int, stepDuration: int, transports: list<int>, transportGroups: list<int>}>
     */
    private function segmentList(): array
    {
        return $this->segments->map(fn (AlertOperationSegment $segment): array => [
            'escalationStepFrom' => $segment->escalation_step_from,
            'escalationStepTo' => $segment->escalation_step_to,
            'startIn' => $segment->start_in_seconds,
            'stepDuration' => $segment->step_duration_seconds,
            'transports' => $segment->transportSingles->modelKeys(),
            'transportGroups' => $segment->transportGroups->modelKeys(),
        ])->values()->all();
    }
}
