<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Proceeding extends Model
{
    protected $fillable = [
        'client_id', 'title', 'description', 'stage', 'case_number',
        'tax_year', 'section', 'hearing_date', 'order_date',
        'status', 'outcome', 'notes', 'assigned_to', 'fbr_notice_id',
    ];

    protected $casts = [
        'hearing_date' => 'date',
        'order_date' => 'date',
    ];

    public function client() { return $this->belongsTo(Client::class); }
    public function assignedTo() { return $this->belongsTo(User::class, 'assigned_to'); }
    public function hearings() { return $this->hasMany(ProceedingHearing::class)->orderBy('hearing_date'); }
    public function fbrNotice() { return $this->belongsTo(FbrNotice::class); }
    public function comments() { return $this->morphMany(Comment::class, 'commentable')->orderBy('created_at', 'desc'); }
}
