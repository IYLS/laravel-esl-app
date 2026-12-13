<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\Unit;
use App\Models\Section;
use App\Models\Tracking;
use App\Models\User;

class StudentController extends Controller
{
    public function __construct()
    {
        $this->middleware('student');
    }

    public function show($unit_id)
    {
        $unit = Unit::find($unit_id);
        
        if (!$unit) {
            return redirect()->route('student.level_selection')
                ->with('error', 'La unidad solicitada no existe.');
        }
        
        $keywords = $unit->keywords;
        $user = Auth::user();

        // Verificar si hay ejercicios válidos en alguna sección (incluye Voice Recognition)
        $has_exercises = false;
        $first_exercise_id = 0;
        
        foreach($unit->sections as $section) {
            if ($section->exercises->count() > 0) {
                $has_exercises = true;
                if ($first_exercise_id == 0) {
                    $first_exercise_id = $section->exercises->sortBy('position')->first()->id;
                }
            }
        }

        $completed_exercises = Tracking::where('user_id', $user->id)->get()->map(function ($tracking) {
            return $tracking->exercise_id;
        })->toArray();

        $unitExerciseIds = $unit->sections
            ->flatMap(fn ($section) => $section->exercises->pluck('id'))
            ->values()
            ->all();

        $attempts_by_exercise = [];
        if (! empty($unitExerciseIds)) {
            $unitTrackings = Tracking::select(['id', 'exercise_id'])
                ->where('user_id', $user->id)
                ->whereIn('exercise_id', $unitExerciseIds)
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();

            foreach ($unitTrackings as $unitTracking) {
                $eid = (int) $unitTracking->exercise_id;
                if (! isset($attempts_by_exercise[$eid])) {
                    $attempts_by_exercise[$eid] = [
                        'count' => 0,
                        'last_tracking_id' => null,
                    ];
                }
                $attempts_by_exercise[$eid]['count']++;
                $attempts_by_exercise[$eid]['last_tracking_id'] = (int) $unitTracking->id;
            }
        }

        // Calcular progreso de la unidad (ejercicios completados / total de ejercicios, excluyendo tipo 5)
        $total_exercises = 0;
        $completed_count = 0;
        
        foreach($unit->sections as $section) {
            $section_exercises = $section->exercises->where('exercise_type_id', '!=', 5);
            $total_exercises += $section_exercises->count();
            
            foreach($section_exercises as $exercise) {
                if (in_array($exercise->id, $completed_exercises)) {
                    $completed_count++;
                }
            }
        }
        
        $unit_progress = $total_exercises > 0 ? round(($completed_count / $total_exercises) * 100) : 0;

        $help_options = array();
        if ($unit->cultural_notes_enabled) array_push($help_options, $unit->cultural_notes);
        if ($unit->listening_tips_enabled) array_push($help_options, $unit->listening_tips);
        if ($unit->transcript_enabled) array_push($help_options, $unit->transcript);
        if ($unit->glossary_enabled) array_push($help_options, $unit->glossary);
        if ($unit->translation_enabled) array_push($help_options, $unit->translation);
        if ($unit->dictionary_enabled) array_push($help_options, $unit->dictionary);

        return view('student.show', compact(['unit', 'keywords', 'help_options', 'user', 'completed_exercises', 'attempts_by_exercise', 'first_exercise_id', 'unit_progress', 'completed_count', 'total_exercises', 'has_exercises']));
    }

    public function groupProgress($unit_id)
    {
        $unit = Unit::find($unit_id);
        $user = Auth::user();

        if (!$unit || !$user->group_id) {
            return response()->json(['progress' => 0]);
        }

        $exerciseIds = collect();
        foreach ($unit->sections as $section) {
            $exerciseIds = $exerciseIds->merge(
                $section->exercises->where('exercise_type_id', '!=', 5)->pluck('id')
            );
        }
        $totalExercises = $exerciseIds->count();

        if ($totalExercises === 0) {
            return response()->json(['progress' => 0]);
        }

        $groupUserIds = User::where('group_id', $user->group_id)->pluck('id');
        $studentCount  = $groupUserIds->count();

        if ($studentCount === 0) {
            return response()->json(['progress' => 0]);
        }

        $completedPerUser = Tracking::whereIn('user_id', $groupUserIds)
            ->whereIn('exercise_id', $exerciseIds)
            ->selectRaw('user_id, COUNT(DISTINCT exercise_id) as completed')
            ->groupBy('user_id')
            ->pluck('completed', 'user_id');

        $totalProgress = 0;
        foreach ($groupUserIds as $uid) {
            $totalProgress += (($completedPerUser[$uid] ?? 0) / $totalExercises) * 100;
        }

        return response()->json([
            'progress' => round($totalProgress / $studentCount),
        ]);
    }

    public function select(Request $request)
    {
        if ($request->unit != null)
        {
            $unit_id = $request->unit;
            return redirect()->route('student.show', $unit_id);
        } 
        else 
        {
            return view('student.level_selection');
        }
    }

    public function welcome()
    {
        $user = Auth::user();
        return view('student.welcome', compact(['user']));
    }

    public function level_selection() 
    {
        $user = Auth::user();
        
        if(isset($user->group->units) and $user->group->units != null)
        {
            $units = $user->group->units->sortBy('position');
            return view('student.level_selection', compact(['user', 'units']));
        }
        else
        {
            return view('student.level_selection', compact(['user']));
        }
    }

}
