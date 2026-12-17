<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Resources\Api\V1\AlertTransportResource;
use App\Models\AlertTransport;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use LibreNMS\Alert\Transport;

class AlertTransportWriteRequest extends WriteRequest
{
    /**
     * @var array<string, mixed>|null the settings to store, null to leave them as they are
     */
    private ?array $config = null;

    protected function resourceClass(): string
    {
        return AlertTransportResource::class;
    }

    protected function attributeRules(): array
    {
        return [
            'name' => [...$this->required(), 'string', 'max:30'],
            'transportType' => [...$this->required(), 'string', Rule::in(array_keys(Transport::list()))],
            'isDefault' => ['boolean'],
            'configuration' => ['array'],
        ];
    }

    /**
     * Settings are checked against the transport type. An update keeps the settings it does not
     * send, so passwords, which are never returned, do not have to be sent again. Changing the
     * transport type starts from empty settings.
     */
    protected function validateResource(Validator $validator): void
    {
        $transport = $this->target();
        $attributes = $this->attributeValues();
        $current = $transport instanceof AlertTransport ? $transport->transport_type : null;
        $type = $attributes['transportType'] ?? $current;

        if (! array_key_exists('configuration', $attributes) && $type === $current) {
            return;
        }

        $class = Transport::getClass($type);
        $sent = $attributes['configuration'] ?? [];

        foreach (array_diff(array_keys($sent), array_column($class::configTemplate()['config'], 'name')) as $unknown) {
            $validator->errors()->add("data.attributes.configuration.$unknown", "The $type transport has no $unknown setting.");
        }

        $stored = $type === $current && $transport instanceof AlertTransport ? (array) $transport->transport_config : [];

        try {
            $this->config = $class::validateConfig([...$stored, ...$sent]);
        } catch (ValidationException $validationException) {
            foreach ($validationException->errors() as $setting => $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add("data.attributes.configuration.$setting", $message);
                }
            }
        }
    }

    public function fill(AlertTransport $transport): AlertTransport
    {
        $attributes = $this->attributeValues();

        if (array_key_exists('name', $attributes)) {
            $transport->transport_name = strip_tags((string) $attributes['name']);
        }
        if (array_key_exists('transportType', $attributes)) {
            $transport->transport_type = $attributes['transportType'];
        }
        if (array_key_exists('isDefault', $attributes)) {
            $transport->is_default = (bool) $attributes['isDefault'];
        }
        if ($this->config !== null) {
            $transport->transport_config = $this->config;
        }

        return $transport;
    }
}
