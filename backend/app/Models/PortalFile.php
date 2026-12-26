<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class PortalFile extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $hidden = ['path', 'portal_record_id'];
}
