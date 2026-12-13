<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\Tracking;
use App\Models\UserResponse;
use App\Models\Exercise;
use App\Models\Question;
use App\Models\User;
use App\Models\Unit;
use App\Models\Group;
use App\Models\TrackingHelpUsage;
use App\Models\TrackingFeedbackUsage;
use App\Models\StudentInteractionEvent;
use App\Exports\ExportTracking;
use App\Exports\InteractionTimelineExport;
use Carbon\Carbon;
use Throwable;

class TrackingController extends Controller
{
    public function index(Request $request)
    {
        $groups = Group::all();
        $students = User::where('role', 'student')->get();
        
        // Obtener parámetros de query string
        $group_id = $request->query('group');
        $user_id = $request->query('student');
        
        // Aplicar filtros si existen (una sola query para evitar memory exhausted)
        $limit = 500;
        if ($user_id != null && $user_id != "any") {
            $tracking = Tracking::with(['user.group', 'exercise.section.unit', 'exercise.exerciseType'])
                ->where('user_id', $user_id)
                ->orderBy('created_at', 'desc')
                ->limit($limit)
                ->get();
        } else if ($group_id != "any" && $group_id != null) {
            $userIds = User::where('group_id', $group_id)->pluck('id');
            $tracking = Tracking::with(['user.group', 'exercise.section.unit', 'exercise.exerciseType'])
                ->whereIn('user_id', $userIds)
                ->orderBy('created_at', 'desc')
                ->limit($limit)
                ->get();
        } else {
            $tracking = Tracking::with(['user.group', 'exercise.section.unit', 'exercise.exerciseType'])
                ->orderBy('created_at', 'desc')
                ->limit(50)
                ->get();
        }

        // Pasar filtros actuales a la vista
        $currentGroup = $group_id ?? 'any';
        $currentStudent = $user_id ?? 'any';

        return view('tracking.index', compact('tracking', 'groups', 'students', 'currentGroup', 'currentStudent'));
    }

    public function executeFilter(Request $request)
    {
        $group_id = $request->group;
        $month_number = $request->month;
        $user_id = $request->student;

        // Redirigir con query strings para preservar los filtros
        $queryParams = [];
        if ($group_id && $group_id != "any") {
            $queryParams['group'] = $group_id;
        }
        if ($user_id && $user_id != "any") {
            $queryParams['student'] = $user_id;
        }

        return redirect()->route('tracking.index', $queryParams);
    }

    public function store(Request $request, $exercise_id, $user_id)
    {
        $exercise = Exercise::with(['section', 'exerciseType', 'questions', 'feedbacks'])->findOrFail($exercise_id);
        $unitId = optional($exercise->section)->unit_id;
        $createdTracking = null;

        $unlinkedResetCount = StudentInteractionEvent::where('user_id', $user_id)
            ->where('exercise_id', $exercise->id)
            ->whereNull('tracking_id')
            ->where('event_category', StudentInteractionEvent::CATEGORY_EXERCISE)
            ->where('event_type', 'reset')
            ->count();
        $requestedResetCount = max(0, (int) $request->input('reset_count', 0));
        $finalResetCount = max($requestedResetCount, $unlinkedResetCount);

        // Guardar tracking mínimo para voice recognition (no guarda respuestas)
        if ($exercise->exercise_type_id == 5) {
            $intent_number = Tracking::where('exercise_id', $exercise->id)->where('user_id', $user_id)->count() + 1;
            $submitAction = $this->resolveSubmitAction($request, $intent_number);

            $vr_tracking = new Tracking;
            $vr_tracking->intent_number = "$intent_number";
            $vr_tracking->submit_action = $submitAction;
            $vr_tracking->reset_count = $finalResetCount;
            $vr_tracking->time_spent_in_seconds = 0;
            $vr_tracking->correct_answers = "0";
            $vr_tracking->wrong_answers = "0";
            $vr_tracking->exercise_id = $exercise_id;
            $vr_tracking->unit_id = $unitId;
            $vr_tracking->user_id = $user_id;
            $vr_tracking->save();

            $createdTracking = $vr_tracking;
            $this->linkPendingEventsAndRecordSubmit(
                $vr_tracking,
                (int) $user_id,
                (int) $exercise->id,
                $unitId ? (int) $unitId : null,
                $intent_number,
                $submitAction,
                $finalResetCount,
                $unlinkedResetCount
            );
        }

        if ($exercise->exercise_type_id != 5) {
            $tracking = new Tracking;

            $intent_number = Tracking::where('exercise_id', $exercise->id)->where('user_id', $user_id)->count() + 1;
            $submitAction = $this->resolveSubmitAction($request, $intent_number);

            $tracking->intent_number = "$intent_number";
            $tracking->submit_action = $submitAction;
            $tracking->reset_count = $finalResetCount;

            if ($request->time == null) {
                $tracking->time_spent_in_seconds = 0;
            } else {
                // Convertir formato "HH:MM:SS" o "MM:SS" a segundos
                $time = $request->time;
                $parts = explode(':', $time);

                if (count($parts) == 3) {
                    $tracking->time_spent_in_seconds = (int) $parts[0] * 3600 + (int) $parts[1] * 60 + (int) $parts[2];
                } elseif (count($parts) == 2) {
                    $tracking->time_spent_in_seconds = (int) $parts[0] * 60 + (int) $parts[1];
                } else {
                    $tracking->time_spent_in_seconds = (int) $time;
                }
            }

            $tracking->correct_answers = $request->correct === null ? "0" : $request->correct;
            $tracking->wrong_answers = $request->wrong === null ? "0" : $request->wrong;
            $tracking->exercise_id = $exercise_id;
            $tracking->unit_id = $unitId;
            $tracking->user_id = $user_id;
            $tracking->save();

            if ($exercise != null && $exercise->exerciseType->underscore_name != 'form') {
                if ($request->responses != null) {
                    foreach ($request->responses as $id => $response) {
                        $user_response = new UserResponse;
                        if ($response == null) {
                            $response = "";
                        }
                        $user_response->response = $response;
                        $user_response->question_id = $id;
                        $user_response->tracking_id = $tracking->id;
                        $user_response->save();
                    }
                }
            } else {
                foreach ($exercise->questions as $question) {
                    if (! $question->exclusive_responses) {
                        if ($request->answers != null) {
                            foreach ($request->answers as $id => $answer) {
                                $question_id = $id;
                                foreach ($answer as $a) {
                                    foreach ($a as $response) {
                                        $user_response = new UserResponse;
                                        $user_response->response = $response;
                                        $user_response->question_id = $question_id;
                                        $user_response->tracking_id = $tracking->id;
                                        $user_response->save();
                                    }
                                }
                            }
                        }
                    } else {
                        if ($request->answers != null) {
                            foreach ($request->answers as $id => $answer) {
                                $question_id = $id;
                                foreach ($answer as $response) {
                                    $user_response = new UserResponse;
                                    $user_response->response = $response;
                                    $user_response->question_id = $question_id;
                                    $user_response->tracking_id = $tracking->id;
                                    $user_response->save();
                                }
                            }
                        }
                    }
                }
            }

            // Contadores y tiempos de feedback por pregunta y tipo
            foreach ($exercise->questions as $question) {
                $qid = $question->id;
                $perQuestionFeedback = [
                    'Directive' => [
                        'slug' => 'directive',
                        'count' => isset($request->directive["$qid"]) ? max(0, (int) $request->directive["$qid"]) : 0,
                        'time' => isset($request->directive_time["$qid"]) ? max(0, (int) $request->directive_time["$qid"]) : 0,
                    ],
                    'Explanatory' => [
                        'slug' => 'explanatory',
                        'count' => isset($request->explanatory["$qid"]) ? max(0, (int) $request->explanatory["$qid"]) : 0,
                        'time' => isset($request->explanatory_time["$qid"]) ? max(0, (int) $request->explanatory_time["$qid"]) : 0,
                    ],
                    'Elaborative' => [
                        'slug' => 'elaborative',
                        'count' => isset($request->elaborative["$qid"]) ? max(0, (int) $request->elaborative["$qid"]) : 0,
                        'time' => isset($request->elaborative_time["$qid"]) ? max(0, (int) $request->elaborative_time["$qid"]) : 0,
                    ],
                    'Knowledge of Correct Response' => [
                        'slug' => 'knowledge',
                        'count' => isset($request->knowledge["$qid"]) ? max(0, (int) $request->knowledge["$qid"]) : 0,
                        'time' => isset($request->knowledge_time["$qid"]) ? max(0, (int) $request->knowledge_time["$qid"]) : 0,
                    ],
                ];

                foreach ($perQuestionFeedback as $feedbackType => $fbData) {
                    if ($fbData['count'] > 0 || $fbData['time'] > 0) {
                        $openCount = $fbData['count'] > 0 ? $fbData['count'] : 1;
                        TrackingFeedbackUsage::create([
                            'tracking_id' => $tracking->id,
                            'question_id' => $qid,
                            'feedback_type' => $feedbackType,
                            'open_count' => $openCount,
                            'time_spent_seconds' => $fbData['time'],
                        ]);

                        if ($unitId) {
                            $hasUnlinkedEvent = StudentInteractionEvent::where('user_id', $user_id)
                                ->where('exercise_id', $exercise->id)
                                ->where('question_id', $qid)
                                ->whereNull('tracking_id')
                                ->where('event_category', StudentInteractionEvent::CATEGORY_FEEDBACK)
                                ->where('event_type', $fbData['slug'])
                                ->exists();

                            if (! $hasUnlinkedEvent) {
                                StudentInteractionEvent::create([
                                    'user_id' => (int) $user_id,
                                    'unit_id' => (int) $unitId,
                                    'exercise_id' => (int) $exercise->id,
                                    'question_id' => (int) $qid,
                                    'tracking_id' => (int) $tracking->id,
                                    'attempt_number' => $intent_number,
                                    'event_category' => StudentInteractionEvent::CATEGORY_FEEDBACK,
                                    'event_type' => $fbData['slug'],
                                    'duration_seconds' => $fbData['time'],
                                    'metadata' => ['open_count' => $openCount, 'source' => 'form'],
                                    'occurred_at' => $tracking->created_at ?? Carbon::now(),
                                ]);
                            }
                        }
                    }
                }
            }

            // Feedback a nivel de ejercicio (ej. imagen de Knowledge en Dictation Cloze tras 3 intentos)
            $exKnowledgeCount = max(0, (int) $request->input('exercise_knowledge_count', 0));
            $exKnowledgeTime = max(0, (int) $request->input('exercise_knowledge_time', 0));
            if ($exKnowledgeCount > 0 || $exKnowledgeTime > 0) {
                $openCount = $exKnowledgeCount > 0 ? $exKnowledgeCount : 1;
                TrackingFeedbackUsage::create([
                    'tracking_id' => $tracking->id,
                    'question_id' => null,
                    'feedback_type' => 'Knowledge of Correct Response',
                    'open_count' => $openCount,
                    'time_spent_seconds' => $exKnowledgeTime,
                ]);
            }

            // Guardar help options en la nueva tabla
            $help_options = [
                'Transcript' => ['count' => $request->transcript_count ?? 0, 'time' => $request->transcript_total_time ?? 0],
                'Listening tips' => ['count' => $request->listening_tips_count ?? 0, 'time' => $request->listening_tips_total_time ?? 0],
                'Culture notes' => ['count' => $request->cultural_notes_count ?? 0, 'time' => $request->cultural_notes_total_time ?? 0],
                'Glossary' => ['count' => $request->glossary_count ?? 0, 'time' => $request->glossary_total_time ?? 0],
                'Translation' => ['count' => $request->translation_count ?? 0, 'time' => $request->translation_total_time ?? 0],
                'Dictionary' => ['count' => $request->dictionary_count ?? 0, 'time' => $request->dictionary_total_time ?? 0],
            ];

            foreach ($help_options as $help_type => $data) {
                if ($data['count'] > 0 || $data['time'] > 0) {
                    TrackingHelpUsage::create([
                        'tracking_id' => $tracking->id,
                        'help_type' => $help_type,
                        'open_count' => (int) $data['count'],
                        'time_spent_seconds' => (int) $data['time'],
                    ]);
                }
            }

            $createdTracking = $tracking;
            $this->linkPendingEventsAndRecordSubmit(
                $tracking,
                (int) $user_id,
                (int) $exercise->id,
                $unitId ? (int) $unitId : null,
                $intent_number,
                $submitAction,
                $finalResetCount,
                $unlinkedResetCount
            );
        }

        $message = '🎉 Submission completed successfully! 🎉';
        if ($exercise->feedbacks->where('feedback_type_id', 1)->first() != null) {
            $message = $exercise->feedbacks->where('feedback_type_id', 1)->first()->message;
        }

        $status = $this->exerciseStatus($exercise, $user_id);

        // Obtener número de intentos actual (después de guardar)
        $attempts_count = Tracking::where('exercise_id', $exercise->id)->where('user_id', $user_id)->count();

        // Calcular progreso actualizado de la unidad
        $unit = $exercise->section->unit;
        $total_exercises = 0;
        $completed_count = 0;

        foreach ($unit->sections as $section) {
            $section_exercises = $section->exercises->where('exercise_type_id', '!=', 5);
            $total_exercises += $section_exercises->count();

            foreach ($section_exercises as $ex) {
                $tracking_count = Tracking::where('exercise_id', $ex->id)->where('user_id', $user_id)->count();
                if ($tracking_count >= 1) {
                    $completed_count++;
                }
            }
        }

        $unit_progress = $total_exercises > 0 ? round(($completed_count / $total_exercises) * 100) : 0;

        return response()->json([
            'result' => 'success',
            'tracking_id' => $createdTracking?->id,
            'intent_number' => (int) ($createdTracking?->intent_number ?? $attempts_count),
            'submit_action' => $createdTracking?->submit_action ?? 'check',
            'feedback_message' => "$message",
            'status_message' => $status['message'],
            'navigation_url' => $status['url'],
            'navigation_type' => $status['type'],
            'attempts_count' => $attempts_count,
            'unit_progress' => $unit_progress,
            'completed_count' => $completed_count,
            'total_exercises' => $total_exercises,
        ]);
    }

    /**
     * Registra un lote asíncrono de eventos de interacción del estudiante
     * (clics de video, reset y feedback post-intento con duración en segundos).
     */
    public function storeInteractionsBatch(Request $request)
    {
        $user = Auth::user();
        $validated = $request->validate([
            'events' => ['required', 'array', 'max:200'],
            'events.*.unit_id' => ['required', 'integer'],
            'events.*.exercise_id' => ['nullable', 'integer'],
            'events.*.question_id' => ['nullable', 'integer'],
            'events.*.tracking_id' => ['nullable', 'integer'],
            'events.*.attempt_number' => ['nullable', 'integer', 'min:1'],
            'events.*.event_category' => ['required', 'string', 'max:30'],
            'events.*.event_type' => ['required', 'string', 'max:40'],
            'events.*.duration_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'events.*.open_count' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'events.*.video_time_from' => ['nullable', 'numeric', 'min:0'],
            'events.*.video_time_to' => ['nullable', 'numeric', 'min:0'],
            'events.*.metadata' => ['nullable', 'array'],
            'events.*.occurred_at' => ['nullable'],
        ]);

        $rawEvents = $validated['events'];

        $unitIds = collect($rawEvents)->pluck('unit_id')->filter()->unique()->all();
        $validUnits = array_flip(Unit::whereIn('id', $unitIds)->pluck('id')->map(fn ($v) => (int) $v)->all());

        $exerciseIds = collect($rawEvents)->pluck('exercise_id')->filter()->unique()->all();
        $validExercises = empty($exerciseIds)
            ? []
            : array_flip(Exercise::whereIn('id', $exerciseIds)->pluck('id')->map(fn ($v) => (int) $v)->all());

        $questionIds = collect($rawEvents)->pluck('question_id')->filter()->unique()->all();
        $validQuestions = empty($questionIds)
            ? []
            : array_flip(Question::whereIn('id', $questionIds)->pluck('id')->map(fn ($v) => (int) $v)->all());

        $trackingIds = collect($rawEvents)->pluck('tracking_id')->filter()->unique()->all();
        $validTrackings = empty($trackingIds)
            ? []
            : array_flip(
                Tracking::where('user_id', $user->id)
                    ->whereIn('id', $trackingIds)
                    ->pluck('id')
                    ->map(fn ($v) => (int) $v)
                    ->all()
            );

        $allowedTypesByCategory = [
            StudentInteractionEvent::CATEGORY_VIDEO => StudentInteractionEvent::VIDEO_TYPES,
            StudentInteractionEvent::CATEGORY_EXERCISE => StudentInteractionEvent::EXERCISE_TYPES,
            StudentInteractionEvent::CATEGORY_FEEDBACK => StudentInteractionEvent::FEEDBACK_TYPES,
        ];

        $stored = 0;

        foreach ($rawEvents as $item) {
            $unitId = (int) $item['unit_id'];
            if (! isset($validUnits[$unitId])) {
                continue;
            }

            $category = strtolower(trim((string) $item['event_category']));
            $type = strtolower(trim((string) $item['event_type']));

            if (! isset($allowedTypesByCategory[$category]) || ! in_array($type, $allowedTypesByCategory[$category], true)) {
                continue;
            }

            $exerciseId = isset($item['exercise_id']) && isset($validExercises[(int) $item['exercise_id']])
                ? (int) $item['exercise_id']
                : null;

            $questionId = isset($item['question_id']) && isset($validQuestions[(int) $item['question_id']])
                ? (int) $item['question_id']
                : null;

            $trackingId = isset($item['tracking_id']) && isset($validTrackings[(int) $item['tracking_id']])
                ? (int) $item['tracking_id']
                : null;

            $attemptNumber = max(1, (int) ($item['attempt_number'] ?? 1));
            $durationSeconds = isset($item['duration_seconds']) ? max(0, (int) $item['duration_seconds']) : null;
            $occurredAt = $this->parseEventTimestamp($item['occurred_at'] ?? null);

            StudentInteractionEvent::create([
                'user_id' => (int) $user->id,
                'unit_id' => $unitId,
                'exercise_id' => $exerciseId,
                'question_id' => $questionId,
                'tracking_id' => $trackingId,
                'attempt_number' => $attemptNumber,
                'event_category' => $category,
                'event_type' => $type,
                'duration_seconds' => $durationSeconds,
                'video_time_from' => isset($item['video_time_from']) ? round((float) $item['video_time_from'], 2) : null,
                'video_time_to' => isset($item['video_time_to']) ? round((float) $item['video_time_to'], 2) : null,
                'metadata' => $item['metadata'] ?? null,
                'occurred_at' => $occurredAt,
            ]);

            if ($category === StudentInteractionEvent::CATEGORY_FEEDBACK && $trackingId !== null) {
                $canonicalFeedbackType = StudentInteractionEvent::FEEDBACK_TYPE_LABELS[$type] ?? null;
                $openDelta = array_key_exists('open_count', $item) && $item['open_count'] !== null
                    ? max(0, (int) $item['open_count'])
                    : 1;
                $timeDelta = $durationSeconds ?? 0;

                if ($canonicalFeedbackType !== null && ($openDelta > 0 || $timeDelta > 0)) {
                    $usageQuery = TrackingFeedbackUsage::where('tracking_id', $trackingId)
                        ->where('feedback_type', $canonicalFeedbackType);

                    if ($questionId === null) {
                        $usageQuery->whereNull('question_id');
                    } else {
                        $usageQuery->where('question_id', $questionId);
                    }

                    $usage = $usageQuery->first();
                    if ($usage) {
                        $usage->open_count = (int) $usage->open_count + $openDelta;
                        $usage->time_spent_seconds = (int) $usage->time_spent_seconds + $timeDelta;
                        $usage->save();
                    } else {
                        TrackingFeedbackUsage::create([
                            'tracking_id' => $trackingId,
                            'question_id' => $questionId,
                            'feedback_type' => $canonicalFeedbackType,
                            'open_count' => $openDelta,
                            'time_spent_seconds' => $timeDelta,
                        ]);
                    }
                }
            }

            $stored++;
        }

        return response()->json([
            'result' => 'success',
            'stored' => $stored,
        ]);
    }

    private function resolveSubmitAction(Request $request, int $intentNumber): string
    {
        $raw = strtolower(trim((string) $request->input('submit_action', '')));
        if (in_array($raw, ['check', 'try_again'], true)) {
            return $raw;
        }

        return $intentNumber > 1 ? 'try_again' : 'check';
    }

    private function linkPendingEventsAndRecordSubmit(
        Tracking $tracking,
        int $userId,
        int $exerciseId,
        ?int $unitId,
        int $intentNumber,
        string $submitAction,
        int $finalResetCount,
        int $unlinkedResetCount
    ): void {
        if ($unitId === null) {
            return;
        }

        $submittedAt = $tracking->created_at ?? Carbon::now();

        // Si el formulario reportó resets que aún no habían llegado por batch asíncrono, completarlos.
        $missingResets = $finalResetCount - $unlinkedResetCount;
        for ($i = 0; $i < $missingResets; $i++) {
            StudentInteractionEvent::create([
                'user_id' => $userId,
                'unit_id' => $unitId,
                'exercise_id' => $exerciseId,
                'tracking_id' => (int) $tracking->id,
                'attempt_number' => $intentNumber,
                'event_category' => StudentInteractionEvent::CATEGORY_EXERCISE,
                'event_type' => 'reset',
                'metadata' => ['source' => 'form_backfill'],
                'occurred_at' => $submittedAt,
            ]);
        }

        // Vincular eventos previos de este ejercicio que aún no tenían tracking_id.
        StudentInteractionEvent::where('user_id', $userId)
            ->where('exercise_id', $exerciseId)
            ->whereNull('tracking_id')
            ->update([
                'tracking_id' => (int) $tracking->id,
                'attempt_number' => $intentNumber,
            ]);

        // Vincular eventos de video previos en la unidad asociados al ejercicio activo o sin ejercicio.
        StudentInteractionEvent::where('user_id', $userId)
            ->where('unit_id', $unitId)
            ->whereNull('tracking_id')
            ->where('event_category', StudentInteractionEvent::CATEGORY_VIDEO)
            ->where(function ($query) use ($exerciseId) {
                $query->whereNull('exercise_id')->orWhere('exercise_id', $exerciseId);
            })
            ->update([
                'tracking_id' => (int) $tracking->id,
                'attempt_number' => $intentNumber,
            ]);

        StudentInteractionEvent::create([
            'user_id' => $userId,
            'unit_id' => $unitId,
            'exercise_id' => $exerciseId,
            'tracking_id' => (int) $tracking->id,
            'attempt_number' => $intentNumber,
            'event_category' => StudentInteractionEvent::CATEGORY_EXERCISE,
            'event_type' => $submitAction,
            'occurred_at' => $submittedAt,
        ]);
    }

    private function parseEventTimestamp($rawTimestamp): Carbon
    {
        if ($rawTimestamp === null || $rawTimestamp === '') {
            return Carbon::now();
        }

        try {
            if (is_numeric($rawTimestamp)) {
                $num = (float) $rawTimestamp;

                return $num > 10_000_000_000
                    ? Carbon::createFromTimestampMs((int) $num)
                    : Carbon::createFromTimestamp((int) $num);
            }

            return Carbon::parse((string) $rawTimestamp);
        } catch (Throwable $e) {
            return Carbon::now();
        }
    }

    public function show(Request $request, $id)
    {
        $tracking = Tracking::with(['helpUsage', 'feedbackUsage', 'userResponses.question', 'interactionEvents'])->find($id);

        $sortedResponses = $tracking->userResponses
            ->sortBy(function (UserResponse $response) {
                $position = optional($response->question)->position;

                return [(int) ($position ?? 1_000_000), (int) $response->question_id];
            })
            ->values();
        $tracking->setRelation('userResponses', $sortedResponses);

        // Obtener parámetros de filtro de la query string para pasarlos a la vista
        $group_id = $request->query('group');
        $user_id = $request->query('student');
        
        return view('tracking.show', compact('tracking', 'group_id', 'user_id'));
    }

    public function exportData(Request $request)
    {
        set_time_limit(300);

        $groupId = $request->group;
        $userId = $request->student;
        $currentDate = Carbon::now()->format('d-m-Y H:i');
        
        // Si se seleccionó un estudiante específico, exportar solo ese estudiante
        if ($userId && $userId != "") {
            $user = User::findOrFail($userId);
            $fileName = "{$user->name} - {$currentDate}.xlsx";
            return $this->withDownloadToken($request, (new ExportTracking($userId, 'student'))->download($fileName));
        }
        
        // Si se seleccionó un grupo (sin estudiante específico), exportar todo el grupo
        if ($groupId && $groupId != "") {
            $group = Group::findOrFail($groupId);
            $users = User::where('group_id', $groupId)->where('role', 'student')->get();
            
            if ($users->isEmpty()) {
                return redirect()->route('tracking.index')
                    ->with('error', 'El grupo seleccionado no tiene estudiantes.');
            }
            
            $userIds = $users->pluck('id')->toArray();
            $fileName = "{$group->name} - {$currentDate}.xlsx";
            return $this->withDownloadToken($request, (new ExportTracking($userIds, 'group'))->download($fileName));
        }
        
        // Si no se seleccionó ni grupo ni estudiante, retornar error
        return redirect()->route('tracking.index')
            ->with('error', 'Por favor seleccione un grupo o un estudiante para exportar.');
    }

    /**
     * Exporta la línea de tiempo de interacciones (Checking understanding y
     * Dictation cloze) de todos los estudiantes de un grupo.
     */
    public function exportTimeline(Request $request)
    {
        set_time_limit(300);

        $groupId = $request->group;

        if (! $groupId) {
            return redirect()->route('tracking.index')
                ->with('error', 'Por favor seleccione un grupo para exportar las interacciones.');
        }

        $group = Group::findOrFail($groupId);
        $userIds = User::where('group_id', $group->id)->where('role', 'student')->pluck('id')->toArray();

        if (empty($userIds)) {
            return redirect()->route('tracking.index')
                ->with('error', 'El grupo seleccionado no tiene estudiantes.');
        }

        $currentDate = Carbon::now()->format('d-m-Y H:i');
        $fileName = "{$group->name} - Interacciones - {$currentDate}.xlsx";

        return $this->withDownloadToken($request, (new InteractionTimelineExport($userIds))->download($fileName));
    }

    /**
     * Devuelve el token que mandó el formulario en una cookie legible desde JS:
     * así la pantalla de carga sabe cuándo empezó la descarga y puede cerrarse.
     */
    private function withDownloadToken(Request $request, $response)
    {
        $token = (string) $request->input('download_token', '');

        if (preg_match('/^[A-Za-z0-9]{1,64}$/', $token)) {
            $response->headers->setCookie(cookie('export_download_token', $token, 5, '/', null, null, false));
        }

        return $response;
    }

    private function sectionStatus($exercise, $user_id) {
        $section = $exercise->section;
        $exercises = $section->exercises->where('exercise_type_id', '!=', 5);
        $section_completed = false;
        $completed_exercises = array();

        foreach($exercises as $exercise) {
            $tracking_count = Tracking::where('user_id', $user_id)->where('exercise_id', $exercise->id)->count();
            if($tracking_count >= 1) array_push($completed_exercises, $exercise->id);
        }
        if(count($exercises) == count($completed_exercises))
            return true;
        else {
            return false;
        }
    }

    private function unitStatus($exercise, $user_id) {
        $unit = $exercise->section->unit;
        $section_completed = false;
        $sections_completed = array();

        foreach($unit->sections as $section) {
            $exercises = $section->exercises->where('exercise_type_id', '!=', 5);

            $completed_exercises = array();
            foreach($exercises as $exercise) {
                $tracking_count = Tracking::where('exercise_id', $exercise->id)->where('user_id', $user_id)->count();
                if($tracking_count >= 1) array_push($completed_exercises, $exercise->id);
            }

            if (count($completed_exercises) == count($exercises)) array_push($sections_completed, $section->id);
        }

        if(count($unit->sections) == count($sections_completed))
            return true;
        else {
            return false;
        }
    }

    private function getNextExercise($exercise, $user_id) {
        // Buscar siguiente ejercicio sin completar después del ejercicio actual, ordenado por posición
        
        $section = $exercise->section;
        // Ordenar ejercicios por posición y filtrar tipo Voice Recognition
        $exercises = $section->exercises->where('exercise_type_id', '!=', 5)->sortBy('position');
        $next_exercise = null;
        $found_current = false;

        foreach($exercises as $ex) {
            // Primero encontrar el ejercicio actual
            if ($ex->id == $exercise->id) {
                $found_current = true;
                continue; // Continuar al siguiente después del actual
            }

            // Si el ejercicio actual no está en la lista filtrada (p.ej. voice_recognition),
            // usar la posición para determinar cuáles vienen después
            if (!$found_current && $ex->position > $exercise->position) {
                $found_current = true;
            }
            
            // Si ya encontramos el ejercicio actual, buscar el siguiente sin completar
            if ($found_current) {
                $exercise_tracking_count = Tracking::where('exercise_id', $ex->id)->where('user_id', $user_id)->count();
                if($exercise_tracking_count == 0) {
                    $next_exercise = $ex;
                    break;
                }
            }
        }

        // Si no hay siguiente ejercicio en la sección actual, retornar null
        if ($next_exercise == null) {
            return null;
        }

        $url = $next_exercise->exerciseType->underscore_name . $next_exercise->id;
        return $url;
    }

    private function getNextSection($exercise, $user_id) {
        // Buscar siguiente sección con ejercicios sin completar, ordenada por posición
        
        $current_section = $exercise->section;
        $unit = $current_section->unit;
        // Ordenar secciones por posición
        $sections = $unit->sections->sortBy('position');
        $next_section = null;
        $found_current_section = false;

        foreach($sections as $section) {
            // Primero encontrar la sección actual
            if ($section->id == $current_section->id) {
                $found_current_section = true;
                continue; // Continuar a la siguiente sección
            }
            
            // Si ya encontramos la sección actual, buscar la siguiente con ejercicios sin completar
            if ($found_current_section) {
                $exercises = $section->exercises->where('exercise_type_id', '!=', 5)->sortBy('position');
                $has_incomplete = false;
                
                foreach($exercises as $ex) {
                    $exercise_tracking_count = Tracking::where('exercise_id', $ex->id)->where('user_id', $user_id)->count();
                    if($exercise_tracking_count == 0) {
                        $has_incomplete = true;
                        break;
                    }
                }
                
                if ($has_incomplete) {
                    $next_section = $section;
                    break;
                }
            }
        }

        if($next_section != null) {
            $url = $next_section->underscore_name;
        } else {
            $url = null;
        }

        return $url;
    }

    private function getNextUnit($exercise, $user_id) {
        $user = User::find($user_id);
        $group = ($user && $user->group_id) ? Group::find($user->group_id) : null;
        if (! $group) {
            return "";
        }

        $units = $group->units;
        $completed_sections = [];
        $next_unit = null;

        foreach ($units as $unit) {
            foreach ($unit->sections as $section) {
                $exercises = $section->exercises->where('exercise_type_id', '!=', 5);
                $completed_exercises = [];
                foreach ($exercises as $exercise) {
                    $exercise_tracking_count = Tracking::where('exercise_id', $exercise->id)->where('user_id', $user_id)->count();
                    if ($exercise_tracking_count >= 1) {
                        array_push($completed_exercises, $exercise->id);
                    }
                }
                if (count($exercises) == count($completed_exercises)) {
                    array_push($completed_sections, $section->id);
                }
            }
            if (count($unit->sections) == count($completed_sections)) {
                $u = $unit->position !== null
                    ? Unit::where('position', $unit->position + 1)->first()
                    : null;
                if ($u !== null) {
                    $next_unit = route('student.show', "$u->id");
                }
                break;
            }
        }

        return $next_unit !== null ? $next_unit : "";
    }

    private function exerciseStatus($exercise, $user_id) {
        // Primero verificar si hay siguiente ejercicio en la sección actual
        $next_exercise_url = $this->getNextExercise($exercise, $user_id);
        
        if ($next_exercise_url != null) {
            return ["message" => "You completed this exercise, now you can continue with the next one", "url" => "$next_exercise_url", 'type' => 'exercise'];
        }
        
        // Si no hay siguiente ejercicio, verificar si hay siguiente sección
        $next_section_url = $this->getNextSection($exercise, $user_id);
        
        if ($next_section_url != null) {
            return ["message" => "You completed this stage, now you can continue with the next one", "url" => "$next_section_url", 'type' => 'section'];
        }
        
        // Si no hay siguiente sección, verificar si hay siguiente unidad
        $unit_completed = $this->unitStatus($exercise, $user_id);
        
        if ($unit_completed) {
            $next_unit_url = $this->getNextUnit($exercise, $user_id);
            if ($next_unit_url != null && $next_unit_url != "") {
                return ["message" => "You completed this unit, now you can move to the next unit", "url" => "$next_unit_url", 'type' => 'unit'];
            }
        }
        
        // Si no hay nada más, retornar mensaje indicando que está completo
        return ["message" => "You have completed all exercises", "url" => "", 'type' => 'exercise'];
    }
}