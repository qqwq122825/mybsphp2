<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApplicationFile extends Model
{
    protected $guarded = [];

    protected $hidden = ['path'];

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'force_update' => 'boolean', 'size' => 'integer'];
    }
}
