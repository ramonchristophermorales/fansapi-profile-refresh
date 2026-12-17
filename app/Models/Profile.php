<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Searchable;

class Profile extends Model
{
    use Searchable;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'likes' => 'integer',
            'revision' => 'integer',
            'is_verified' => 'boolean',
            'join_date' => 'datetime',
            'last_attempted_at' => 'datetime',
            'last_succeeded_at' => 'datetime',
            'last_failed_at' => 'datetime',
            'next_refresh_at' => 'datetime',
        ];
    }

    public function toSearchableArray(): array
    {
        return ['username' => $this->username, 'name' => $this->name];
    }
}
