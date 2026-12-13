<div class="row">
    @include('feedback.exercise')
</div>

@php
    $url = route('tracking.store', [$e->id, $user->id]);
    $useMorphingSubmit = isset($subtype) && $subtype != '99' && $subtype != '991';
    $priorAttemptsCount = isset($attempts_by_exercise[$e->id]['count'])
        ? (int) $attempts_by_exercise[$e->id]['count']
        : 0;
    $initialSubmitLabel = ($useMorphingSubmit && $priorAttemptsCount > 0) ? 'Try again' : 'Check';
@endphp

<div class="d-flex">
    <div class="m-1">
        @if(isset($type) && $type == 'voice_recognition')
            <button type="button" class="btn btn-primary btn-sm" id="exercise-{{ $e->id }}-check-btn"
                @if($useMorphingSubmit) data-can-morph="1" @endif
                data-prior-attempts="{{ $priorAttemptsCount }}"
                onclick="exerciseSubmitClick(this, {{ json_encode($e) }}, {{ json_encode($e->questions) }}, {{ json_encode('voice_recognition') }}, {{ json_encode($e->id) }}, {{ json_encode($user->id) }}, {{ json_encode($url) }});"
            >{{ $initialSubmitLabel }}</button>
        @else
            <button type="button" class="btn btn-primary btn-sm" id="exercise-{{ $e->id }}-check-btn"
                @if($useMorphingSubmit) data-can-morph="1" @endif
                data-prior-attempts="{{ $priorAttemptsCount }}"
                onclick="exerciseSubmitClick(this, {{ json_encode($e) }}, {{ json_encode($e->questions) }}, {{ json_encode($e->exerciseType->underscore_name) }}, {{ json_encode($e->id) }}, {{ json_encode($user->id) }}, {{ json_encode($url) }});"
            >{{ $initialSubmitLabel }}</button>
        @endif
    </div>

    @if(!isset($type) || $type != 'voice_recognition')
    <div class="m-1">
        <button
            id="reset-button-{{ $e->id }}"
            class="btn btn-info btn-sm"
            onclick="resetExercise({{ json_encode($e->id) }}, {{ json_encode($e->questions) }}, {{ json_encode($e->exerciseType->underscore_name) }});"
            type="button"
        >
            Reset
        </button>
    </div>
    @endif
</div>
