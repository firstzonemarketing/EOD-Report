<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PortalRecord extends Model
{
    protected $guarded = [];

    protected $casts = ['payload' => 'array'];

    public function files(): HasMany
    {
        return $this->hasMany(PortalFile::class);
    }

    public function row(): array
    {
        return ['ID' => $this->external_id] + $this->payload;
    }
}
