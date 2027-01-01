<?php

namespace App\Http\Resources;

use App\Models\Service;
use App\Services\Database\Database;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Service */
class DatabaseServiceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $handler = $this->hasHandler() ? $this->handler() : null;

        return [
            'id' => $this->id,
            'server_id' => $this->server_id,
            'name' => $this->name,
            'version' => $this->version,
            'status' => $this->status->getText(),
            'is_default' => $this->is_default,
            'uses_host' => $handler instanceof Database ? $handler->usesHost() : null,
            'uses_charsets' => $handler instanceof Database ? $handler->usesCharsets() : null,
            'default_charset' => $handler instanceof Database && $handler->usesCharsets() ? $handler->defaultCharset() : null,
        ];
    }
}
