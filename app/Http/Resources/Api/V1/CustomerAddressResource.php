<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerAddressResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'contact_name' => $this->contact_name,
            'contact_phone' => $this->contact_phone,
            'area' => $this->area,
            'block' => $this->block,
            'street' => $this->street,
            'avenue' => $this->resource->getAttribute('avenue'),
            'building' => $this->building,
            'floor' => $this->floor,
            'apartment' => $this->apartment,
            'full_address' => $this->resolvedFullAddress(),
            'lat' => $this->lat !== null ? (float) $this->lat : null,
            'lng' => $this->lng !== null ? (float) $this->lng : null,
            'is_default' => (bool) $this->is_default,
        ];
    }

    private function resolvedFullAddress(): ?string
    {
        if (filled($this->full_address)) {
            return (string) $this->full_address;
        }

        $parts = array_values(array_filter([
            $this->area,
            $this->block,
            $this->street,
            $this->resource->getAttribute('avenue'),
            $this->building,
            $this->floor,
            $this->apartment,
        ], static fn (mixed $part): bool => filled($part)));

        if ($parts === []) {
            return null;
        }

        return implode(', ', array_map(static fn (mixed $part): string => (string) $part, $parts));
    }
}
