<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Integrations\Traccar\DTOs\TraccarDevice;
use App\Integrations\Traccar\TraccarCircuitBreaker;
use App\Integrations\Traccar\TraccarService;
use App\Models\Vehicle;
use App\Models\VehiclePosition;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Status do rastreador Traccar vinculado à viatura (painel de despacho). */
final class VehicleTrackerStatusQuery
{
    public const string NoDevice = 'no_device';

    public const string Online = 'online';

    public const string Offline = 'offline';

    public const string Unknown = 'unknown';

    private const string CACHE_KEY = 'traccar.devices.snapshots_by_id';

    /**
     * @param  Collection<int, Vehicle>  $vehicles
     * @return array<int, string> vehicle_id => status
     */
    public static function forVehicles(Collection $vehicles, ?CarbonInterface $at = null): array
    {
        $at ??= now();

        $vehicles = $vehicles
            ->filter()
            ->unique('id')
            ->values();

        if ($vehicles->isEmpty()) {
            return [];
        }

        $deviceSnapshots = self::cachedDeviceSnapshots();

        $positions = $deviceSnapshots === null
            ? VehiclePosition::query()
                ->whereIn('vehicle_id', $vehicles->pluck('id'))
                ->get()
                ->keyBy('vehicle_id')
            : collect();

        $statuses = [];

        foreach ($vehicles as $vehicle) {
            $statuses[$vehicle->id] = self::resolveStatus(
                $vehicle,
                $deviceSnapshots,
                $positions->get($vehicle->id),
                $at,
            );
        }

        return $statuses;
    }

    public static function label(string $status): string
    {
        return match ($status) {
            self::Online => (string) __('Rastreador online'),
            self::Offline => (string) __('Rastreador offline'),
            self::NoDevice => (string) __('Sem rastreador vinculado'),
            default => (string) __('Status do rastreador indisponível'),
        };
    }

    /**
     * @param  Collection<int, array<string, mixed>>|null  $deviceSnapshots
     */
    private static function resolveStatus(
        Vehicle $vehicle,
        ?Collection $deviceSnapshots,
        ?VehiclePosition $position,
        CarbonInterface $at,
    ): string {
        if ($vehicle->device_id === null || $vehicle->device_id === '') {
            return self::NoDevice;
        }

        $deviceId = (int) $vehicle->device_id;

        if ($deviceSnapshots !== null) {
            /** @var array<string, mixed>|null $snapshot */
            $snapshot = $deviceSnapshots->get($deviceId);

            if ($snapshot === null) {
                return self::Unknown;
            }

            return TraccarDevice::fromArray($snapshot)->isReportingAt($at)
                ? self::Online
                : self::Offline;
        }

        if ($position === null) {
            return self::Unknown;
        }

        $fixTime = $position->fix_time ?? $position->synced_at;

        if ($fixTime === null) {
            return self::Offline;
        }

        $thresholdSeconds = max(60, (int) config('traccar.device_online_threshold_seconds', 180));

        return $fixTime->gte($at->copy()->subSeconds($thresholdSeconds))
            ? self::Online
            : self::Offline;
    }

    /** @return Collection<int, array<string, mixed>>|null deviceId => device payload */
    private static function cachedDeviceSnapshots(): ?Collection
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached)) {
            return collect($cached);
        }

        if (TraccarCircuitBreaker::isOpen()) {
            return null;
        }

        try {
            $map = app(TraccarService::class)
                ->devices()
                ->mapWithKeys(fn (TraccarDevice $device): array => [
                    $device->id => [
                        'id' => $device->id,
                        'name' => $device->name,
                        'uniqueId' => $device->uniqueId,
                        'status' => $device->status,
                        'lastUpdate' => $device->lastUpdate,
                    ],
                ])
                ->all();

            TraccarCircuitBreaker::recordSuccess();

            Cache::put(
                self::CACHE_KEY,
                $map,
                now()->addSeconds(max(30, (int) config('traccar.positions_sync_interval', 60))),
            );

            return collect($map);
        } catch (Throwable) {
            TraccarCircuitBreaker::recordFailure();

            return null;
        }
    }
}
