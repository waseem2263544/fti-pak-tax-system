<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One client's sales tax return for one monthly tax period. */
class StReturnTracker extends Model
{
    protected $fillable = [
        'client_id', 'period', 'status', 'due_date', 'filing_date', 'tax_payable',
        'psid_no', 'cpr_no', 'assigned_to', 'remarks', 'updated_by',
    ];

    protected $casts = [
        'period'      => 'date',
        'due_date'    => 'date',
        'filing_date' => 'date',
    ];

    /** Status value => label, in workflow order. */
    public const STATUSES = [
        'pending'       => 'Pending',
        'data_received' => 'Data received',
        'draft'         => 'Draft',
        'filed'         => 'Filed',
        'paid'          => 'Paid',
    ];

    /** Statuses after which nothing more is due. */
    public const DONE = ['filed', 'paid'];

    /** Sales tax returns are due on the 18th of the month after the period. */
    public const DUE_DAY = 18;

    public function client() { return $this->belongsTo(Client::class); }
    public function assignee() { return $this->belongsTo(User::class, 'assigned_to'); }
}
