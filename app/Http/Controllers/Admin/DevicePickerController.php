<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DevicePickerController extends Controller
{
    public function search(Request $request): JsonResponse
    {
        $limit = max(10, min(100, (int) $request->query('limit', 100)));

        $query = Device::query()->with([
            'datacenter:id,name',
            'rack:id,name',
            'deviceType:id,model,category,manufacturer_id',
            'deviceType.manufacturer:id,name',
        ]);

        $search = trim((string) $request->query('q', ''));
        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function (Builder $query) use ($like): void {
                $query->where('asset_tag', 'like', $like)
                    ->orWhere('serial_number', 'like', $like)
                    ->orWhere('model', 'like', $like)
                    ->orWhere('vendor', 'like', $like)
                    ->orWhereHas('deviceType.manufacturer', fn (Builder $manufacturer) => $manufacturer
                        ->where('name', 'like', $like));
            });
        }

        foreach (['datacenter_id', 'rack_id', 'device_type_id'] as $column) {
            $rawValue = $request->query($column);
            if ($rawValue !== null && ctype_digit((string) $rawValue)) {
                $query->where($column, (int) $rawValue);
            }
        }

        $rawExcludeId = $request->query('exclude_id');
        if ($rawExcludeId !== null && ctype_digit((string) $rawExcludeId)) {
            $query->whereKeyNot((int) $rawExcludeId);
        }

        $status = $request->query('status');
        if (is_string($status) && in_array($status, Device::STATUSES, true)) {
            $query->where('status', $status);
        }

        $devices = $query
            ->orderBy('asset_tag')
            ->limit($limit)
            ->get([
                'id', 'asset_tag', 'serial_number', 'model',
                'datacenter_id', 'rack_id', 'device_type_id', 'status',
            ]);

        return response()->json([
            'results' => $devices->map(fn (Device $device): array => [
                'id' => $device->id,
                'asset_tag' => $device->asset_tag,
                'serial_number' => $device->serial_number,
                'model' => $device->model,
                'manufacturer_name' => $device->deviceType?->manufacturer?->name,
                'datacenter_name' => $device->datacenter?->name,
                'rack_name' => $device->rack?->name,
                'device_type_name' => $device->deviceType?->model,
                'category' => $device->deviceType?->category,
                'status' => $device->status,
                'status_label' => ucfirst(str_replace('_', ' ', $device->status ?? '')),
            ])->all(),
            'has_more' => $devices->count() >= $limit,
        ]);
    }
}
