<?php

namespace App\Support;

use App\Models\MediaFile;
use App\Models\Vehicle;

/**
 * رابط صورة العربية الأساسية (purpose=primary أو أول صورة في معرض العربية).
 */
final class VehiclePrimaryPhoto
{
    /**
     * @param  list<int|string>  $vehicleIds
     * @return array<int, string> vehicle_id => absolute /api/media/{id}/file URL
     */
    public static function urlsByVehicleIds(array $vehicleIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $vehicleIds))));
        if ($ids === []) {
            return [];
        }

        $rows = MediaFile::query()
            ->where('attachable_type', Vehicle::class)
            ->whereIn('attachable_id', $ids)
            ->where(function ($q) {
                $q->where('collection', 'vehicle_photos')
                    ->orWhereIn('purpose', ['photo', 'primary', 'gallery']);
            })
            ->orderByRaw("case when purpose = 'primary' then 0 else 1 end")
            ->orderBy('id')
            ->get(['id', 'attachable_id', 'purpose']);

        $map = [];
        foreach ($rows as $media) {
            $vehicleId = (int) $media->attachable_id;
            if (isset($map[$vehicleId])) {
                continue;
            }
            $map[$vehicleId] = url('/api/media/'.$media->id.'/file');
        }

        return $map;
    }

    public static function urlFor(int $vehicleId): ?string
    {
        return self::urlsByVehicleIds([$vehicleId])[$vehicleId] ?? null;
    }
}
