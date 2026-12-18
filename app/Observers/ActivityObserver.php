<?php

namespace App\Observers;

use App\Support\Activity;
use Illuminate\Database\Eloquent\Model;

class ActivityObserver
{
    public function created(Model $m): void { Activity::model($m, 'created'); }
    public function updated(Model $m): void { Activity::model($m, 'updated'); }
    public function deleted(Model $m): void { Activity::model($m, 'deleted'); }
}
