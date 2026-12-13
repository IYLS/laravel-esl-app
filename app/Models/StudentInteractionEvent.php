<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class StudentInteractionEvent extends Model
{
    use HasFactory;

    protected $table = 'student_interaction_events';

    public const CATEGORY_VIDEO = 'video';
    public const CATEGORY_EXERCISE = 'exercise';
    public const CATEGORY_FEEDBACK = 'feedback';

    public const VIDEO_TYPES = ['play', 'pause', 'stop', 'rewind', 'forward'];
    public const EXERCISE_TYPES = ['check', 'try_again', 'reset'];
    public const FEEDBACK_TYPES = ['directive', 'explanatory', 'elaborative', 'knowledge'];

    /** Mapea el event_type de feedback al nombre canónico en tracking_feedback_usage. */
    public const FEEDBACK_TYPE_LABELS = [
        'directive' => 'Directive',
        'explanatory' => 'Explanatory',
        'elaborative' => 'Elaborative',
        'knowledge' => 'Knowledge of Correct Response',
    ];

    protected $fillable = [
        'user_id',
        'unit_id',
        'exercise_id',
        'question_id',
        'tracking_id',
        'attempt_number',
        'event_category',
        'event_type',
        'duration_seconds',
        'video_time_from',
        'video_time_to',
        'metadata',
        'occurred_at',
    ];

    protected $casts = [
        'attempt_number' => 'integer',
        'duration_seconds' => 'integer',
        'video_time_from' => 'float',
        'video_time_to' => 'float',
        'metadata' => 'array',
        'occurred_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class);
    }

    public function exercise()
    {
        return $this->belongsTo(Exercise::class);
    }

    public function question()
    {
        return $this->belongsTo(Question::class);
    }

    public function tracking()
    {
        return $this->belongsTo(Tracking::class);
    }
}
