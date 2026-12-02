<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TaskChecklist extends Model
{
    protected $fillable = [
        'task_id',
        'item_text',
        'is_completed',
    ];

    protected $casts = [
        'is_completed' => 'boolean',
    ];

    protected static function booted()
    {
        static::addGlobalScope('task_company', function ($query) {
            if (app()->runningInConsole() || !\Illuminate\Support\Facades\Auth::hasUser()) {
                return;
            }

            $user = \Illuminate\Support\Facades\Auth::user();
            if ($user && !$user->isAdmin()) {
                $query->whereHas('task');
            }
        });
    }

    public function task()
    {
        return $this->belongsTo(Task::class);
    }
}
