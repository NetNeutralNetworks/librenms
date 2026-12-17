<?php

namespace App\Models;

use App\Models\Traits\Filterable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use LibreNMS\Alert\Transport;
use LibreNMS\Alert\Transport\Dummy;

class AlertTransport extends BaseModel
{
    use Filterable;
    use HasFactory;

    protected $primaryKey = 'transport_id';
    public $timestamps = false;

    protected static function booted(): void
    {
        static::deleting(function (AlertTransport $transport): void {
            AlertOperationTransportMap::where('transport_or_group_id', $transport->transport_id)
                ->where('target_type', 'single')
                ->delete();
            TransportGroupTransport::where('transport_id', $transport->transport_id)->delete();
        });
    }

    protected $fillable = ['transport_config'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'transport_config' => 'array',
        ];
    }

    /**
     * The v1 API search filter: name.
     */
    public function filterSearch(Builder $query, mixed $value, array $config): void
    {
        $this->applyFilterSearch(['transport_name'], $query, $value, $config);
    }

    /**
     * Transports are not tied to devices, the view permission sees every transport, see applyAccessRule().
     *
     * @param  Builder<AlertTransport>  $query
     * @return Builder<AlertTransport>
     */
    protected function scopeHasAccess(Builder $query, User $user): Builder
    {
        return $this->applyAccessRule($query, $user, fn (Builder $query): Builder => $query);
    }

    /**
     * The settings that are safe to show: passwords and OAuth tokens are left out,
     * as are settings the transport type does not define.
     *
     * @return array<string, mixed>
     */
    public function publicConfig(): array
    {
        return array_intersect_key((array) $this->transport_config, array_flip(self::publicSettings($this->transport_type)));
    }

    /**
     * Kept per type, a config template may query the database for its options.
     *
     * @return list<string>
     */
    private static function publicSettings(string $type): array
    {
        static $settings = [];

        if (! isset($settings[$type])) {
            $class = Transport::getClass($type);
            $settings[$type] = [];

            foreach (class_exists($class) ? $class::configTemplate()['config'] ?? [] : [] as $item) {
                if (isset($item['name']) && ! in_array($item['type'] ?? null, ['password', 'oauth'], true)) {
                    $settings[$type][] = $item['name'];
                }
            }
        }

        return $settings[$type];
    }

    public function instance(): Transport
    {
        $class = Transport::getClass($this->transport_type);

        if (class_exists($class)) {
            return new $class($this);
        }

        return new Dummy;
    }
}
