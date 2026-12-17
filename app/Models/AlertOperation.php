<?php

namespace App\Models;

use App\Models\Traits\Filterable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LibreNMS\Enum\AlertRuleOperationPhase;

/**
 * Named alert operation: contains one or more {@see AlertOperationSegment} rows
 * (escalation ranges, timing, transports per segment).
 *
 * Assigned to alert rules via alert_rules.alert_operation_id.
 *
 * @property int $id
 * @property string $name
 * @property int|null $default_operation_step_duration_seconds
 * @property bool $notifications_suppressed
 */
class AlertOperation extends BaseModel
{
    use Filterable;

    public $timestamps = false;

    protected static function booted(): void
    {
        static::deleting(function (AlertOperation $operation): void {
            $operation->deleteSegments();
        });
    }

    protected $fillable = [
        'name',
        'default_operation_step_duration_seconds',
        'notifications_suppressed',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'default_operation_step_duration_seconds' => 'integer',
            'notifications_suppressed' => 'boolean',
        ];
    }

    /**
     * The v1 API search filter: name.
     */
    public function filterSearch(Builder $query, mixed $value, array $config): void
    {
        $this->applyFilterSearch(['name'], $query, $value, $config);
    }

    /**
     * Operations are not tied to devices, the alert rule view permission sees every operation, see applyAccessRule().
     *
     * @param  Builder<AlertOperation>  $query
     * @return Builder<AlertOperation>
     */
    protected function scopeHasAccess(Builder $query, User $user): Builder
    {
        return $this->applyAccessRule($query, $user, fn (Builder $query): Builder => $query);
    }

    /**
     * Replace the segments, in the given order.
     *
     * @param  list<array{escalation_step_from: int, escalation_step_to: ?int, start_in_seconds: int, step_duration_seconds: int, transports: list<int>, transport_groups: list<int>}>  $segments
     */
    public function replaceSegments(array $segments): void
    {
        $this->deleteSegments();

        foreach ($segments as $position => $row) {
            $segment = $this->segments()->create([
                'position' => $position,
                'operation_phase' => AlertRuleOperationPhase::PROBLEM,
                'escalation_step_from' => $row['escalation_step_from'],
                'escalation_step_to' => $row['escalation_step_to'],
                'start_in_seconds' => $row['start_in_seconds'],
                'step_duration_seconds' => $row['step_duration_seconds'],
            ]);
            $segment->transportSingles()->syncWithPivotValues($row['transports'], ['target_type' => 'single']);
            $segment->transportGroups()->syncWithPivotValues($row['transport_groups'], ['target_type' => 'group']);
        }
    }

    private function deleteSegments(): void
    {
        AlertOperationTransportMap::whereIn('segment_id', $this->segments()->pluck('id'))->delete();
        $this->segments()->delete();
    }

    /**
     * @return HasMany<AlertOperationSegment, $this>
     */
    public function segments(): HasMany
    {
        return $this->hasMany(AlertOperationSegment::class, 'alert_operation_id')->orderBy('position')->orderBy('id');
    }

    /**
     * Rules using this operation (for delete guard).
     *
     * @return HasMany<AlertRule, $this>
     */
    public function alertRules(): HasMany
    {
        return $this->hasMany(AlertRule::class, 'alert_operation_id');
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        $this->loadMissing([
            'segments.transportSingles:alert_transports.transport_id,transport_type,transport_name',
            'segments.transportGroups:alert_transport_groups.transport_group_id,transport_group_name',
        ]);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'default_operation_step_duration_seconds' => $this->default_operation_step_duration_seconds,
            'notifications_suppressed' => (bool) $this->notifications_suppressed,
            'segments' => $this->segments->map(static fn (AlertOperationSegment $s): array => $s->toApiArray())->values()->all(),
        ];
    }
}
