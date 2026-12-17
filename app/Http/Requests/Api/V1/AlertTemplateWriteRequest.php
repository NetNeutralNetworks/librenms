<?php

namespace App\Http\Requests\Api\V1;

use App\Actions\Alerts\CheckAlertTemplateSyntax;
use App\Http\Resources\Api\V1\AlertTemplateResource;
use App\Models\AlertTemplate;
use Closure;
use Illuminate\Validation\Validator;

class AlertTemplateWriteRequest extends WriteRequest
{
    /**
     * Used by rules without a template of their own, so it keeps its name.
     */
    public const string DEFAULT_TEMPLATE = 'Default Alert Template';

    protected function resourceClass(): string
    {
        return AlertTemplateResource::class;
    }

    protected function attributeRules(): array
    {
        return [
            'name' => [...$this->required(), 'string', 'max:255', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && strip_tags($value) !== $value) {
                    $fail('The name must not contain HTML tags.');
                }
            }],
            'template' => [...$this->required(), 'string'],
            'title' => ['nullable', 'string', 'max:255'],
            'recoveryTitle' => ['nullable', 'string', 'max:255'],
        ];
    }

    protected function writableRelationships(): array
    {
        return ['alertRules'];
    }

    protected function validateResource(Validator $validator): void
    {
        $template = $this->target();
        $attributes = $this->attributeValues();

        if (array_key_exists('name', $attributes)) {
            $isDefault = $template instanceof AlertTemplate && $template->name === self::DEFAULT_TEMPLATE;
            if ($isDefault && $attributes['name'] !== self::DEFAULT_TEMPLATE) {
                $validator->errors()->add('data.attributes.name', 'The default template cannot be renamed.');
            } elseif (! $isDefault && $attributes['name'] === self::DEFAULT_TEMPLATE) {
                $validator->errors()->add('data.attributes.name', 'This template name is reserved.');
            }
        }

        // only templates that were sent can have new syntax errors
        $errors = (new CheckAlertTemplateSyntax)->execute(array_intersect_key($attributes, array_flip(['template', 'title', 'recoveryTitle'])));
        foreach ($errors as $name => $message) {
            $validator->errors()->add("data.attributes.$name", $message);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function columns(): array
    {
        $columns = ['name' => 'name', 'template' => 'template', 'title' => 'title', 'recoveryTitle' => 'title_rec'];
        $values = [];
        foreach ($this->attributeValues() as $name => $value) {
            $values[$columns[$name]] = $value;
        }

        return $values;
    }
}
