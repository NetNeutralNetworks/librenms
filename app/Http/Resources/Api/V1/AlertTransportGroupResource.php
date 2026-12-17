<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Fields\Field;
use App\Models\AlertTransportGroup;
use Illuminate\Http\Request;

/**
 * @mixin AlertTransportGroup
 */
class AlertTransportGroupResource extends JsonApiResource
{
    public static string $model = AlertTransportGroup::class;

    public function toType(Request $request): string
    {
        return 'alert-transport-groups';
    }

    /**
     * @return list<Field>
     */
    public function fields(): array
    {
        return [
            Field::attribute('name', 'transport_group_name')->sortable()->filterable(),
        ];
    }

    /**
     * @return list<Relationship>
     */
    public static function relationships(): array
    {
        return [
            Relationship::toMany('transports', AlertTransportResource::class),
        ];
    }
}
