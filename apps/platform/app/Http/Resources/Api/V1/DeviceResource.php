<?php

namespace App\Http\Resources\Api\V1;

use App\Domain\Devices\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Device
 */
class DeviceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'receipt_prefix' => $this->receiptPrefix(),
            'name' => $this->name,
            'store_id' => $this->store_id,
            'counter_id' => $this->counter_id,
            'platform' => $this->platform,
            'app_version' => $this->app_version,
            'status' => $this->status,
        ];
    }
}
