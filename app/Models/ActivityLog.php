<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Who changed what, when, and whether it was done in the app or through Claude. */
class ActivityLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'via', 'action', 'subject_type', 'subject_id', 'client_id', 'summary', 'changes'];

    protected $casts = ['changes' => 'array'];

    public function user() { return $this->belongsTo(User::class); }
}
