<?php

namespace App\Models\User;

use App\Models\Company\Company;
use App\Models\Master\Timetable\Timetable;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

class UserTimetable extends Model
{
    use HasUuids, SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
        'is_recording' => 'boolean',
        'is_streaming' => 'boolean',
        'attempt' => 'integer',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class, 'company_id', 'id');
    }

    public function timetable()
    {
        return $this->belongsTo(Timetable::class, 'timetable_id', 'id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function userModuleQuestions()
    {
        return $this->hasMany(UserModuleQuestion::class, 'user_timetable_id', 'id');
    }

    public function examLiveSession()
    {
        return $this->hasOne(\App\Models\Exam\ExamLiveSession::class, 'user_timetable_id', 'id');
    }

    public function canResetOrRepeat(): bool
    {
        if (! $this->timetable) {
            return false;
        }
        return $this->timetable->allowsRepeat();
    }

    protected static function boot()
    {
        parent::boot();

        static::addGlobalScope('user_scope', function (Builder $builder) {
            $user = Auth::user();

            if ($user && ! $user->hasRole('Anonymous')) {
                $builder->where(function ($query) use ($user) {
                    $query->where('company_id', optional($user?->company)?->id)
                        ->orWhereHas('timetable', function ($q) {
                            $q->where('is_simulation', 'true');
                        })
                        ->orWhereNull('company_id');
                });
            }

            $builder->orderBy('order', 'asc');
        });

        static::creating(function ($modelCreate) {
            $lastOrder = static::max('order');
            $modelCreate->order = $lastOrder ? $lastOrder + 1 : 1;
            $modelCreate->company_id = $modelCreate->company_id ?? (auth()->user() ? auth()->user()->company_id : Company::getCached()->id);
        });
    }

    public function recalculateMark($evaluateQuestions = true, $markAsDone = false)
    {
        $questions = $this->userModuleQuestions()
            ->withoutGlobalScopes()
            ->with([
                'timetableAnswer' => fn($q) => $q->withoutGlobalScopes(),
                'timetableQuestion' => fn($q) => $q->withoutGlobalScopes(),
            ])
            ->get();

        $correctCount = 0;

        if ($evaluateQuestions) {
            $correctIds = [];
            $wrongIds = [];
            $unansweredIds = [];
            $checkIds = [];

            foreach ($questions as $q) {
                $type = $q->timetableQuestion->type ?? 'single';

                if ($type === 'essay') {
                    if ($q->status === 'correct') {
                        $correctCount++;
                        continue;
                    }
                    if ($q->status === 'wrong') {
                        continue;
                    }
                    if (! empty($q->essay_answer)) {
                        $checkIds[] = $q->id;
                    } else {
                        $unansweredIds[] = $q->id;
                    }
                    continue;
                }

                if ($q->timetable_answer_id) {
                    if ($q->timetableAnswer && $q->timetableAnswer->is_correct) {
                        $correctIds[] = $q->id;
                        $correctCount++;
                    } else {
                        $wrongIds[] = $q->id;
                    }
                } else {
                    $unansweredIds[] = $q->id;
                }
            }

            if (! empty($correctIds)) {
                UserModuleQuestion::withoutGlobalScopes()->whereIn('id', $correctIds)->update(['status' => 'correct']);
            }
            if (! empty($wrongIds)) {
                UserModuleQuestion::withoutGlobalScopes()->whereIn('id', $wrongIds)->update(['status' => 'wrong']);
            }
            if (! empty($unansweredIds)) {
                UserModuleQuestion::withoutGlobalScopes()->whereIn('id', $unansweredIds)->update(['status' => 'unanswered']);
            }
            if (! empty($checkIds)) {
                UserModuleQuestion::withoutGlobalScopes()->whereIn('id', $checkIds)->update(['status' => 'check']);
            }
        } else {
            $correctCount = $questions->where('status', 'correct')->count();
        }

        $total = $questions->count();
        $mark = $total > 0 ? round(($correctCount / $total) * 100, 2) : 0;
        $mark = min($mark, 100);

        $updateData = ['mark' => $mark];
        if ($markAsDone || $this->status !== 'done') {
            $updateData['status'] = 'done';
            if (is_null($this->end_exam)) {
                $updateData['end_exam'] = now();
            }
        }

        $this->update($updateData);

        // Tutup sesi live jika masih aktif
        \App\Models\Exam\ExamLiveSession::withoutGlobalScopes()
            ->where('user_timetable_id', $this->id)
            ->where('is_active', true)
            ->update([
                'is_active' => false,
                'connection_status' => 'disconnected',
                'end_time' => now(),
            ]);

        return $mark;
    }

    public function scopeSearch($query, $search)
    {
        return $query->where(function ($q) use ($search) {
            $q->where('start_process', 'ilike', "%{$search}%")
                ->orWhere('start_exam', 'ilike', "%{$search}%")
                ->orWhere('end_exam', 'ilike', "%{$search}%")
                ->orWhere('mark', 'ilike', "%{$search}%")
                ->orWhere('status', 'ilike', "%{$search}%")
                ->orWhereHas('user', function ($qd) use ($search) {
                    $qd->where('name', 'ilike', "%{$search}%")
                        ->orWhere('nim', 'ilike', "%{$search}%")
                        ->orWhere('username', 'ilike', "%{$search}%")
                        ->orWhere('email', 'ilike', "%{$search}%");
                })
                ->orWhereHas('timetable', function ($qd) use ($search) {
                    $qd->where('name', 'ilike', "%{$search}%")
                        ->orWhere('description', 'ilike', "%{$search}%")
                        ->orWhere('start_time', 'ilike', "%{$search}%")
                        ->orWhere('end_time', 'ilike', "%{$search}%")
                        ->orWhereHas('module', function ($qd) use ($search) {
                            $qd->where('name', 'ilike', "%{$search}%")
                                ->orWhere('description', 'ilike', "%{$search}%");
                        });
                })
                ->orWhereHas('userModuleQuestions.timetableQuestion', function ($qd) use ($search) {
                    $qd->where('question', 'ilike', "%{$search}%");
                })
                ->orWhereHas('company', function ($qd) use ($search) {
                    $qd->where('name', 'ilike', "%{$search}%");
                });
        });
    }

    public function getRemainingTime()
    {
        if (!$this->start_exam) {
            return 0;
        }

        $startTime = \Carbon\Carbon::parse($this->start_exam);
        $duration = $this->timetable->module->duration ?? 60;
        $pauseSeconds = (int) ($this->pause_total_seconds ?? 0);
        $additionalSeconds = (int) ($this->additional_time_seconds ?? 0);
        
        if (!is_null($this->paused_at)) {
            $pausedAt = \Carbon\Carbon::parse($this->paused_at);
            $currentPauseDelta = (int) abs(now()->diffInSeconds($pausedAt));
            $pauseSeconds += $currentPauseDelta;
        }

        $endTime = $startTime->copy()->addMinutes($duration)->addSeconds($pauseSeconds)->addSeconds($additionalSeconds);
        return max(0, $endTime->timestamp - now()->timestamp);
    }
}

