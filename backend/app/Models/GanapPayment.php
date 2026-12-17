<?php

namespace HiEvents\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GanapPayment extends BaseModel
{
    protected function getCastMap(): array
    {
        return [
            'last_webhook_payload' => 'array',
            'amount' => 'float',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
