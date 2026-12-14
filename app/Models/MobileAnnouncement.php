<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MobileAnnouncement extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['audience' => 'array', 'publish_at' => 'datetime', 'published_at' => 'datetime', 'expires_at' => 'datetime'];
    protected $hidden = ['event_hash', 'image', 'pdf'];
    protected $appends = ['state', 'has_image', 'has_pdf'];

    public function getStateAttribute(): string
    {
        if (!$this->publish_at) return 'draft';
        if ($this->expires_at && $this->expires_at <= now()) return 'expired';
        if ($this->published_at) return 'published';
        return $this->publish_at < self::publicationFloor() ? 'missed' : 'scheduled';
    }

    public static function publicationFloor()
    {
        return now()->startOfMinute()->subMinutes(5);
    }

    public function getHasImageAttribute(): bool { return (bool) $this->image; }
    public function getHasPdfAttribute(): bool { return (bool) $this->pdf; }

    public function scopeLive($query)
    {
        return $query->where('published_at', '<=', now())->where('publish_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }
}
