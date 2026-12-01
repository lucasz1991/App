<?php

namespace App\Models;

use App\Models\Concerns\HasUtcInstants;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkTimeCaptureDevice extends Model
{
    use HasUtcInstants;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function createdAt(): Attribute
    {
        return $this->utcInstant();
    }

    protected function updatedAt(): Attribute
    {
        return $this->utcInstant();
    }

    public function freshTimestamp()
    {
        return CarbonImmutable::now('UTC');
    }

    protected $guarded = ['id'];

    protected $hidden = ['encryption_key'];

    protected $casts = ['encryption_key' => 'encrypted', 'last_sequence' => 'integer', 'revoked_at' => 'immutable_datetime'];
}
