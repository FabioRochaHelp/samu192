<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Domain\Operations\Enums\ShiftStatus;
use App\Integrations\Traccar\DTOs\TraccarPosition;
use App\Integrations\Traccar\TraccarCircuitBreaker;
use App\Integrations\Traccar\TraccarService;
use App\Models\Shift;
use App\Models\Vehicle;
use App\Models\VehiclePosition;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Viaturas visíveis no mapa tático: turno vigente (disponível ou empenhado). */
final class TacticalMapVehicleQuery
{
    private const string LIVE_POSITIONS_CACHE_KEY = 'traccar.positions.by_device_id';

    /** @return list<ShiftStatus> */
    public static function mapVisibleShiftStatuses(): array
    {
        return [
            ShiftStatus::Disponivel,
            ShiftStatus::Empenhado,
        ];
    }

    public static function vehicleIsOnMap(int $vehicleId, ?CarbonInterface $at = null): bool
    {
        return self::vehiclesOnMapQuery($at)->whereKey($vehicleId)->exists();
    }

    public static function vehicleIsOnDispatch(int $vehicleId, ?CarbonInterface $at = null): bool
    {
        return self::activeShiftStatus($vehicleId, $at) === ShiftStatus::Empenhado;
    }

    public static function activeShiftStatus(int $vehicleId, ?CarbonInterface $at = null): ?ShiftStatus
    {
        $at ??= now();

        $shift = Shift::query()
            ->where('vehicle_id', $vehicleId)
            ->where('starts_at', '<=', $at)
            ->where('ends_at', '>=', $at)
            ->whereIn('status', self::mapVisibleShiftStatusValues())
            ->orderByDesc('starts_at')
            ->first();

        return $shift?->status;
    }

    /** @return Builder<Vehicle> */
    public static function vehiclesOnMapQuery(?CarbonInterface $at = null): Builder
    {
        $at ??= now();

        return Vehicle::query()
            ->whereNull('deleted_at')
            ->whereHas(
                'shifts',
                fn (Builder $query): Builder => self::applyActiveShiftScope($query, $at),
            );
    }

    /** @return Collection<int, array<string, mixed>> */
    public static function mapPayload(?int $municipioId = null, ?CarbonInterface $at = null): Collection
    {
        $at ??= now();

        $vehicles = self::vehiclesOnMapQuery($at)
            ->with('position')
            ->when($municipioId !== null, fn (Builder $query): Builder => $query->where('municipio_id', $municipioId))
            ->orderBy('prefix')
            ->get();

        if ($vehicles->isEmpty()) {
            return collect();
        }

        $liveByDevice = self::cachedLiveTraccarPositions();

        return $vehicles
            ->map(fn (Vehicle $vehicle): ?array => self::resolveMapVehicle($vehicle, $liveByDevice, $at))
            ->filter()
            ->values();
    }

    /** @return array<string, mixed> */
    public static function formatMapVehicle(object $position): array
    {
        $shiftStatus = self::resolveShiftStatus($position->shift_status ?? null);

        return [
            'vehicle_id' => $position->vehicle_id,
            'prefix' => $position->prefix ?? $position->plate ?? 'VTR',
            'lat' => (float) $position->latitude,
            'lng' => (float) $position->longitude,
            'speed_kmh' => (float) ($position->speed_kmh ?? 0),
            'fix_time' => $position->fix_time ? Carbon::parse($position->fix_time)->format('H:i:s') : null,
            'valid' => (bool) $position->valid,
            'municipio_id' => $position->municipio_id,
            'on_dispatch' => $shiftStatus === ShiftStatus::Empenhado,
        ];
    }

    /**
     * @param  Collection<int, TraccarPosition>  $liveByDevice
     * @return array<string, mixed>|null
     */
    private static function resolveMapVehicle(
        Vehicle $vehicle,
        Collection $liveByDevice,
        CarbonInterface $at,
    ): ?array {
        $shiftStatus = self::activeShiftStatus((int) $vehicle->id, $at);

        if ($shiftStatus === null) {
            return null;
        }

        $stored = $vehicle->position;
        $live = $vehicle->device_id !== null
            ? $liveByDevice->get((int) $vehicle->device_id)
            : null;

        if ($live !== null && self::shouldPreferLivePosition($stored, $live)) {
            self::persistLivePosition($vehicle, $live, $at);

            return self::formatLiveMapVehicle($vehicle, $live, $shiftStatus);
        }

        if ($stored !== null && self::hasValidCoordinates((float) $stored->latitude, (float) $stored->longitude)) {
            return self::formatStoredMapVehicle($vehicle, $stored, $shiftStatus);
        }

        if ($live !== null && self::hasValidCoordinates($live->latitude, $live->longitude)) {
            self::persistLivePosition($vehicle, $live, $at);

            return self::formatLiveMapVehicle($vehicle, $live, $shiftStatus);
        }

        return null;
    }

    private static function shouldPreferLivePosition(?VehiclePosition $stored, TraccarPosition $live): bool
    {
        if ($stored === null || $stored->fix_time === null) {
            return true;
        }

        if ($live->fixTime === '') {
            return false;
        }

        try {
            return Carbon::parse($live->fixTime)->gt($stored->fix_time);
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array<string, mixed> */
    private static function formatStoredMapVehicle(
        Vehicle $vehicle,
        VehiclePosition $stored,
        ShiftStatus $shiftStatus,
    ): array {
        return [
            'vehicle_id' => $vehicle->id,
            'prefix' => $vehicle->prefix ?? $vehicle->plate ?? 'VTR',
            'lat' => (float) $stored->latitude,
            'lng' => (float) $stored->longitude,
            'speed_kmh' => (float) ($stored->speed_kmh ?? 0),
            'fix_time' => $stored->fix_time?->format('H:i:s'),
            'valid' => (bool) $stored->valid,
            'municipio_id' => $vehicle->municipio_id,
            'on_dispatch' => $shiftStatus === ShiftStatus::Empenhado,
        ];
    }

    /** @return array<string, mixed> */
    private static function formatLiveMapVehicle(
        Vehicle $vehicle,
        TraccarPosition $live,
        ShiftStatus $shiftStatus,
    ): array {
        return [
            'vehicle_id' => $vehicle->id,
            'prefix' => $vehicle->prefix ?? $vehicle->plate ?? 'VTR',
            'lat' => $live->latitude,
            'lng' => $live->longitude,
            'speed_kmh' => $live->speedKmh(),
            'fix_time' => $live->fixTime !== ''
                ? Carbon::parse($live->fixTime)->format('H:i:s')
                : null,
            'valid' => $live->valid,
            'municipio_id' => $vehicle->municipio_id,
            'on_dispatch' => $shiftStatus === ShiftStatus::Empenhado,
        ];
    }

    private static function persistLivePosition(Vehicle $vehicle, TraccarPosition $live, CarbonInterface $at): void
    {
        if ($vehicle->device_id === null) {
            return;
        }

        VehiclePosition::query()->updateOrCreate(
            ['vehicle_id' => $vehicle->id],
            [
                'device_id' => (string) $vehicle->device_id,
                'latitude' => $live->latitude,
                'longitude' => $live->longitude,
                'altitude' => $live->altitude ?: null,
                'speed_kmh' => $live->speedKmh(),
                'course' => $live->course ?: null,
                'address' => $live->address !== '' ? $live->address : null,
                'valid' => $live->valid,
                'fix_time' => $live->fixTime !== '' ? Carbon::parse($live->fixTime) : null,
                'synced_at' => $at,
            ],
        );
    }

    private static function hasValidCoordinates(float $latitude, float $longitude): bool
    {
        return $latitude !== 0.0 || $longitude !== 0.0;
    }

    /** @return Collection<int, TraccarPosition> */
    private static function cachedLiveTraccarPositions(): Collection
    {
        $cached = Cache::get(self::LIVE_POSITIONS_CACHE_KEY);

        if (is_array($cached)) {
            return collect($cached)
                ->map(fn (array $payload): TraccarPosition => TraccarPosition::fromArray($payload))
                ->keyBy(fn (TraccarPosition $position): int => $position->deviceId);
        }

        if (TraccarCircuitBreaker::isOpen()) {
            return collect();
        }

        try {
            $positions = app(TraccarService::class)->positions();
            TraccarCircuitBreaker::recordSuccess();

            Cache::put(
                self::LIVE_POSITIONS_CACHE_KEY,
                $positions
                    ->map(fn (TraccarPosition $position): array => [
                        'id' => $position->id,
                        'deviceId' => $position->deviceId,
                        'fixTime' => $position->fixTime,
                        'latitude' => $position->latitude,
                        'longitude' => $position->longitude,
                        'altitude' => $position->altitude,
                        'speed' => $position->speed,
                        'course' => $position->course,
                        'address' => $position->address,
                        'valid' => $position->valid,
                    ])
                    ->values()
                    ->all(),
                now()->addSeconds(max(15, (int) config('traccar.positions_sync_interval', 60) / 2)),
            );

            return $positions->keyBy(fn (TraccarPosition $position): int => $position->deviceId);
        } catch (Throwable) {
            TraccarCircuitBreaker::recordFailure();

            return collect();
        }
    }

    /** @param  Builder<Shift>  $query */
    private static function applyActiveShiftScope(Builder $query, CarbonInterface $at): Builder
    {
        return $query
            ->where('starts_at', '<=', $at)
            ->where('ends_at', '>=', $at)
            ->whereIn('status', self::mapVisibleShiftStatusValues());
    }

    /** @return list<string> */
    private static function mapVisibleShiftStatusValues(): array
    {
        return array_map(
            static fn (ShiftStatus $status): string => $status->value,
            self::mapVisibleShiftStatuses(),
        );
    }

    private static function resolveShiftStatus(mixed $status): ShiftStatus
    {
        if ($status instanceof ShiftStatus) {
            return $status;
        }

        return ShiftStatus::from((string) $status);
    }
}
