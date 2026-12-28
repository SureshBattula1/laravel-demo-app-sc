<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Event extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $fillable = [
        'branch_id',
        'school_id',
        'title',
        'description',
        'start_date',
        'end_date',
        'start_time',
        'end_time',
        'location',
        'type',
        'is_public',
        'is_active',
    ];

    protected $appends = ['event_type', 'event_date', 'venue'];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'is_public' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function getEventTypeAttribute(): ?string
    {
        return $this->attributes['type'] ?? null;
    }

    public function getEventDateAttribute(): ?string
    {
        $value = $this->attributes['start_date'] ?? null;

        return $value ? (string) $value : null;
    }

    public function getVenueAttribute(): ?string
    {
        return $this->attributes['location'] ?? null;
    }
}
