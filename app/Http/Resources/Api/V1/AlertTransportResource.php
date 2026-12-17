<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Fields\Field;
use App\Models\AlertTransport;
use Illuminate\Http\Request;

/**
 * @mixin AlertTransport
 */
class AlertTransportResource extends JsonApiResource
{
    public static string $model = AlertTransport::class;

    public function toType(Request $request): string
    {
        return 'alert-transports';
    }

    /**
     * @return list<Field>
     */
    public function fields(): array
    {
        return [
            Field::attribute('name', 'transport_name')->sortable()->filterable(),
            Field::attribute('transportType', 'transport_type')->sortable()->filterable(),
            Field::boolean('isDefault', 'is_default')->filterable(),
            // an object, also when empty
            Field::computed('configuration', fn (): object => (object) $this->publicConfig()),
        ];
    }
}
