<?php

/**
 * AlertTransportGroup.php
 *
 * -Description-
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2025 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace App\Models;

use App\Models\Traits\Filterable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class AlertTransportGroup extends BaseModel
{
    use Filterable;

    protected $table = 'alert_transport_groups';
    protected $primaryKey = 'transport_group_id';
    public $timestamps = false;

    protected $fillable = [
        'transport_group_name',
    ];

    protected static function booted(): void
    {
        static::deleting(function (AlertTransportGroup $group): void {
            $group->transports()->detach();
            AlertOperationTransportMap::where('transport_or_group_id', $group->transport_group_id)
                ->where('target_type', 'group')
                ->delete();
        });
    }

    /**
     * The v1 API search filter: name.
     */
    public function filterSearch(Builder $query, mixed $value, array $config): void
    {
        $this->applyFilterSearch(['transport_group_name'], $query, $value, $config);
    }

    /**
     * Groups are not tied to devices, the transport view permission sees every group, see applyAccessRule().
     *
     * @param  Builder<AlertTransportGroup>  $query
     * @return Builder<AlertTransportGroup>
     */
    protected function scopeHasAccess(Builder $query, User $user): Builder
    {
        return $this->applyAccessRule($query, $user, fn (Builder $query): Builder => $query);
    }

    /**
     * @return BelongsToMany<AlertTransport, $this>
     */
    public function transports(): BelongsToMany
    {
        return $this->belongsToMany(AlertTransport::class, 'transport_group_transport', 'transport_group_id', 'transport_id');
    }
}
