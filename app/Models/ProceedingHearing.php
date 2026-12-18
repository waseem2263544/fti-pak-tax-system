<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What happened at one hearing of a proceeding. */
class ProceedingHearing extends Model
{
    protected $fillable = ['proceeding_id', 'hearing_date', 'outcome', 'next_date', 'notes', 'created_by'];

    protected $casts = ['hearing_date' => 'date', 'next_date' => 'date'];

    public const OUTCOMES = ['adjourned', 'heard', 'reserved', 'decided', 'not_held'];

    public function proceeding() { return $this->belongsTo(Proceeding::class); }
    public function creator() { return $this->belongsTo(User::class, 'created_by'); }
}
