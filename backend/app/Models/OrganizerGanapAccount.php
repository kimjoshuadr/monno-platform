<?php

namespace HiEvents\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizerGanapAccount extends BaseModel
{
    protected function getCastMap(): array
    {
        return [
            'checkout_secret' => 'encrypted',
            'webhook_secret' => 'encrypted',
        ];
    }

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(Organizer::class);
    }
}
