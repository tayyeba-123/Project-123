<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Task extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'description',
        'priority',
        'due_date',
        'time_estimate',
        'story_points',
        'status',
        'created_by',
        'assigned_to',           // Make sure this is here
        'pair_programmer_id',
    ];

    protected $casts = [
        'due_date' => 'date',
        'time_estimate' => 'decimal:2'
    ];

    protected $appends = ['assigned_to_name', 'pair_programmer_name'];

    const STATUS_NEW = 'New';
    const STATUS_OPEN = 'Open';
    const STATUS_IN_PROGRESS = 'In Progress';
    const STATUS_COMPLETED = 'Completed';

    public static function getStatuses()
    {
        return [
            self::STATUS_NEW,
            self::STATUS_OPEN,
            self::STATUS_IN_PROGRESS,
            self::STATUS_COMPLETED,
        ];
    }

    // Relationships
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // ADD THIS RELATIONSHIP
    public function assignedTo()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function assignees()
    {
        return $this->belongsToMany(User::class, 'task_assignees', 'task_id', 'user_id');
    }

    public function pairProgrammer()
    {
        return $this->belongsTo(User::class, 'pair_programmer_id');
    }

    public function comments()
    {
        return $this->hasMany(TaskComment::class);
    }

    // Scopes
    public function scopeByStatus($query, $status)
    {
        return $query->where('status', $status);
    }

    public function scopeOverdue($query)
    {
        return $query->where('due_date', '<', now())
                    ->whereNotIn('status', [self::STATUS_COMPLETED]);
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('assigned_to', $userId)
                    ->orWhereHas('assignees', function ($q) use ($userId) {
                        $q->where('user_id', $userId);
                    });
    }

    public function scopeForPairProgrammer($query, $userId)
    {
        return $query->where('pair_programmer_id', $userId);
    }

    // Accessors
    public function getIsOverdueAttribute()
    {
        return $this->due_date && 
               $this->due_date->isPast() && 
               $this->status !== self::STATUS_COMPLETED;
    }

    public function getAssignedToNameAttribute()
    {
        return $this->assignedTo ? $this->assignedTo->name : null;
    }

    public function getPairProgrammerNameAttribute()
    {
        return $this->pairProgrammer ? $this->pairProgrammer->name : null;
    }

    public function getAssigneeNamesAttribute()
    {
        return $this->assignees->pluck('name')->toArray();
    }
}