<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClientService extends Model
{
    protected $table = 'client_services';

    protected $fillable = [
        'client_id', 'service_id', 'start_date', 'frequency', 'fee', 'status', 'ended_on', 'notes',
    ];

    protected $casts = [
        'start_date' => 'date',
        'ended_on' => 'date',
    ];

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function service()
    {
        return $this->belongsTo(Service::class);
    }
}
