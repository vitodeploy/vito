<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property array{id: string, label: string, form: array<int, array<string, mixed>>, configured: bool, data: array<string, mixed>, error: ?array{message: string, exception: class-string, trace: string}} $resource
 */
class MailProviderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource['id'],
            'label' => $this->resource['label'],
            'form' => $this->resource['form'],
            'configured' => $this->resource['configured'],
            'data' => (object) $this->resource['data'],
            'error' => $this->resource['error'],
        ];
    }
}
