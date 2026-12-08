<?php

namespace App\Http\Controllers\Api\Exam;

use Agence104\LiveKit\AccessToken;
use Agence104\LiveKit\AccessTokenOptions;
use Agence104\LiveKit\VideoGrant;
use App\Http\Controllers\Controller;
use App\Models\Exam\ExamAlert;
use App\Models\Exam\ExamLiveSession;
use App\Models\Exam\ExamRecording;
use App\Models\Master\Question\ModuleQuestion;
use App\Models\Master\Timetable\Timetable;
use App\Models\Timetable\TimetableQuestion;
use App\Models\User\UserModuleQuestion;
use App\Models\User\UserTimetable;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ExamApiController extends Controller
{
    protected $userTimetableId;
    protected $userTimetable;
    protected $remainingTime = 0;

    /**
     * Get the initial state of the exam for the student.
     */
    public function getInitialState($userTimetableId)
    {
        $hasEssayAnswerColumn = $this->hasEssayAnswerColumn();

        $userTimetable = UserTimetable::withoutGlobalScopes()
            ->select('id', 'user_id', 'status', 'start_exam', 'paused_at', 'pause_total_seconds', 'additional_time_seconds', 'is_camera', 'is_recording', 'is_streaming', 'company_id', 'timetable_id')
            ->with([
                'user:id,name,nim,username',
                'timetable' => function ($q) {
                    $q->withoutGlobalScopes()->select('id', 'module_id', 'company_id', 'is_simulation', 'is_camera');
                },
                'timetable.module' => function ($q) {
                    $q->withoutGlobalScopes()->select('id', 'name', 'duration', 'random_answer');
                },
                'timetable.timetableModule' => function ($q) {
                    $q->withoutGlobalScopes()->select('id', 'timetable_id', 'module_id', 'random_answer');
                },
            ])
            ->where('id', $userTimetableId)
            ->firstOrFail();

        $this->userTimetableId = $userTimetableId;
        $this->userTimetable = $userTimetable;

        $user = Auth::user();
        $isAdmin = $user && ($user->hasAnyRole(['admin', 'superadmin', 'Admin', 'Super Admin', 'dosen', 'Dosen', 'pengawas', 'Pengawas']) || ! $user->hasRole('Mahasiswa'));

        // 1. Calculate remaining time
        $this->calculateRemainingTime($isAdmin);


        // 2. Fetch Questions & Navigation
        $questionSelects = ['id', 'is_mark', 'timetable_answer_id', 'timetable_question_id', 'order'];
        if ($hasEssayAnswerColumn) {
            $questionSelects[] = 'essay_answer';
        }

        $questions = UserModuleQuestion::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->select($questionSelects)
            ->with([
                'timetableQuestion' => function ($q) {
                    $q->withoutGlobalScopes()->select('id', 'type', 'question', 'description', 'latex', 'latex_preview_png', 'images');
                },
                'timetableQuestion.answers' => function ($q) {
                    $q->withoutGlobalScopes()->select('id', 'timetable_question_id', 'context', 'images', 'latex', 'latex_preview_png', 'order');
                },
            ])
            ->where('user_timetable_id', $userTimetableId)
            ->orderBy('order')
            ->get()
            ->values();

        // Auto-healing: Jika soal masih kosong pada sesi ini, coba generate dari jadwal/modul
        if ($questions->isEmpty()) {
            $this->autoPopulateUserQuestions($userTimetable);

            $questions = UserModuleQuestion::withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->select($questionSelects)
                ->with([
                    'timetableQuestion' => function ($q) {
                        $q->withoutGlobalScopes()->select('id', 'type', 'question', 'description', 'latex', 'latex_preview_png', 'images');
                    },
                    'timetableQuestion.answers' => function ($q) {
                        $q->withoutGlobalScopes()->select('id', 'timetable_question_id', 'context', 'images', 'latex', 'latex_preview_png', 'order');
                    },
                ])
                ->where('user_timetable_id', $userTimetableId)
                ->orderBy('order')
                ->get()
                ->values();
        }

        $shouldRandomizeAnswer = (bool) (
            $userTimetable->timetable?->timetableModule?->random_answer
            ?? $userTimetable->timetable?->module?->random_answer
            ?? false
        );

        $questions->each(function ($q) use ($shouldRandomizeAnswer, $userTimetableId) {
            if ($q->timetableQuestion) {
                $tqImages = $q->timetableQuestion->images;
                if (is_string($tqImages)) {
                    $tqImages = json_decode($tqImages, true) ?? [];
                }
                if (is_array($tqImages)) {
                    $q->timetableQuestion->images = array_values(array_map(fn ($img) => media_url($img), $tqImages));
                }

                if ($q->timetableQuestion->answers) {
                    $q->timetableQuestion->answers->each(function ($ans) {
                        $ansImages = $ans->images;
                        if (is_string($ansImages)) {
                            $ansImages = json_decode($ansImages, true) ?? [];
                        }
                        if (is_array($ansImages)) {
                            $ans->images = array_values(array_map(fn ($img) => media_url($img), $ansImages));
                        }
                    });

                    // Urutkan opsi jawaban: deterministik acak per peserta jika random_answer aktif, atau urut sesuai order
                    $sortedAnswers = ($shouldRandomizeAnswer && $q->timetableQuestion->type !== 'essay')
                        ? $q->timetableQuestion->answers->sortBy(fn ($ans) => md5($userTimetableId.'|'.$q->id.'|'.$ans->id))->values()
                        : $q->timetableQuestion->answers->sortBy('order')->values();

                    $q->timetableQuestion->setRelation('answers', $sortedAnswers);
                }
            }
        });

        $navigation = $questions->map(function ($q) use ($hasEssayAnswerColumn) {
            $essayAnswer = $hasEssayAnswerColumn ? ($q->essay_answer ?? null) : null;
            $isAnswered = ! is_null($q->timetable_answer_id) || (! is_null($essayAnswer) && trim($essayAnswer) !== '');

            return [
                'id' => $q->id,
                'isMarked' => $isAnswered && (bool) $q->is_mark,
                'isAnswered' => $isAnswered,
                'order' => $q->order,
            ];
        })->values();

        $alertCount = ExamAlert::where('user_timetable_id', $userTimetableId)->count();

        // 3. Initialize Live Session if not exists
        $liveSession = ExamLiveSession::where('user_timetable_id', $userTimetableId)
            ->where('user_id', Auth::id())
            ->where('is_active', true)
            ->first();

        // 4. Initialize Recording if needed
        $currentRecording = ExamRecording::where('user_timetable_id', $userTimetableId)
            ->where('status', 'recording')
            ->first();

        $timetable = $userTimetable->timetable;
        $isSimulation = $timetable ? $timetable->isSimulation() : false;
        $allowsRepeat = $timetable ? $timetable->allowsRepeat() : false;
        $requiresToken = $timetable ? $timetable->requiresToken() : true;
        $tokenCode = $timetable ? $timetable->code : null;

        return response()->json([
            'userTimetable' => $userTimetable,
            'remainingTime' => $isAdmin ? 9999999 : (int) $this->remainingTime,
            'isNoTimeLimit' => $isAdmin,
            'isAdmin' => $isAdmin,
            'isPaused' => !is_null($userTimetable->paused_at),
            'questions' => $questions,
            'navigation' => $navigation,
            'alertCount' => $alertCount,
            'liveSession' => $liveSession,
            'isCameraEnabled' => (bool) $userTimetable->is_camera,
            'isRecordingEnabled' => (bool) $userTimetable->is_recording,
            'isStreamingEnabled' => (bool) $userTimetable->is_streaming,
            'isSimulation' => $isSimulation,
            'allowsRepeat' => $allowsRepeat,
            'requiresToken' => $requiresToken,
            'tokenCode' => $tokenCode,
        ]);
    }

    public function restartExam(Request $request, $userTimetableId = null)
    {
        $id = $userTimetableId ?: $request->input('user_timetable_id');

        $oldUserTimetable = UserTimetable::withoutGlobalScopes()
            ->with(['timetable' => function ($q) {
                $q->withoutGlobalScopes();
            }])
            ->findOrFail($id);

        if ($oldUserTimetable->user_id !== Auth::id() && ! Auth::user()->hasAnyRole(['admin', 'superadmin', 'Admin', 'Super Admin', 'pengawas', 'Pengawas'])) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        if (! $oldUserTimetable->canResetOrRepeat()) {
            return response()->json(['error' => 'Ujian ini tidak mendukung pengulangan.'], 403);
        }

        $newUserTimetableId = null;

        DB::transaction(function () use ($id, $oldUserTimetable, &$newUserTimetableId) {
            $timetable = $oldUserTimetable->timetable;
            $userId = Auth::id() ?: $oldUserTimetable->user_id;

            $attemptCount = UserTimetable::withoutGlobalScopes()
                ->where('user_id', $userId)
                ->where('timetable_id', $timetable->id)
                ->count();

            $nextAttempt = $attemptCount + 1;

            $newUserTimetable = UserTimetable::create([
                'user_id' => $userId,
                'timetable_id' => $timetable->id,
                'start_process' => now(),
                'studys' => $timetable->studys,
                'company_id' => $timetable->company_id,
                'is_camera' => $timetable?->is_camera ?? false,
                'is_recording' => $timetable?->is_recording ?? false,
                'is_streaming' => $timetable?->is_streaming ?? false,
                'status' => 'warning',
                'attempt' => $nextAttempt,
            ]);

            $newUserTimetableId = $newUserTimetable->id;

            $oldQuestions = UserModuleQuestion::withoutGlobalScopes()
                ->where('user_timetable_id', $oldUserTimetable->id)
                ->orderBy('order')
                ->get();

            $now = now();
            $userModuleQuestionsData = [];

            if ($oldQuestions->isNotEmpty()) {
                foreach ($oldQuestions as $q) {
                    $userModuleQuestionsData[] = [
                        'id' => (string) Str::uuid(),
                        'user_timetable_id' => $newUserTimetable->id,
                        'timetable_module_id' => $q->timetable_module_id,
                        'timetable_question_id' => $q->timetable_question_id,
                        'study_id' => $q->study_id,
                        'company_id' => $q->company_id,
                        'order' => $q->order,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            } else if ($timetable->timetableModule) {
                $tqs = TimetableQuestion::withoutGlobalScope('user_scope')
                    ->where('timetable_module_id', $timetable->timetableModule->id)
                    ->get();
                foreach ($tqs as $index => $tq) {
                    $userModuleQuestionsData[] = [
                        'id' => (string) Str::uuid(),
                        'user_timetable_id' => $newUserTimetable->id,
                        'timetable_module_id' => $timetable->timetableModule->id,
                        'timetable_question_id' => $tq->id,
                        'study_id' => $tq->study_id,
                        'company_id' => $timetable->company_id,
                        'order' => $index + 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            if (! empty($userModuleQuestionsData)) {
                foreach (array_chunk($userModuleQuestionsData, 200) as $chunk) {
                    UserModuleQuestion::insert($chunk);
                }
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Simulasi ujian berhasil diulang.',
            'new_user_timetable_id' => $newUserTimetableId,
            'redirect_url' => "/exam/detail/{$newUserTimetableId}/react",
        ]);
    }

    /**
     * Save answer for a specific question.
     */
    public function saveAnswer(Request $request)
    {
        $hasEssayAnswerColumn = $this->hasEssayAnswerColumn();

        $validated = $request->validate([
            'question_navigation_id' => 'required|exists:user_module_questions,id',
            'timetable_answer_id' => 'nullable',
            'essay_answer' => 'nullable|string',
            'is_mark' => 'boolean',
        ]);

        $userModuleQuestion = UserModuleQuestion::findOrFail($validated['question_navigation_id']);

        // Ensure student owns this question
        $userTimetable = UserTimetable::findOrFail($userModuleQuestion->user_timetable_id);
        if ($userTimetable->user_id !== Auth::id() && ! Auth::user()->hasRole('admin')) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        if (!is_null($userTimetable->paused_at)) {
            return response()->json(['error' => 'Ujian sedang di-pause oleh pengawas.'], 403);
        }

        $timetableAnswerId = $validated['timetable_answer_id'] ?? null;
        $essayAnswer = $validated['essay_answer'] ?? null;
        $isAnswered = ! is_null($timetableAnswerId) || (! is_null($essayAnswer) && trim($essayAnswer) !== '');

        $payload = [
            'timetable_answer_id' => $timetableAnswerId,
            'is_mark' => $isAnswered ? ($validated['is_mark'] ?? $userModuleQuestion->is_mark) : false,
        ];

        if ($hasEssayAnswerColumn) {
            $payload['essay_answer'] = $essayAnswer;
        }

        $userModuleQuestion->update($payload);

        return response()->json(['success' => true]);
    }

    /**
     * Toggle Mark.
     */
    public function toggleMark(Request $request)
    {
        $validated = $request->validate([
            'question_navigation_id' => 'required|exists:user_module_questions,id',
        ]);

        $userModuleQuestion = UserModuleQuestion::findOrFail($validated['question_navigation_id']);
        
        // Ensure student owns this question
        $userTimetable = UserTimetable::findOrFail($userModuleQuestion->user_timetable_id);
        if ($userTimetable->user_id !== Auth::id() && ! Auth::user()->hasRole(['Admin', 'Super Admin', 'admin'])) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $type = $userModuleQuestion->timetableQuestion->type ?? 'single';
        $hasEssayAnswer = $this->hasEssayAnswerColumn();
        $essayAnswer = $hasEssayAnswer ? ($userModuleQuestion->essay_answer ?? null) : null;
        
        $isAnswered = $type === 'essay'
            ? (! is_null($essayAnswer) && trim($essayAnswer) !== '')
            : (! is_null($userModuleQuestion->timetable_answer_id));

        if (! $isAnswered) {
            return response()->json(['error' => 'Soal belum dijawab. Ragu-ragu hanya dapat ditandai setelah menjawab soal.'], 422);
        }

        $newMark = ! $userModuleQuestion->is_mark;
        $userModuleQuestion->update([
            'is_mark' => $newMark,
        ]);

        return response()->json(['is_mark' => $newMark]);
    }

    /**
     * Log a student alert (e.g. tab switch).
     */
    public function logAlert(Request $request)
    {
        $validated = $request->validate([
            'user_timetable_id' => 'required|exists:user_timetables,id',
            'alert_type' => 'required|string',
            'description' => 'required|string',
            'metadata' => 'nullable|array',
        ]);

        $userTimetable = UserTimetable::findOrFail($validated['user_timetable_id']);
        if ($userTimetable->user_id !== Auth::id() && ! Auth::user()->hasRole(['Admin', 'Super Admin', 'admin'])) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        ExamAlert::create([
            'timetable_id' => $userTimetable->timetable_id,
            'user_timetable_id' => $userTimetable->id,
            'alert_type' => $validated['alert_type'],
            'description' => $validated['description'],
            'metadata' => $validated['metadata'] ?? [],
        ]);

        $alertCount = ExamAlert::where('user_timetable_id', $userTimetable->id)->count();

        // Increment live session count
        $liveSession = ExamLiveSession::where('user_timetable_id', $userTimetable->id)->first();
        if ($liveSession) {
            $liveSession->incrementAlert();
        }

        return response()->json(['alertCount' => $alertCount]);
    }

    /**
     * Upload a recording chunk.
     */
    public function uploadChunk(Request $request)
    {
        $request->validate([
            'user_timetable_id' => 'required',
            'chunkBlob' => 'required', // Handles both File and Base64
            'chunkNumber' => 'required|integer',
        ]);

        $userTimetableId = $request->user_timetable_id;
        $chunkBlob = $request->chunkBlob;
        $chunkNumber = $request->chunkNumber;

        $userTimetable = UserTimetable::find($userTimetableId);
        if (! $userTimetable) {
            return response()->json(['error' => 'Timetable not found'], 404);
        }
        if ($userTimetable->user_id !== Auth::id() && ! Auth::user()->hasRole(['Admin', 'Super Admin', 'admin'])) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $currentRecording = ExamRecording::where('user_timetable_id', $userTimetableId)
            ->where('status', 'recording')
            ->first();

        if (! $currentRecording) {
            $currentRecording = ExamRecording::create([
                'timetable_id' => $userTimetable->timetable_id,
                'user_timetable_id' => $userTimetableId,
                'user_id' => $userTimetable->user_id,
                'start_time' => now(),
                'status' => 'recording',
            ]);
        }

        // Decode base64 OR handle file upload
        if ($request->hasFile('chunkBlob')) {
            $videoData = file_get_contents($request->file('chunkBlob')->getRealPath());
        } else {
            if (! preg_match('/^data:video\/[^;]+/', $chunkBlob)) {
                return response()->json(['error' => 'Invalid chunk format'], 400);
            }
            $videoData = base64_decode(preg_replace('#^data:video/[^;]+;.*base64,#i', '', $chunkBlob));
        }

        if ($videoData === false || empty($videoData)) {
            return response()->json(['error' => 'No video data received'], 400);
        }

        // Save file
        $baseDir = 'exam_recordings/chunks/'.$userTimetableId;
        $filename = $baseDir.'/'.$currentRecording->id.'_chunk_'.$chunkNumber.'.webm';
        Storage::disk('public')->put($filename, $videoData);

        $currentRecording->update([
            'chunk_number' => $chunkNumber,
            'file_size' => ($currentRecording->file_size ?? 0) + strlen($videoData),
        ]);

        return response()->json(['success' => true]);
    }

    /**
     * Upload the full recording at the end of the exam.
     */
    public function uploadFullRecording(Request $request)
    {
        $request->validate([
            'user_timetable_id' => 'required',
            'videoBlob' => 'required', // Handles both File and Base64
        ]);

        $userTimetableId = $request->user_timetable_id;
        $videoBlob = $request->videoBlob;

        $userTimetable = UserTimetable::find($userTimetableId);
        if (! $userTimetable) {
            return response()->json(['error' => 'Timetable not found'], 404);
        }
        if ($userTimetable->user_id !== Auth::id() && ! Auth::user()->hasRole(['Admin', 'Super Admin', 'admin'])) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $currentRecording = ExamRecording::where('user_timetable_id', $userTimetableId)
            ->where('status', 'recording')
            ->first();

        if (! $currentRecording) {
            $currentRecording = ExamRecording::create([
                'timetable_id' => $userTimetable->timetable_id,
                'user_timetable_id' => $userTimetableId,
                'user_id' => $userTimetable->user_id,
                'start_time' => now(),
                'status' => 'recording',
            ]);
        }

        // Decode base64 OR handle file upload
        if ($request->hasFile('videoBlob')) {
            $videoData = file_get_contents($request->file('videoBlob')->getRealPath());
        } else {
            if (! preg_match('/^data:video\/[^;]+/', $videoBlob)) {
                return response()->json(['error' => 'Invalid video format'], 400);
            }
            $videoData = base64_decode(preg_replace('#^data:video/[^;]+;.*base64,#i', '', $videoBlob));
        }

        if ($videoData === false || empty($videoData)) {
            return response()->json(['error' => 'No video data received'], 400);
        }

        // Save file
        $baseDir = 'exam_recordings/'.$userTimetableId;
        $filename = $baseDir.'/'.$currentRecording->id.'_full.webm';
        Storage::disk('public')->put($filename, $videoData);

        // Save to database directly
        $currentRecording->update([
            'video_path' => $filename,
            'file_size' => strlen($videoData),
            'end_time' => now(),
            'status' => 'completed', // Mark as completed since no chunk merging is needed
        ]);

        return response()->json(['success' => true]);
    }

    /**
     * Heartbeat to update live session activity.
     */
    public function updateLiveSession($userTimetableId, Request $request)
    {
        $isAdmin = Auth::user() && Auth::user()->hasRole(['Admin', 'Super Admin', 'Pengawas', 'admin']);

        $liveSession = ExamLiveSession::where('user_timetable_id', $userTimetableId)
            ->when(! $isAdmin, function ($query) {
                $query->where('user_id', Auth::id());
            })
            ->first();

        if ($liveSession) {
            $connStatus = strtolower($request->connection_status ?? 'connected');
            if ($connStatus === 'connection error') {
                $connStatus = 'error';
            }

            $liveSession->update([
                'last_activity' => now(),
                'connection_status' => $connStatus,
                'camera_status' => $request->camera_status ?? $liveSession->camera_status,
                'peer_id' => $request->peer_id ?? $liveSession->peer_id,
                'answered_questions' => $request->answered_count ?? $liveSession->answered_questions,
                'current_question_number' => $request->current_number ?? $liveSession->current_question_number,
            ]);
        }

        return response()->json(['success' => true]);
    }

    /**
     * Merge all uploaded chunks into a single video using FFmpeg.
     * Called after the last chunk has been uploaded (when the exam ends).
     */
    public function mergeRecordingChunks(Request $request)
    {
        $request->validate([
            'user_timetable_id' => 'required',
        ]);

        $userTimetableId = $request->user_timetable_id;

        $userTimetable = UserTimetable::find($userTimetableId);
        if (! $userTimetable) {
            return response()->json(['error' => 'Timetable not found'], 404);
        }
        if ($userTimetable->user_id !== Auth::id() && ! Auth::user()->hasRole(['Admin', 'Super Admin', 'admin'])) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $currentRecording = ExamRecording::where('user_timetable_id', $userTimetableId)
            ->where('status', 'recording')
            ->first();

        if (! $currentRecording) {
            return response()->json(['error' => 'No active recording found'], 404);
        }

        $chunksDir = storage_path('app/public/exam_recordings/chunks/'.$userTimetableId);
        $outputDir = storage_path('app/public/exam_recordings/'.$userTimetableId);
        $outputFile = $outputDir.'/'.$currentRecording->id.'_merged.webm';
        $concatFile = $chunksDir.'/concat_list.txt';

        // Ensure output dir exists
        if (! is_dir($outputDir)) {
            mkdir($outputDir, 0755, true);
        }

        // Find all chunk files, sorted numerically
        $chunkPattern = $chunksDir.'/'.$currentRecording->id.'_chunk_*.webm';
        $chunkFiles = glob($chunkPattern);

        if (empty($chunkFiles)) {
            // No chunks found — mark as failed
            $currentRecording->update(['status' => 'failed', 'end_time' => now()]);

            return response()->json(['error' => 'No chunks found to merge'], 422);
        }

        // Sort by chunk number
        usort($chunkFiles, function ($a, $b) {
            preg_match('/_chunk_(\d+)\.webm$/', $a, $mA);
            preg_match('/_chunk_(\d+)\.webm$/', $b, $mB);

            return (int) ($mA[1] ?? 0) <=> (int) ($mB[1] ?? 0);
        });

        // Write FFmpeg concat list
        $lines = array_map(fn ($f) => "file '".str_replace("'", "'\\''", $f)."'", $chunkFiles);
        file_put_contents($concatFile, implode("\n", $lines));

        // Run FFmpeg in the background (non-blocking)
        $ffmpegBin = '/usr/bin/ffmpeg';
        $cmd = escapeshellcmd(
            "$ffmpegBin -y -f concat -safe 0 -i ".escapeshellarg($concatFile).
            ' -c copy '.escapeshellarg($outputFile)
        ).' > /dev/null 2>&1 &';

        exec($cmd);

        // Mark as completed and store final path
        $relPath = 'exam_recordings/'.$userTimetableId.'/'.$currentRecording->id.'_merged.webm';
        $currentRecording->update([
            'status' => 'merging',
            'video_path' => $relPath,
            'end_time' => now(),
        ]);

        Log::info('[Recording] FFmpeg merge triggered for recording #'.$currentRecording->id, [
            'chunks' => count($chunkFiles),
            'output' => $outputFile,
        ]);

        return response()->json([
            'success' => true,
            'chunk_count' => count($chunkFiles),
            'output_path' => $relPath,
        ]);
    }

    /**
     * Finish the exam.
     */
    public function finishExam($userTimetableId)
    {
        $userTimetable = UserTimetable::find($userTimetableId);
        if (! $userTimetable) {
            return response()->json(['error' => 'Data ujian tidak ditemukan.'], 404);
        }

        if ($userTimetable->status === 'done') {
            return response()->json([
                'success' => true,
                'redirect_url' => route('admin.exam.timetable'),
            ]);
        }

        if ($userTimetable->user_id !== Auth::id() && ! Auth::user()->hasRole('admin')) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        // Calculate score
        $questions = UserModuleQuestion::where('user_timetable_id', $userTimetableId)
            ->with(['timetableAnswer', 'timetableQuestion'])
            ->get();

        $total = $questions->count();
        $correct = 0;

        foreach ($questions as $q) {
            $type = $q->timetableQuestion->type ?? 'single';

            if ($type === 'essay') {
                if ($q->essay_answer) {
                    $q->update(['status' => 'check']);
                } else {
                    $q->update(['status' => 'unanswered']);
                }

                continue;
            }

            if ($q->timetable_answer_id) {
                if ($q->timetableAnswer && $q->timetableAnswer->is_correct) {
                    $q->update(['status' => 'correct']);
                    $correct++;
                } else {
                    $q->update(['status' => 'wrong']);
                }
            } else {
                $q->update(['status' => 'unanswered']);
            }
        }

        $mark = $total > 0 ? round(($correct / $total) * 100, 2) : 0;

        $userTimetable->update([
            'status' => 'done',
            'end_exam' => now(),
            'mark' => $mark,
        ]);

        // Close live session
        ExamLiveSession::where('user_timetable_id', $userTimetableId)->update([
            'is_active' => false,
            'end_time' => now(),
        ]);

        // Finalization background job removed because recording is now saved fully without chunking.

        return response()->json([
            'success' => true,
            'redirect_url' => route('admin.exam.history-timetable'),
        ]);
    }

    /**
     * Get a LiveKit token for the student to stream their camera.
     */
    public function getLiveKitToken($userTimetableId)
    {
        $userTimetable = UserTimetable::findOrFail($userTimetableId);
        if ($userTimetable->user_id !== Auth::id() && ! Auth::user()->hasRole(['Admin', 'Super Admin', 'admin'])) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }
        $user = Auth::user();

        $apiKey = config('services.livekit.api_key');
        $apiSecret = config('services.livekit.api_secret');
        $serverUrl = config('services.livekit.host');

        if (! $apiKey || ! $apiSecret || ! $serverUrl) {
            return response()->json(['error' => 'LiveKit credentials not configured'], 500);
        }

        $roomName = 'exam_'.$userTimetable->timetable_id;
        $identity = 'student_'.$user->id;

        // 1. Define participant and room details
        $tokenOptions = (new AccessTokenOptions)
            ->setIdentity($identity)
            ->setMetadata(json_encode([
                'name' => $user->name,
                'user_timetable_id' => $userTimetableId,
            ]));

        // 2. Define the video grants
        $videoGrant = (new VideoGrant)
            ->setRoomJoin()
            ->setRoomName($roomName)
            ->setCanPublish(true)
            ->setCanSubscribe(false); // Only publish for proctoring

        // 3. Initialize and generate the JWT Token
        try {
            $token = (new AccessToken($apiKey, $apiSecret))
                ->init($tokenOptions)
                ->setGrant($videoGrant)
                ->toJwt();

            return response()->json([
                'serverUrl' => $serverUrl,
                'token' => $token,
                'roomName' => $roomName,
                'identity' => $identity,
            ]);
        } catch (\Exception $e) {
            Log::error('LiveKit Token Generation Failed', [
                'error' => $e->getMessage(),
                'user_id' => $user->id,
            ]);

            return response()->json(['error' => 'Failed to generate token'], 500);
        }
    }

    /**
     * Get all active sessions for monitoring. (Admin Only)
     */
    public function getMonitoringSessions($timetableId)
    {
        // Ensure only admins/supervisors can access
        if (! Auth::user() || ! Auth::user()->hasRole(['Admin', 'Super Admin', 'Pengawas', 'admin'])) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $sessions = ExamLiveSession::with(['user', 'userTimetable'])
            ->where('timetable_id', $timetableId)
            ->where('is_active', true)
            ->get()
            ->map(function ($session) {
                return [
                    'id' => $session->id,
                    'user_id' => $session->user_id,
                    'user_timetable_id' => $session->user_timetable_id,
                    'name' => $session->user->name ?? 'Unknown',
                    'connection_status' => $session->connection_status,
                    'camera_status' => $session->camera_status,
                    'alert_count' => $session->alert_count,
                    'warning_count' => $session->warning_count,
                    'answered_questions' => $session->answered_questions,
                    'total_questions' => $session->total_questions,
                    'current_question' => $session->current_question_number,
                    'last_activity' => $session->last_activity ? $session->last_activity->toIso8601String() : null,
                    'identity' => 'student_'.$session->user_id,
                ];
            });

        return response()->json([
            'success' => true,
            'sessions' => $sessions,
        ]);
    }

    /**
     * Get a LiveKit token for the admin to monitor all streams. (Admin Only)
     */
    public function getMonitoringToken($timetableId)
    {
        // Ensure only admins/supervisors can access
        if (! Auth::user() || ! Auth::user()->hasRole(['Admin', 'Super Admin', 'Pengawas', 'admin'])) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $apiKey = config('services.livekit.api_key');
        $apiSecret = config('services.livekit.api_secret');
        $serverUrl = config('services.livekit.host');

        if (! $apiKey || ! $apiSecret || ! $serverUrl) {
            return response()->json(['error' => 'LiveKit credentials not configured'], 500);
        }

        $roomName = 'exam_'.$timetableId;
        $identity = 'admin_'.Auth::id();

        $tokenOptions = (new AccessTokenOptions)
            ->setIdentity($identity);

        // Admin can join and subscribe, but doesn't need to publish
        $videoGrant = (new VideoGrant)
            ->setRoomJoin()
            ->setRoomName($roomName)
            ->setCanPublish(false)
            ->setCanSubscribe(true);

        try {
            $token = (new AccessToken($apiKey, $apiSecret))
                ->init($tokenOptions)
                ->setGrant($videoGrant)
                ->toJwt();

            return response()->json([
                'serverUrl' => $serverUrl,
                'token' => $token,
                'roomName' => $roomName,
            ]);
        } catch (\Exception $e) {
            Log::error('Admin LiveKit Token Generation Failed', ['error' => $e->getMessage()]);

            return response()->json(['error' => 'Failed to generate admin token'], 500);
        }
    }

    /**
     * essay_answer is optional in some deployments.
     */
    private function hasEssayAnswerColumn(): bool
    {
        static $hasColumn;

        if ($hasColumn === null) {
            $hasColumn = Schema::hasColumn('user_module_questions', 'essay_answer');
        }

        return $hasColumn;
    }

    /**
     * Resume timer jika status sedang di-pause.
     * Menghitung akumulasi waktu jeda dan mengupdate database.
     */
    public function resumeTimerIfPaused(): int
    {
        // Refresh data terbaru dari database
        $this->userTimetable = UserTimetable::withoutGlobalScopes()
            ->select('id', 'paused_at', 'pause_total_seconds', 'additional_time_seconds', 'start_exam', 'timetable_id')
            ->with(['timetable.module:id,duration'])
            ->find($this->userTimetableId) ?? $this->userTimetable;

        if (!$this->userTimetable) {
            return 0;
        }

        if (!is_null($this->userTimetable->paused_at)) {
            $pausedAt = Carbon::parse($this->userTimetable->paused_at);
            // Hitung berapa detik ujian terhenti (dari paused_at sampai sekarang)
            $delta = (int) abs(now()->diffInSeconds($pausedAt));
            $newTotal = (int) ($this->userTimetable->pause_total_seconds ?? 0) + $delta;

            $this->userTimetable->update([
                'pause_total_seconds' => $newTotal,
                'paused_at' => null,
            ]);

            Log::info('⏯️ Resumed timer, accumulated pause seconds', [
                'user_timetable_id' => $this->userTimetable->id,
                'added_seconds' => $delta,
                'pause_total_seconds' => $newTotal,
            ]);
        }

        // Hitung ulang sisa waktu setelah update
        $this->calculateRemainingTime();
        return (int) $this->remainingTime;
    }

    /**
     * Send supervisor message to student (Admin Only)
     */
    public function sendSupervisorMessage(Request $request)
    {
        if (! Auth::user() || ! Auth::user()->hasRole(['Admin', 'Super Admin', 'Pengawas', 'admin'])) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $request->validate([
            'session_id' => 'nullable|integer',
            'user_timetable_id' => 'nullable|string',
            'message' => 'required|string|max:500',
        ]);

        $timetableId = null;
        $userTimetableId = $request->user_timetable_id;
        $studentName = 'peserta';

        if ($request->session_id) {
            $session = ExamLiveSession::with('user')->find($request->session_id);
            if ($session) {
                $timetableId = $session->timetable_id;
                $userTimetableId = $session->user_timetable_id;
                $studentName = $session->user->name ?? 'peserta';
            }
        }

        if (! $userTimetableId) {
            return response()->json(['error' => 'Sesi atau peserta tidak ditemukan'], 404);
        }

        if (! $timetableId) {
            $ut = \App\Models\User\UserTimetable::find($userTimetableId);
            if ($ut) {
                $timetableId = $ut->timetable_id;
            }
        }

        $alert = \App\Models\Exam\ExamAlert::create([
            'timetable_id' => $timetableId,
            'user_timetable_id' => $userTimetableId,
            'alert_type' => 'supervisor_message',
            'description' => 'Pesan dari supervisor: ' . $request->message,
            'metadata' => [
                'sender' => Auth::user()->name ?? 'Pengawas',
                'timestamp' => now()->toISOString(),
                'is_read' => false,
            ],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Pesan berhasil dikirim ke ' . $studentName,
            'alert' => $alert,
        ]);
    }

    /**
     * Kalkulasi sisa waktu berdasarkan start_exam, duration, dan pause_total_seconds.
     */
    private function calculateRemainingTime(bool $isAdmin = false)
    {
        if ($isAdmin) {
            $this->remainingTime = 9999999;
            return;
        }

        if (!$this->userTimetable || !$this->userTimetable->start_exam) {
            $this->remainingTime = 0;
            return;
        }

        $startTime = Carbon::parse($this->userTimetable->start_exam);
        // Pastikan relasi module sudah ada
        $duration = $this->userTimetable->timetable->module->duration ?? 60;
        $pauseSeconds = (int) ($this->userTimetable->pause_total_seconds ?? 0);
        $additionalSeconds = (int) ($this->userTimetable->additional_time_seconds ?? 0);
        
        if (!is_null($this->userTimetable->paused_at)) {
            $currentPauseDelta = (int) abs(now()->diffInSeconds(Carbon::parse($this->userTimetable->paused_at)));
            $pauseSeconds += $currentPauseDelta;
        }

        $endTime = $startTime->addMinutes($duration)->addSeconds($pauseSeconds)->addSeconds($additionalSeconds);
        $this->remainingTime = max(0, $endTime->timestamp - now()->timestamp);
    }

    /**
     * Public wrapper for autoPopulateUserQuestions so it can be called from Livewire/Session management.
     */
    public function autoPopulateUserQuestionsPublic(UserTimetable $userTimetable)
    {
        return $this->autoPopulateUserQuestions($userTimetable);
    }

    /**
     * Auto-populate questions for a user timetable if empty.
     */
    protected function autoPopulateUserQuestions(UserTimetable $userTimetable)
    {
        try {
            // Cek apakah soal sudah ada
            $hasQuestions = UserModuleQuestion::withoutGlobalScopes()
                ->where('user_timetable_id', $userTimetable->id)
                ->exists();

            if ($hasQuestions) {
                return;
            }

            $timetable = Timetable::withoutGlobalScopes()
                ->with(['timetableModule.module'])
                ->find($userTimetable->timetable_id);

            if (! $timetable) {
                return;
            }

            $transactionModule = $timetable->timetableModule;
            $hasQuestionsInTimetable = false;
            if ($transactionModule) {
                $hasQuestionsInTimetable = TimetableQuestion::withoutGlobalScope('user_scope')
                    ->where('timetable_module_id', $transactionModule->id)
                    ->exists();
            }

            // Jika timetableModule belum ada atau belum punya TimetableQuestion, lakukan sinkronisasi
            if (! $hasQuestionsInTimetable) {
                Timetable::syncModuleQuestions($timetable);
                $timetable->load('timetableModule.module');
                $transactionModule = $timetable->timetableModule;
            }

            if (! $transactionModule) {
                return;
            }

            $module = $transactionModule->module;
            $questionPickType = $module?->question_pick_type ?? 'manual';
            $categorySettings = $module?->category_question_settings ?? [];
            $topicSettings = $module?->topic_question_settings ?? [];
            $materialCategorySettings = $module?->material_category_question_settings ?? [];

            if (is_string($categorySettings)) {
                $categorySettings = json_decode($categorySettings, true) ?? [];
            }
            if (is_string($topicSettings)) {
                $topicSettings = json_decode($topicSettings, true) ?? [];
            }
            if (is_string($materialCategorySettings)) {
                $materialCategorySettings = json_decode($materialCategorySettings, true) ?? [];
            }

            $randomQuestionMode = optional($userTimetable->user?->company)->random_question_mode ?? 'topic_grouped';

            $allowedQuestionIds = null;
            if ($module) {
                $moduleQuestionQuery = ModuleQuestion::withoutGlobalScope('user_scope')
                    ->where('module_id', $module->id);

                if ($questionPickType === 'manual') {
                    $moduleQuestionQuery->where(function ($q) {
                        $q->whereNull('question_pick_type')
                            ->orWhere('question_pick_type', 'manual');
                    });
                } else {
                    $moduleQuestionQuery->where('question_pick_type', $questionPickType);
                }

                $allowedQuestionIds = $moduleQuestionQuery->pluck('question_id')->all();
            }

            $isAllQuestions = $module?->is_all_questions ?? false;
            $modulesQuestions = collect();

            if (! $isAllQuestions) {
                if ($questionPickType === 'category' && ! empty($categorySettings)) {
                    foreach ($categorySettings as $categoryId => $settings) {
                        foreach (['default', 'easy', 'medium', 'hard'] as $difficulty) {
                            $take = (int) ($settings[$difficulty] ?? 0);
                            if ($take <= 0) continue;

                            $query = TimetableQuestion::withoutGlobalScope('user_scope')
                                ->select('id', 'study_id', 'question_id', 'order')
                                ->where('timetable_module_id', $transactionModule->id)
                                ->where('category_question_id', $categoryId);

                            if (is_array($allowedQuestionIds)) {
                                $query->whereIn('question_id', $allowedQuestionIds);
                            }

                            if ($difficulty === 'default') {
                                $query->where(function ($q) {
                                    $q->where('difficulty', 'default')->orWhereNull('difficulty');
                                });
                            } else {
                                $query->where('difficulty', $difficulty);
                            }

                            if ($transactionModule->random_question) {
                                $query->inRandomOrder();
                            } else {
                                $query->orderBy('order');
                            }

                            $modulesQuestions = $modulesQuestions->merge($query->limit($take)->get());
                        }
                    }
                } elseif ($questionPickType === 'topic' && ! empty($topicSettings)) {
                    foreach ($topicSettings as $topicId => $settings) {
                        foreach (['default', 'easy', 'medium', 'hard'] as $difficulty) {
                            $take = (int) ($settings[$difficulty] ?? 0);
                            if ($take <= 0) continue;

                            $query = TimetableQuestion::withoutGlobalScope('user_scope')
                                ->select('id', 'study_id', 'question_id', 'order')
                                ->where('timetable_module_id', $transactionModule->id)
                                ->where('topic_id', $topicId);

                            if (is_array($allowedQuestionIds)) {
                                $query->whereIn('question_id', $allowedQuestionIds);
                            }

                            if ($difficulty === 'default') {
                                $query->where(function ($q) {
                                    $q->where('difficulty', 'default')->orWhereNull('difficulty');
                                });
                            } else {
                                $query->where('difficulty', $difficulty);
                            }

                            if ($transactionModule->random_question) {
                                $query->inRandomOrder();
                            } else {
                                $query->orderBy('order');
                            }

                            $modulesQuestions = $modulesQuestions->merge($query->limit($take)->get());
                        }
                    }
                }
            }

            if ($modulesQuestions->isEmpty()) {
                $query = TimetableQuestion::withoutGlobalScope('user_scope')
                    ->select('id', 'study_id', 'question_id', 'order', 'topic_id')
                    ->where('timetable_module_id', $transactionModule->id);

                if (is_array($allowedQuestionIds)) {
                    $query->whereIn('question_id', $allowedQuestionIds);
                }

                if ($transactionModule->random_question) {
                    if ($randomQuestionMode === 'topic_grouped') {
                        $query->orderBy('topic_id', 'asc');
                    } else {
                        $query->inRandomOrder();
                    }
                } else {
                    $query->orderBy('order');
                }

                $modulesQuestions = $query->get();
            }

            if ($modulesQuestions->isNotEmpty()) {
                $modulesQuestions = $modulesQuestions->unique('id')->values();

                if ($transactionModule->random_question) {
                    if ($randomQuestionMode === 'fully_random') {
                        $modulesQuestions = $modulesQuestions->shuffle()->values();
                    } else {
                        $modulesQuestions = $modulesQuestions
                            ->groupBy(fn ($item) => (string) ($item->topic_id ?? ''))
                            ->sortKeys()
                            ->map(fn ($group) => $group->shuffle())
                            ->flatten(1)
                            ->values();
                    }
                } else {
                    $modulesQuestions = $modulesQuestions->sortBy('order')->values();
                }

                $limitTotalQuestions = $timetable->total_questions ?? $transactionModule->total_questions ?? $module?->total_questions ?? null;
                if ($limitTotalQuestions && (int) $limitTotalQuestions > 0 && $modulesQuestions->count() > (int) $limitTotalQuestions) {
                    $modulesQuestions = $modulesQuestions->take((int) $limitTotalQuestions)->values();
                }

                $userModuleQuestionsData = [];
                $now = Carbon::now();
                $companyId = $userTimetable->company_id ?: optional($userTimetable->user)->company_id;

                foreach ($modulesQuestions as $index => $moduleQuestion) {
                    $userModuleQuestionsData[] = [
                        'id' => (string) Str::uuid(),
                        'user_timetable_id' => $userTimetable->id,
                        'timetable_module_id' => $transactionModule->id,
                        'timetable_question_id' => $moduleQuestion->id,
                        'study_id' => $moduleQuestion->study_id,
                        'company_id' => $companyId,
                        'order' => $index + 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if (! empty($userModuleQuestionsData)) {
                    $chunks = array_chunk($userModuleQuestionsData, 200);
                    foreach ($chunks as $chunk) {
                        UserModuleQuestion::insert($chunk);
                    }
                    Log::info("AutoPopulateUserQuestions: inserted " . count($userModuleQuestionsData) . " questions for UserTimetable #{$userTimetable->id}.");
                }
            }
        } catch (\Throwable $e) {
            Log::error("AutoPopulateUserQuestions error for UserTimetable #{$userTimetable->id}: " . $e->getMessage());
        }
    }
}

