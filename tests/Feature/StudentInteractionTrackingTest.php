<?php

namespace Tests\Feature;

use App\Models\Exercise;
use App\Models\ExerciseType;
use App\Models\Group;
use App\Models\Question;
use App\Models\Section;
use App\Models\StudentInteractionEvent;
use App\Models\Tracking;
use App\Models\TrackingFeedbackUsage;
use App\Models\Unit;
use App\Models\User;
use Tests\Concerns\BuildsTrackingSchema;
use Tests\TestCase;

class StudentInteractionTrackingTest extends TestCase
{
    use BuildsTrackingSchema;

    private Group $group;
    private User $student;
    private User $otherStudent;
    private User $teacher;
    private Unit $unit;
    private Section $section;
    private Exercise $exercise;
    private Question $q1;
    private Question $q2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useInMemorySqlite();
        $this->buildTrackingSchema();
        $this->seedFixtures();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_records_all_five_video_actions_and_links_them_to_subsequent_attempt(): void
    {
        $response = $this->actingAs($this->student)->postJson(route('student.interactions.batch'), [
            'events' => [
                [
                    'unit_id' => $this->unit->id,
                    'exercise_id' => $this->exercise->id,
                    'attempt_number' => 1,
                    'event_category' => 'video',
                    'event_type' => 'play',
                    'video_time_from' => 0,
                    'video_time_to' => 0,
                    'occurred_at' => '2026-12-13T13:00:01Z',
                ],
                [
                    'unit_id' => $this->unit->id,
                    'exercise_id' => $this->exercise->id,
                    'attempt_number' => 1,
                    'event_category' => 'video',
                    'event_type' => 'pause',
                    'video_time_from' => 25.4,
                    'occurred_at' => '2026-12-13T13:00:26Z',
                ],
                [
                    'unit_id' => $this->unit->id,
                    'exercise_id' => $this->exercise->id,
                    'attempt_number' => 1,
                    'event_category' => 'video',
                    'event_type' => 'rewind',
                    'video_time_from' => 25.4,
                    'video_time_to' => 15.4,
                    'occurred_at' => '2026-12-13T13:00:28Z',
                ],
                [
                    'unit_id' => $this->unit->id,
                    'exercise_id' => $this->exercise->id,
                    'attempt_number' => 1,
                    'event_category' => 'video',
                    'event_type' => 'forward',
                    'video_time_from' => 15.4,
                    'video_time_to' => 35.4,
                    'occurred_at' => '2026-12-13T13:00:30Z',
                ],
                [
                    'unit_id' => $this->unit->id,
                    'exercise_id' => $this->exercise->id,
                    'attempt_number' => 1,
                    'event_category' => 'video',
                    'event_type' => 'stop',
                    'video_time_from' => 35.4,
                    'video_time_to' => 0,
                    'occurred_at' => '2026-12-13T13:00:35Z',
                ],
            ],
        ]);

        $response->assertOk()->assertJson(['result' => 'success', 'stored' => 5]);

        $submit = $this->actingAs($this->student)->postJson(
            route('tracking.store', [$this->exercise->id, $this->student->id]),
            [
                'time' => '01:15',
                'correct' => 1,
                'wrong' => 1,
                'submit_action' => 'check',
                'responses' => [
                    $this->q1->id => 'True',
                    $this->q2->id => 'True',
                ],
            ]
        );

        $submit->assertOk()->assertJson([
            'result' => 'success',
            'intent_number' => 1,
            'submit_action' => 'check',
        ]);

        $trackingId = $submit->json('tracking_id');
        $this->assertNotNull($trackingId);

        $tracking = Tracking::findOrFail($trackingId);
        $this->assertSame((int) $this->unit->id, (int) $tracking->unit_id);
        $this->assertSame('check', $tracking->submit_action);

        $videoTypes = StudentInteractionEvent::where('tracking_id', $trackingId)
            ->where('event_category', 'video')
            ->orderBy('occurred_at')
            ->pluck('event_type')
            ->all();

        $this->assertSame(['play', 'pause', 'rewind', 'forward', 'stop'], $videoTypes);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_tracks_reset_try_again_and_post_attempt_feedback_duration_without_data_loss(): void
    {
        // Intento 1 (Check)
        $first = $this->actingAs($this->student)->postJson(
            route('tracking.store', [$this->exercise->id, $this->student->id]),
            [
                'time' => '00:50',
                'correct' => 0,
                'wrong' => 2,
                'responses' => [
                    $this->q1->id => 'False',
                    $this->q2->id => 'True',
                ],
            ]
        );
        $firstId = $first->json('tracking_id');

        // Estudiante revisa feedback tras Intento 1 (14s en Directive Q1 y 22s en Elaborative Q2) y luego hace Reset x2
        $this->actingAs($this->student)->postJson(route('student.interactions.batch'), [
            'events' => [
                [
                    'unit_id' => $this->unit->id,
                    'exercise_id' => $this->exercise->id,
                    'question_id' => $this->q1->id,
                    'tracking_id' => $firstId,
                    'attempt_number' => 1,
                    'event_category' => 'feedback',
                    'event_type' => 'directive',
                    'open_count' => 1,
                    'duration_seconds' => 14,
                ],
                [
                    'unit_id' => $this->unit->id,
                    'exercise_id' => $this->exercise->id,
                    'question_id' => $this->q2->id,
                    'tracking_id' => $firstId,
                    'attempt_number' => 1,
                    'event_category' => 'feedback',
                    'event_type' => 'elaborative',
                    'open_count' => 2,
                    'duration_seconds' => 22,
                ],
                [
                    'unit_id' => $this->unit->id,
                    'exercise_id' => $this->exercise->id,
                    'attempt_number' => 2,
                    'event_category' => 'exercise',
                    'event_type' => 'reset',
                ],
                [
                    'unit_id' => $this->unit->id,
                    'exercise_id' => $this->exercise->id,
                    'attempt_number' => 2,
                    'event_category' => 'exercise',
                    'event_type' => 'reset',
                ],
            ],
        ])->assertOk();

        // Verificar que el feedback del Intento 1 quedó persistido con su duración exacta aunque hizo Reset después
        $directiveUsage = TrackingFeedbackUsage::where('tracking_id', $firstId)
            ->where('question_id', $this->q1->id)
            ->where('feedback_type', 'Directive')
            ->firstOrFail();
        $this->assertSame(1, (int) $directiveUsage->open_count);
        $this->assertSame(14, (int) $directiveUsage->time_spent_seconds);

        $elaborativeUsage = TrackingFeedbackUsage::where('tracking_id', $firstId)
            ->where('question_id', $this->q2->id)
            ->where('feedback_type', 'Elaborative')
            ->firstOrFail();
        $this->assertSame(2, (int) $elaborativeUsage->open_count);
        $this->assertSame(22, (int) $elaborativeUsage->time_spent_seconds);

        // Intento 2 (Try again)
        $second = $this->actingAs($this->student)->postJson(
            route('tracking.store', [$this->exercise->id, $this->student->id]),
            [
                'time' => '00:35',
                'correct' => 2,
                'wrong' => 0,
                'submit_action' => 'try_again',
                'reset_count' => 2,
                'responses' => [
                    $this->q1->id => 'True',
                    $this->q2->id => 'False',
                ],
            ]
        );

        $second->assertOk()->assertJson([
            'intent_number' => 2,
            'submit_action' => 'try_again',
        ]);

        $secondId = $second->json('tracking_id');
        $secondTracking = Tracking::findOrFail($secondId);
        $this->assertSame('try_again', $secondTracking->submit_action);
        $this->assertSame(2, (int) $secondTracking->reset_count);

        // Los 2 resets previos quedaron vinculados al Intento 2 sin duplicarse
        $linkedResets = StudentInteractionEvent::where('tracking_id', $secondId)
            ->where('event_category', 'exercise')
            ->where('event_type', 'reset')
            ->count();
        $this->assertSame(2, $linkedResets);

        $tryAgainEvent = StudentInteractionEvent::where('tracking_id', $secondId)
            ->where('event_category', 'exercise')
            ->where('event_type', 'try_again')
            ->count();
        $this->assertSame(1, $tryAgainEvent);

        // Feedback abierto después del último intento (sin envío posterior) también queda guardado
        $this->actingAs($this->student)->postJson(route('student.interactions.batch'), [
            'events' => [
                [
                    'unit_id' => $this->unit->id,
                    'exercise_id' => $this->exercise->id,
                    'question_id' => $this->q2->id,
                    'tracking_id' => $secondId,
                    'attempt_number' => 2,
                    'event_category' => 'feedback',
                    'event_type' => 'knowledge',
                    'open_count' => 1,
                    'duration_seconds' => 9,
                ],
            ],
        ])->assertOk();

        $lastFeedback = TrackingFeedbackUsage::where('tracking_id', $secondId)
            ->where('question_id', $this->q2->id)
            ->where('feedback_type', 'Knowledge of Correct Response')
            ->firstOrFail();
        $this->assertSame(1, (int) $lastFeedback->open_count);
        $this->assertSame(9, (int) $lastFeedback->time_spent_seconds);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_prevents_cross_student_tracking_manipulation_and_blocks_non_students(): void
    {
        $otherAttempt = new Tracking([
            'intent_number' => '1',
            'time_spent_in_seconds' => 30,
            'correct_answers' => '1',
            'wrong_answers' => '1',
            'exercise_id' => $this->exercise->id,
            'unit_id' => $this->unit->id,
            'user_id' => $this->otherStudent->id,
        ]);
        $otherAttempt->save();

        // Un estudiante no puede inyectar feedback sobre el tracking_id de otro estudiante
        $this->actingAs($this->student)->postJson(route('student.interactions.batch'), [
            'events' => [
                [
                    'unit_id' => $this->unit->id,
                    'exercise_id' => $this->exercise->id,
                    'question_id' => $this->q1->id,
                    'tracking_id' => $otherAttempt->id,
                    'event_category' => 'feedback',
                    'event_type' => 'explanatory',
                    'duration_seconds' => 30,
                ],
            ],
        ])->assertOk();

        $this->assertSame(0, TrackingFeedbackUsage::where('tracking_id', $otherAttempt->id)->count());
        $event = StudentInteractionEvent::where('user_id', $this->student->id)->latest('id')->firstOrFail();
        $this->assertNull($event->tracking_id);

        // Un teacher es rechazado por el middleware student
        $this->actingAs($this->teacher)
            ->post(route('student.interactions.batch'), ['events' => []])
            ->assertRedirect(route('auth.index'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function student_dashboard_receives_attempts_by_exercise_context(): void
    {
        $first = new Tracking([
            'intent_number' => '1',
            'time_spent_in_seconds' => 40,
            'correct_answers' => '1',
            'wrong_answers' => '1',
            'exercise_id' => $this->exercise->id,
            'unit_id' => $this->unit->id,
            'user_id' => $this->student->id,
        ]);
        $first->save();

        $second = new Tracking([
            'intent_number' => '2',
            'submit_action' => 'try_again',
            'time_spent_in_seconds' => 25,
            'correct_answers' => '2',
            'wrong_answers' => '0',
            'exercise_id' => $this->exercise->id,
            'unit_id' => $this->unit->id,
            'user_id' => $this->student->id,
        ]);
        $second->save();

        $response = $this->actingAs($this->student)->get(route('student.show', $this->unit->id));

        $response->assertOk();
        $response->assertViewHas('attempts_by_exercise', [
            $this->exercise->id => [
                'count' => 2,
                'last_tracking_id' => $second->id,
            ],
        ]);
    }

    private function seedFixtures(): void
    {
        ExerciseType::insert([
            ['id' => 2, 'name' => 'Multiple choice', 'underscore_name' => 'multiple_choice'],
            ['id' => 5, 'name' => 'Voice Recognition', 'underscore_name' => 'voice_recognition'],
        ]);

        $this->group = Group::create(['name' => 'Grupo Test']);

        $this->student = new User([
            'user_id' => 'stu_1',
            'name' => 'Ana Pérez',
            'email' => 'ana@test.local',
            'password' => bcrypt('secret'),
            'role' => 'student',
            'activated' => true,
        ]);
        $this->student->group_id = $this->group->id;
        $this->student->save();

        $this->otherStudent = new User([
            'user_id' => 'stu_2',
            'name' => 'Pedro Soto',
            'email' => 'pedro@test.local',
            'password' => bcrypt('secret'),
            'role' => 'student',
            'activated' => true,
        ]);
        $this->otherStudent->group_id = $this->group->id;
        $this->otherStudent->save();

        $this->teacher = new User([
            'user_id' => 'teach_1',
            'name' => 'Prof. Admin',
            'email' => 'prof@test.local',
            'password' => bcrypt('secret'),
            'role' => 'teacher',
        ]);
        $this->teacher->save();

        $this->unit = Unit::create(['title' => 'U1: Test Unit', 'position' => 1]);
        $this->group->units()->attach($this->unit->id);

        $this->section = new Section([
            'name' => 'Verification stage',
            'underscore_name' => 'verification_stage',
            'position' => 1,
        ]);
        $this->section->unit_id = $this->unit->id;
        $this->section->save();

        $this->exercise = new Exercise([
            'title' => 'Checking understanding',
            'position' => 1,
            'category' => 'comprehension',
        ]);
        $this->exercise->subtype = '3';
        $this->exercise->section_id = $this->section->id;
        $this->exercise->exercise_type_id = 2;
        $this->exercise->save();

        $this->q1 = new Question(['statement' => 'Statement 1', 'position' => 1, 'correct_answer' => 'True']);
        $this->q1->exercise_id = $this->exercise->id;
        $this->q1->save();

        $this->q2 = new Question(['statement' => 'Statement 2', 'position' => 2, 'correct_answer' => 'False']);
        $this->q2->exercise_id = $this->exercise->id;
        $this->q2->save();
    }
}
