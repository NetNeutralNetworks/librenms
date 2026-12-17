<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Resources\Api\V1\AlertRuleResource;
use App\Models\AlertRule;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use LibreNMS\Alerting\QueryBuilderParser;

class AlertRuleWriteRequest extends WriteRequest
{
    private const array EXTRA = [
        'isInverted' => 'invert',
        'isMuted' => 'mute',
        'isRecoveryNotificationEnabled' => 'recovery',
        'isAcknowledgementNotificationEnabled' => 'acknowledgement',
    ];

    private const array COLUMNS = [
        'name' => 'name',
        'severity' => 'severity',
        'notes' => 'notes',
        'procedureUrl' => 'proc',
        'isMappingInverted' => 'invert_map',
        'isNotifiedPerEntity' => 'notify_per_entity',
        'maximumEntities' => 'max_entities',
    ];

    /**
     * @var array<string, mixed>
     */
    private array $definition = [];

    protected function resourceClass(): string
    {
        return AlertRuleResource::class;
    }

    private function rule(): ?AlertRule
    {
        $rule = $this->target();

        return $rule instanceof AlertRule ? $rule : null;
    }

    protected function attributeRules(): array
    {
        $rule = $this->rule();

        return [
            'name' => [...$this->required(), 'string', 'max:255', Rule::unique(AlertRule::class, 'name')->ignore($rule?->getKey()), function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && strip_tags($value) !== $value) {
                    $fail('The name must not contain HTML tags.');
                }
            }],
            'severity' => [...$this->required(), 'string', Rule::in(['ok', 'warning', 'critical'])],
            'isEnabled' => ['boolean'],
            'notes' => ['nullable', 'string'],
            'procedureUrl' => ['nullable', 'string', 'max:80'],
            'builder' => ['array'],
            'query' => ['string'],
            'isQueryOverridden' => ['boolean'],
            'isInverted' => ['boolean'],
            'isMuted' => ['boolean'],
            'isRecoveryNotificationEnabled' => ['boolean'],
            'isAcknowledgementNotificationEnabled' => ['boolean'],
            'isMappingInverted' => ['boolean'],
            'isNotifiedPerEntity' => ['boolean'],
            'maximumEntities' => ['nullable', 'integer', 'min:1'],
        ];
    }

    protected function writableRelationships(): array
    {
        return ['devices', 'groups', 'locations', 'alertTemplate', 'alertOperation'];
    }

    /**
     * The query is generated from the builder, unless isQueryOverridden, then it is sent as is
     * and the builder is optional. An update checks the rule as it will be saved.
     */
    protected function validateResource(Validator $validator): void
    {
        $rule = $this->rule();
        $attributes = $this->attributeValues();
        $overridden = (bool) ($attributes['isQueryOverridden'] ?? $rule?->extra['options']['override_query'] ?? false);
        $builder = $attributes['builder'] ?? $rule->builder ?? [];

        if ($overridden) {
            $query = $attributes['query'] ?? $rule?->query;
            if (! is_string($query) || trim($query) === '') {
                $validator->errors()->add('data.attributes.query', 'The query is required when isQueryOverridden is true.');
            }
        } elseif (array_key_exists('query', $attributes)) {
            $validator->errors()->add('data.attributes.query', 'The query is generated from the builder, it can only be set when isQueryOverridden is true.');
        } elseif ($this->creating() || array_key_exists('builder', $attributes) || array_key_exists('isQueryOverridden', $attributes)) {
            $query = $this->builderQuery($builder);
            if ($query === null) {
                $validator->errors()->add('data.attributes.builder', 'The builder must contain valid rules.');
            }
        }

        if (isset($query)) {
            $this->definition = ['query' => $query, 'builder' => $builder];
        } elseif (array_key_exists('builder', $attributes)) {
            $this->definition = ['builder' => $builder];
        }

        $inverted = (bool) ($attributes['isMappingInverted'] ?? $rule->invert_map ?? false);
        if ($inverted && $this->mappingIds() === ['devices' => [], 'groups' => [], 'locations' => []]) {
            $validator->errors()->add('data.attributes.isMappingInverted', 'An inverted mapping needs a device, group or location.');
        }
    }

    /**
     * @param  array<mixed>  $builder
     */
    private function builderQuery(array $builder): ?string
    {
        if (! $this->validBuilderGroup($builder)) {
            return null;
        }

        try {
            return QueryBuilderParser::fromJson($builder)->toSql();
        } catch (\Exception|\TypeError) {
            return null;
        }
    }

    /**
     * @param  array<mixed>  $group
     */
    private function validBuilderGroup(array $group): bool
    {
        if (! in_array($group['condition'] ?? null, ['AND', 'OR'], true) || ! is_array($group['rules'] ?? null) || $group['rules'] === []) {
            return false;
        }

        foreach ($group['rules'] as $rule) {
            if (! is_array($rule)) {
                return false;
            }
            $valid = array_key_exists('rules', $rule)
                ? $this->validBuilderGroup($rule)
                : is_string($rule['field'] ?? null) && $rule['field'] !== '' && is_string($rule['operator'] ?? null) && array_key_exists('value', $rule);
            if (! $valid) {
                return false;
            }
        }

        return true;
    }

    /**
     * The model attributes to save, only the ones that change.
     *
     * @return array<string, mixed>
     */
    public function ruleAttributes(): array
    {
        $attributes = $this->attributeValues();
        $values = $this->definition;

        foreach (array_intersect_key($attributes, self::COLUMNS) as $name => $value) {
            $values[self::COLUMNS[$name]] = $value;
        }
        if (array_key_exists('isEnabled', $attributes)) {
            $values['disabled'] = ! $attributes['isEnabled'];
        }
        if ($this->hasRelationship('alertOperation')) {
            $values['alert_operation_id'] = $this->toOne('alertOperation');
        }

        $values['extra'] = [];
        foreach (array_intersect_key($attributes, self::EXTRA) as $name => $value) {
            $values['extra'][self::EXTRA[$name]] = (bool) $value;
        }
        if (array_key_exists('isQueryOverridden', $attributes)) {
            $values['extra']['options'] = [...$this->rule()?->extra['options'] ?? [], 'override_query' => (bool) $attributes['isQueryOverridden']];
        }

        return $values;
    }

    /**
     * The mapping to save: what was sent, otherwise what the rule has.
     *
     * @return array{devices: list<int>, groups: list<int>, locations: list<int>}
     */
    public function mappingIds(): array
    {
        $rule = $this->rule();
        $current = fn (string $name): array => $rule instanceof AlertRule ? array_map(intval(...), $rule->$name()->allRelatedIds()->all()) : [];

        return [
            'devices' => $this->hasRelationship('devices') ? $this->toMany('devices') : $current('devices'),
            'groups' => $this->hasRelationship('groups') ? $this->toMany('groups') : $current('groups'),
            'locations' => $this->hasRelationship('locations') ? $this->toMany('locations') : $current('locations'),
        ];
    }
}
