<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Resources\Api\V1\AlertOperationResource;
use App\Models\AlertTransport;
use App\Models\AlertTransportGroup;
use Illuminate\Validation\Validator;

class AlertOperationWriteRequest extends WriteRequest
{
    protected function resourceClass(): string
    {
        return AlertOperationResource::class;
    }

    protected function attributeRules(): array
    {
        return [
            'name' => [...$this->required(), 'string', 'max:255'],
            'defaultStepDuration' => ['nullable', 'integer', 'min:0'],
            'isMuted' => ['boolean'],
            'segments' => [...$this->required(), 'array', 'list', 'min:1'],
            'segments.*' => ['array:escalationStepFrom,escalationStepTo,startIn,stepDuration,transports,transportGroups'],
            'segments.*.escalationStepFrom' => ['required', 'integer', 'min:1'],
            'segments.*.escalationStepTo' => ['nullable', 'integer', 'gte:data.attributes.segments.*.escalationStepFrom'],
            'segments.*.startIn' => ['required', 'integer', 'min:0'],
            'segments.*.stepDuration' => ['required', 'integer', 'min:0'],
            'segments.*.transports' => ['required_without:data.attributes.segments.*.transportGroups', 'array', 'list'],
            'segments.*.transports.*' => ['integer', 'min:1'],
            'segments.*.transportGroups' => ['required_without:data.attributes.segments.*.transports', 'array', 'list'],
            'segments.*.transportGroups.*' => ['integer', 'min:1'],
        ];
    }

    protected function validateResource(Validator $validator): void
    {
        foreach ($this->attributeValues()['segments'] ?? [] as $index => $segment) {
            foreach (['transports' => AlertTransport::class, 'transportGroups' => AlertTransportGroup::class] as $name => $model) {
                $ids = array_unique($segment[$name] ?? []);
                if ($ids !== [] && $model::query()->whereKey($ids)->count() !== count($ids)) {
                    $validator->errors()->add("data.attributes.segments.$index.$name", 'A selected transport or transport group does not exist.');
                }
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function columns(): array
    {
        $columns = ['name' => 'name', 'defaultStepDuration' => 'default_operation_step_duration_seconds', 'isMuted' => 'notifications_suppressed'];
        $values = [];
        foreach (array_intersect_key($this->attributeValues(), $columns) as $name => $value) {
            $values[$columns[$name]] = $value;
        }

        return $values;
    }

    /**
     * The segments to store, null when they were not sent.
     *
     * @return list<array{escalation_step_from: int, escalation_step_to: ?int, start_in_seconds: int, step_duration_seconds: int, transports: list<int>, transport_groups: list<int>}>|null
     */
    public function segments(): ?array
    {
        $segments = $this->attributeValues()['segments'] ?? null;
        if ($segments === null) {
            return null;
        }

        $ids = fn (array $values): array => array_values(array_unique(array_map(intval(...), $values)));

        return array_map(fn (array $segment): array => [
            'escalation_step_from' => (int) $segment['escalationStepFrom'],
            'escalation_step_to' => isset($segment['escalationStepTo']) ? (int) $segment['escalationStepTo'] : null,
            'start_in_seconds' => (int) $segment['startIn'],
            'step_duration_seconds' => (int) $segment['stepDuration'],
            'transports' => $ids($segment['transports'] ?? []),
            'transport_groups' => $ids($segment['transportGroups'] ?? []),
        ], array_values($segments));
    }
}
