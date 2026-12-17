<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Resources\Api\V1\AlertTransportGroupResource;
use Closure;
use Illuminate\Contracts\Validation\Validator;

class AlertTransportGroupWriteRequest extends WriteRequest
{
    protected function resourceClass(): string
    {
        return AlertTransportGroupResource::class;
    }

    protected function attributeRules(): array
    {
        return [
            'name' => [...$this->required(), 'string', 'max:30', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && strip_tags($value) !== $value) {
                    $fail('The name must not contain HTML tags.');
                }
            }],
        ];
    }

    protected function writableRelationships(): array
    {
        return ['transports'];
    }

    /**
     * A group has at least one transport, an update may leave the relationship out but not empty it.
     */
    protected function validateResource(Validator $validator): void
    {
        if (($this->creating() || $this->hasRelationship('transports')) && $this->toMany('transports') === []) {
            $validator->errors()->add('data.relationships.transports', 'A transport group needs at least one transport.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function columns(): array
    {
        $attributes = $this->attributeValues();

        return array_key_exists('name', $attributes) ? ['transport_group_name' => $attributes['name']] : [];
    }
}
