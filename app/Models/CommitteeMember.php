<?php

namespace App\Models;

use App\Support\Access;
use Illuminate\Database\Eloquent\Model;

class CommitteeMember extends Model
{
    protected $table = 'committee_members';
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::saved(fn () => Access::forgetMembershipsCache());
        static::deleted(fn () => Access::forgetMembershipsCache());
    }

    public function user() { return $this->belongsTo(User::class); }
    public function division() { return $this->belongsTo(Division::class); }
}
