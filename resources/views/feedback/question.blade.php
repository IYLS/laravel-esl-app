@php
    $feedbacks = $feedbacks ?? collect();
    $exerciseId = isset($e) && isset($e->id) ? (int) $e->id : (int) ($question->exercise_id ?? 0);
@endphp
<div class="m-1 ps-1 pe-1 border rounded question-feedback" id="question-feedback-container-{{ $question->id }}" data-exercise-id="{{ $exerciseId }}" data-question-id="{{ $question->id }}" hidden>
    <div class="row">
        <p class="p-3 text-success" id="question-{{ $question->id }}-feedback-correct" hidden>✅</p>
        <p class="p-3 text-danger" id="question-{{ $question->id }}-feedback-wrong" hidden>❌</p>
        <p class="p-3 text-warning" id="question-{{ $question->id }}-feedback-not-sure" hidden>🤔</p>
    </div>

    @php
        $directive = $feedbacks->where('feedback_type_id', 6)->first() != null;
        $elaborative = $feedbacks->where('feedback_type_id', 3)->first() != null;
        $explanatory = $feedbacks->where('feedback_type_id', 5)->first() != null;
        $knowledge = $feedbacks->where('feedback_type_id', 7)->first() != null;
    @endphp

    @if($feedbacks->isNotEmpty())
        <ul class="nav nav-tabs question-feedback-tabs" id="questionFeedbackTabs-{{ $question->id }}" role="tablist">

            @if($directive)
                {{-- Directive --}}
                <li class="nav-item" role="presentation">
                    <button
                        type="button"
                        class="nav-link feedback-tab-btn"
                        id="directive-{{ $question->id }}-tab"
                        data-feedback-target="#directive-{{ $question->id }}"
                        data-exercise-id="{{ $exerciseId }}"
                        data-question-id="{{ $question->id }}"
                        data-feedback-type="directive"
                        aria-controls="directive-{{ $question->id }}"
                        aria-selected="false"
                        role="tab"
                        title="Directive feedback"
                        onclick="onFeedbackButtonPressed({{ json_encode($question->id) }}, 'directive', {{ json_encode($exerciseId) }}, this);"
                    >
                        🧭
                    </button>
                </li>
            @endif

            @if($elaborative)
                {{-- Elaborative --}}
                <li class="nav-item" role="presentation">
                    <button
                        type="button"
                        class="nav-link feedback-tab-btn"
                        id="elaborative-{{ $question->id }}-tab"
                        data-feedback-target="#elaborative-{{ $question->id }}"
                        data-exercise-id="{{ $exerciseId }}"
                        data-question-id="{{ $question->id }}"
                        data-feedback-type="elaborative"
                        aria-controls="elaborative-{{ $question->id }}"
                        aria-selected="false"
                        role="tab"
                        title="Elaborative feedback"
                        onclick="onFeedbackButtonPressed({{ json_encode($question->id) }}, 'elaborative', {{ json_encode($exerciseId) }}, this);"
                    >
                        🔈
                    </button>
                </li>
            @endif

            @if($explanatory)
                {{-- Explanatory --}}
                <li class="nav-item show-on-incorrect-{{ $question->id }}" role="presentation">
                    <button
                        type="button"
                        class="nav-link feedback-tab-btn"
                        id="explanatory-{{ $question->id }}-tab"
                        data-feedback-target="#explanatory-{{ $question->id }}"
                        data-exercise-id="{{ $exerciseId }}"
                        data-question-id="{{ $question->id }}"
                        data-feedback-type="explanatory"
                        aria-controls="explanatory-{{ $question->id }}"
                        aria-selected="false"
                        role="tab"
                        title="Explanatory feedback"
                        onclick="onFeedbackButtonPressed({{ json_encode($question->id) }}, 'explanatory', {{ json_encode($exerciseId) }}, this);"
                    >
                        ❓
                    </button>
                </li>
            @endif

            @if($knowledge)
                {{-- Knowledge of correct response --}}
                <li class="nav-item" role="presentation">
                    <button
                        type="button"
                        class="nav-link feedback-tab-btn"
                        id="knowledge-of-correct-response-{{ $question->id }}-tab"
                        data-feedback-target="#knowledge-of-correct-response-{{ $question->id }}"
                        data-exercise-id="{{ $exerciseId }}"
                        data-question-id="{{ $question->id }}"
                        data-feedback-type="knowledge"
                        aria-controls="knowledge-of-correct-response-{{ $question->id }}"
                        aria-selected="false"
                        role="tab"
                        title="Knowledge of correct response"
                        onclick="onFeedbackButtonPressed({{ json_encode($question->id) }}, 'knowledge', {{ json_encode($exerciseId) }}, this);"
                    >
                        ✅
                    </button>
                </li>
            @endif

        </ul>

        <div class="tab-content" id="questionFeedbackTabsContent-{{ $question->id }}">
            <div class="tab-pane p-3 fade" id="directive-{{ $question->id }}" role="tabpanel" aria-labelledby="directive-{{ $question->id }}-tab">
                {{-- Directive --}}
                @if($feedbacks->where('feedback_type_id', 6)->first() != null)
                    <p class="text-secondary mb-1 mt-1"><small>Directive feedback</small></p>
                    <p class="show-on-incorrect-{{ $question->id }}">{{ $feedbacks->where('feedback_type_id', 6)->first()->message }}</p>
                @endif
            </div>

            <div class="tab-pane p-3 fade" id="explanatory-{{ $question->id }}" role="tabpanel" aria-labelledby="explanatory-{{ $question->id }}-tab">
                {{-- Explanatory --}}
                @if($feedbacks->where('feedback_type_id', 5)->first() != null)
                    <p class="text-secondary mb-1 mt-1"><small>Explanatory feedback</small></p>

                    @php
                        $fb = $feedbacks->where('feedback_type_id', 5);
                        $index = 0;
                    @endphp

                    @foreach($question->alternatives as $alt)
                        @if(!$alt->correct_alt and isset($fb[$index]))
                            <p class="show-on-incorrect-{{ $question->id }}" id="{{ $alt->title }}-explanatory">{{ $fb[$index]->message }}</p>
                            @php $index = $index + 1; @endphp
                        @endif
                    @endforeach
                @endif
            </div>

            <div class="tab-pane p-3 fade" id="knowledge-of-correct-response-{{ $question->id }}" role="tabpanel" aria-labelledby="knowledge-of-correct-response-{{ $question->id }}-tab">
                {{-- Knowledge of correct response --}}
                @if($feedbacks->where('feedback_type_id', 7)->first() != null)
                    <div class="mt-2">
                        <p class="text-secondary mb-1 mt-1"><small>Knowledge of correct response feedback</small></p>
                        <p class="show-on-incorrect-{{ $question->id }}">{{ $feedbacks->where('feedback_type_id', 7)->first()->message }}</p>
                    </div>
                @endif
            </div>

            <div class="tab-pane p-3 fade" id="elaborative-{{ $question->id }}" role="tabpanel" aria-labelledby="elaborative-{{ $question->id }}-tab">
                {{-- Elaborative --}}
                @if($feedbacks->where('feedback_type_id', 3)->first() != null)
                    <div class="mt-2">
                        <p class="text-secondary mb-1 mt-1"><small>Elaborative feedback</small></p>
                        <audio id="elaborative-feedback-{{ $question->id }}" data-exercise-id="{{ $exerciseId }}" data-question-id="{{ $question->id }}" controls class="show-on-incorrect-{{ $question->id }}">
                            <source src="{{ asset('storage/files/'.$feedbacks->where('feedback_type_id', 3)->first()->audio_name) }}" type="audio/mpeg">
                        </audio>
                    </div>
                @endif
            </div>
        </div>

    @endif
</div>

{{-- Feedback interactions (conteo y segundos acumulados) --}}
<input type="text" value="0" class="feedback_interactions_count_{{ $exerciseId }}" id="directive_count_{{ $question->id }}" name="directive[{{ $question->id }}]" hidden>
<input type="text" value="0" class="feedback_interactions_count_{{ $exerciseId }}" id="elaborative_count_{{ $question->id }}" name="elaborative[{{ $question->id }}]" hidden>
<input type="text" value="0" class="feedback_interactions_count_{{ $exerciseId }}" id="explanatory_count_{{ $question->id }}" name="explanatory[{{ $question->id }}]" hidden>
<input type="text" value="0" class="feedback_interactions_count_{{ $exerciseId }}" id="knowledge_count_{{ $question->id }}" name="knowledge[{{ $question->id }}]" hidden>

<input type="text" value="0" class="feedback_interactions_time_{{ $exerciseId }}" id="directive_time_{{ $question->id }}" name="directive_time[{{ $question->id }}]" hidden>
<input type="text" value="0" class="feedback_interactions_time_{{ $exerciseId }}" id="elaborative_time_{{ $question->id }}" name="elaborative_time[{{ $question->id }}]" hidden>
<input type="text" value="0" class="feedback_interactions_time_{{ $exerciseId }}" id="explanatory_time_{{ $question->id }}" name="explanatory_time[{{ $question->id }}]" hidden>
<input type="text" value="0" class="feedback_interactions_time_{{ $exerciseId }}" id="knowledge_time_{{ $question->id }}" name="knowledge_time[{{ $question->id }}]" hidden>

@once
<script>
    if (typeof window.onFeedbackButtonPressed !== 'function') {
        window.onFeedbackButtonPressed = function(question_id, type) {
            var item = document.getElementById(type + '_count_' + question_id);
            if (item) {
                var newVal = (parseInt(item.value, 10) || 0) + 1;
                item.value = String(newVal);
                item.setAttribute('value', String(newVal));
            }
        };
    }
</script>
@endonce
