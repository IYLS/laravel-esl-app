<?php

namespace Tests\Feature;

use App\Exports\InteractionTimelineExport;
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
use App\Models\UserResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Concerns\BuildsTrackingSchema;
use Tests\TestCase;

class InteractionTimelineExportTest extends TestCase
{
    use BuildsTrackingSchema;

    /** 4 columnas fijas + 6 de video = offset 10 antes del primer bloque de ejercicio. */
    private const FIRST_EXERCISE_OFFSET = 10;

    /** Ancho de cada bloque de ejercicio: 9 columnas de intento + 8 de feedback = 17. */
    private const BLOCK = 17;

    private Group $group;
    private User $student;
    private Unit $unit1;
    private Unit $unit2;
    private Exercise $cloze;
    private Exercise $checking;
    private Exercise $u2PreListening;
    private Question $clozeQ1;
    private Question $checkingQ1;
    private Question $checkingQ2;
    private Question $u2Q1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useInMemorySqlite();
        $this->buildTrackingSchema();
        $this->seedCurriculum();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_creates_unit_attempt_sheet_event_stream_sheet_and_notes_covering_all_interactive_exercises()
    {
        $sheets = $this->loadAllSheets();

        $this->assertSame(
            ['Por Unidad e Intento', 'Línea de Tiempo Eventos', 'Notas'],
            array_keys($sheets)
        );

        [$titles, $headings] = array_slice($sheets['Por Unidad e Intento'], 0, 2);

        $this->assertSame(['ESTUDIANTE', 'ID', 'UNIDAD', 'INTENTO'], array_slice($headings, 0, 4));
        $this->assertSame('VIDEO DE LA UNIDAD', $titles[4]);
        $this->assertSame(
            ['VIDEO PLAY', 'VIDEO PAUSE', 'VIDEO STOP', 'VIDEO REWIND', 'VIDEO FORWARD', 'DETALLE VIDEO'],
            array_slice($headings, 4, 6)
        );

        // Incluye los 3 ejercicios interactivos (U1 Dictation cloze, U1 Checking understanding, U2 Checking in), excluyendo Voice Recognition (tipo 5).
        $this->assertCount(self::FIRST_EXERCISE_OFFSET + 3 * self::BLOCK, $headings);
        $this->assertSame('U1 · Dictation cloze (While-listening stage)', $titles[self::FIRST_EXERCISE_OFFSET]);
        $this->assertSame('U1 · Checking understanding (Verification stage)', $titles[self::FIRST_EXERCISE_OFFSET + self::BLOCK]);
        $this->assertSame('U2 · Checking in (Pre Listening)', $titles[self::FIRST_EXERCISE_OFFSET + 2 * self::BLOCK]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_associates_rows_per_unit_and_attempt_with_video_clicks_selections_resets_try_again_and_feedback_times()
    {
        $rows = $this->dataRows();

        // U1 tiene 2 intentos y U2 tiene 1 fila (SOLO RESET + video) => 3 filas en total.
        $this->assertCount(3, $rows);
        $this->assertSame(['ESTEBAN GIL', 'STU-1', 'U1', 'INTENTO 1'], array_slice($rows[0], 0, 4));
        $this->assertSame(['ESTEBAN GIL', 'STU-1', 'U1', 'INTENTO 2'], array_slice($rows[1], 0, 4));
        $this->assertSame(['ESTEBAN GIL', 'STU-1', 'U2', 'INTENTO 1'], array_slice($rows[2], 0, 4));

        // Video en U1 Intento 1: 1 play, 1 pause, 1 stop, 1 rewind, 1 forward
        $this->assertEquals([1, 1, 1, 1, 1], array_slice($rows[0], 4, 5));
        $this->assertStringContainsString('Rewind (00:30->00:20)', (string) $rows[0][9]);
        $this->assertStringContainsString('Forward (00:20->00:40)', (string) $rows[0][9]);

        // U1 Dictation cloze en Intento 1 (recalcula 2 buenas y 1 mala de 3 huecos, y muestra selección por pregunta)
        $clozeAttempt1 = array_slice($rows[0], self::FIRST_EXERCISE_OFFSET, 9);
        $this->assertEquals(
            ['U1 · Dictation cloze', 'CHECK', 0, 0, 'P1: music, dance, xyz', 2, 1, '03:20', '01-06-2026 10:20:00'],
            $clozeAttempt1
        );

        // U1 Checking understanding Intento 1: CHECK, selección por pregunta y feedback directo con tiempo (Directive 14s, Explanatory 35s)
        $checkingOffset = self::FIRST_EXERCISE_OFFSET + self::BLOCK;
        $checkingAttempt1 = array_slice($rows[0], $checkingOffset, 9);
        $this->assertEquals(
            ['U1 · Checking understanding', 'CHECK', 0, 0, "P1: False | P2: I'm not sure", 0, 2, '05:10', '01-06-2026 10:35:00'],
            $checkingAttempt1
        );

        $checkingFb1 = array_slice($rows[0], $checkingOffset + 9, 8);
        $this->assertEquals(
            [
                'USUARIO ABRE FEEDBACK',
                'Directive x1 (00:14, P1); Explanatory x2 (00:35, P2)',
                3,
                '00:14',
                '00:35',
                '00:00',
                '00:00',
                '00:49',
            ],
            $checkingFb1
        );

        // U1 Checking understanding Intento 2: TRY AGAIN (1 clic try again, 2 clics reset) + feedback post-último intento (Elaborative 22s, Knowledge 9s)
        $checkingAttempt2 = array_slice($rows[1], $checkingOffset, 9);
        $this->assertEquals(
            ['U1 · Checking understanding', 'TRY AGAIN', 1, 2, 'P1: True | P2: (sin respuesta)', 1, 1, '00:45', '01-06-2026 11:35:00'],
            $checkingAttempt2
        );

        $checkingFb2 = array_slice($rows[1], $checkingOffset + 9, 8);
        $this->assertEquals(
            [
                'USUARIO ABRE FEEDBACK',
                'Elaborative x1 (00:22, P1); Knowledge of correct response x1 (00:09, P2)',
                2,
                '00:00',
                '00:00',
                '00:22',
                '00:09',
                '00:31',
            ],
            $checkingFb2
        );

        // Los bloques de U2 están vacíos en las filas de U1, y en la fila de U2 aparece SOLO RESET (1 clic reset)
        $u2Offset = self::FIRST_EXERCISE_OFFSET + 2 * self::BLOCK;
        $this->assertSame(array_fill(0, self::BLOCK, null), array_slice($rows[0], $u2Offset, self::BLOCK));
        $this->assertSame('U2 · Checking in', $rows[2][$u2Offset]);
        $this->assertSame('SOLO RESET', $rows[2][$u2Offset + 1]);
        $this->assertSame(0, (int) $rows[2][$u2Offset + 2]);
        $this->assertSame(1, (int) $rows[2][$u2Offset + 3]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function legacy_feedback_without_events_is_still_attributed_from_next_attempt()
    {
        // Limpiar eventos nuevos para simular datos históricos puros de backup.sql
        StudentInteractionEvent::query()->delete();
        TrackingFeedbackUsage::query()->delete();

        $secondId = Tracking::where('exercise_id', $this->checking->id)
            ->orderByDesc('id')
            ->value('id');

        TrackingFeedbackUsage::create([
            'tracking_id' => $secondId,
            'question_id' => $this->checkingQ2->id,
            'feedback_type' => 'Explanatory',
            'open_count' => 3,
            'time_spent_seconds' => 0,
        ]);

        $rows = $this->dataRows();
        $checkingFbOffset = self::FIRST_EXERCISE_OFFSET + self::BLOCK + 9;

        $this->assertEquals(
            ['USUARIO ABRE FEEDBACK', 'Explanatory x3 (P2)', 3, '00:00', '00:00', '00:00', '00:00', '00:00'],
            array_slice($rows[0], $checkingFbOffset, 8)
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_writes_chronological_event_stream_sheet()
    {
        $sheets = $this->loadAllSheets();
        $stream = $sheets['Línea de Tiempo Eventos'];

        $this->assertSame(InteractionTimelineExport::EVENT_STREAM_COLUMNS, $stream[0]);

        $actions = array_column(array_slice($stream, 1), 8);
        $this->assertContains('PLAY', $actions);
        $this->assertContains('PAUSE', $actions);
        $this->assertContains('REWIND', $actions);
        $this->assertContains('FORWARD', $actions);
        $this->assertContains('STOP', $actions);
        $this->assertContains('CHECK', $actions);
        $this->assertContains('RESET', $actions);
        $this->assertContains('TRY AGAIN', $actions);
        $this->assertContains('FEEDBACK DIRECTIVE', $actions);
        $this->assertContains('FEEDBACK ELABORATIVE', $actions);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function students_with_no_activity_still_appear_in_the_export()
    {
        $inactive = $this->makeStudent('STU-2', 'Ana Rojas');

        $export = new InteractionTimelineExport([$this->student->id, $inactive->id]);
        $path = tempnam(sys_get_temp_dir(), 'timeline-test-') . '.xlsx';
        try {
            $export->store($path);
            $spreadsheet = IOFactory::load($path);
            $rows = array_slice($spreadsheet->getSheetByName('Por Unidad e Intento')->toArray(), 2);
            $this->assertSame('ANA ROJAS', $rows[0][0]);
            $this->assertNull($rows[0][2]);
        } finally {
            @unlink($path);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function the_controller_downloads_the_group_file_and_sets_download_cookie()
    {
        $teacher = User::create([
            'user_id' => 'TEACH-1',
            'name' => 'Docente',
            'password' => bcrypt('secret'),
            'role' => 'teacher',
        ]);

        $response = $this->actingAs($teacher)->post(route('tracking.export_timeline'), [
            'group' => $this->group->id,
            'download_token' => 'tok12345',
        ]);

        $response->assertOk();
        $response->assertPlainCookie('export_download_token', 'tok12345');
        @unlink($response->getFile()->getPathname());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_group_without_students_redirects_with_an_error()
    {
        $emptyGroup = Group::create(['name' => 'Grupo Vacío']);
        $teacher = User::create([
            'user_id' => 'TEACH-2',
            'name' => 'Docente',
            'password' => bcrypt('secret'),
            'role' => 'teacher',
        ]);

        $response = $this->actingAs($teacher)->post(route('tracking.export_timeline'), [
            'group' => $emptyGroup->id,
        ]);

        $response->assertRedirect(route('tracking.index'));
        $response->assertSessionHas('error');
    }

    /**
     * @return array<string,array<int,array<int,mixed>>>
     */
    private function loadAllSheets(): array
    {
        $export = new InteractionTimelineExport([$this->student->id]);
        $path = tempnam(sys_get_temp_dir(), 'timeline-test-') . '.xlsx';

        try {
            $export->store($path);
            $spreadsheet = IOFactory::load($path);
            $out = [];
            foreach ($spreadsheet->getSheetNames() as $name) {
                $out[$name] = $spreadsheet->getSheetByName($name)->toArray();
            }

            return $out;
        } finally {
            @unlink($path);
        }
    }

    /**
     * @return array<int,array<int,mixed>>
     */
    private function dataRows(): array
    {
        return array_slice($this->loadAllSheets()['Por Unidad e Intento'], 2);
    }

    private function seedCurriculum(): void
    {
        ExerciseType::insert([
            ['id' => 2, 'name' => 'Multiple choice', 'underscore_name' => 'multiple_choice'],
            ['id' => 3, 'name' => 'Fill in the gaps', 'underscore_name' => 'fill_in_the_gaps'],
            ['id' => 5, 'name' => 'Voice Recognition', 'underscore_name' => 'voice_recognition'],
            ['id' => 6, 'name' => 'Form', 'underscore_name' => 'form'],
        ]);

        $this->group = Group::create(['name' => 'Osorno']);
        $this->student = $this->makeStudent('STU-1', 'Esteban Gil');

        $this->unit1 = Unit::create(['title' => 'U1: Beats move us', 'position' => 1]);
        $this->unit2 = Unit::create(['title' => "U2: Steven's Universe", 'position' => 2]);
        $this->group->units()->attach([$this->unit1->id, $this->unit2->id]);

        $whileListening = $this->makeSection($this->unit1, 'While-listening stage', 1);
        $verification = $this->makeSection($this->unit1, 'Verification stage', 2);
        $preListeningU2 = $this->makeSection($this->unit2, 'Pre Listening', 1);

        $this->cloze = $this->makeExercise($whileListening, 'Dictation cloze', 3, '1', 1);
        $this->checking = $this->makeExercise($verification, 'Checking understanding', 2, '3', 1);
        // Voice recognition (tipo 5) no se incluye en los bloques interactivos.
        $this->makeExercise($verification, 'Pronunciation', 5, '1', 2);
        $this->u2PreListening = $this->makeExercise($preListeningU2, 'Checking in', 6, '1', 1, 'metacognition');

        $this->clozeQ1 = $this->makeQuestion($this->cloze, 1, null, 'music,dance,beat');
        $this->checkingQ1 = $this->makeQuestion($this->checking, 1, 'True');
        $this->checkingQ2 = $this->makeQuestion($this->checking, 2, 'False');
        $this->u2Q1 = $this->makeQuestion($this->u2PreListening, 1);

        // --- U1 Video events (Intento 1)
        foreach ([
            ['play', 0, 0, '2026-06-01 10:15:00'],
            ['pause', 30, 30, '2026-06-01 10:15:30'],
            ['rewind', 30, 20, '2026-06-01 10:15:32'],
            ['forward', 20, 40, '2026-06-01 10:15:40'],
            ['stop', 40, 0, '2026-06-01 10:16:00'],
        ] as [$vType, $from, $to, $at]) {
            StudentInteractionEvent::create([
                'user_id' => $this->student->id,
                'unit_id' => $this->unit1->id,
                'exercise_id' => $this->cloze->id,
                'attempt_number' => 1,
                'event_category' => 'video',
                'event_type' => $vType,
                'video_time_from' => $from,
                'video_time_to' => $to,
                'occurred_at' => $at,
            ]);
        }

        // --- U1 Dictation cloze: 1 intento (sin contadores guardados -> recalcula 2/1)
        $clozeAttempt = $this->makeTracking($this->cloze, '2026-06-01 10:20:00', 200, 0, 0, 'check', 0);
        $this->makeResponse($clozeAttempt, $this->clozeQ1, 'music,dance,xyz');

        // --- U1 Checking understanding: Intento 1 (Check) + feedback directo con tiempos
        $first = $this->makeTracking($this->checking, '2026-06-01 10:35:00', 310, 0, 2, 'check', 0);
        $this->makeResponse($first, $this->checkingQ1, 'False');
        $this->makeResponse($first, $this->checkingQ2, "I'm not sure");

        StudentInteractionEvent::create([
            'user_id' => $this->student->id,
            'unit_id' => $this->unit1->id,
            'exercise_id' => $this->checking->id,
            'tracking_id' => $first->id,
            'attempt_number' => 1,
            'event_category' => 'exercise',
            'event_type' => 'check',
            'occurred_at' => '2026-06-01 10:35:00',
        ]);

        TrackingFeedbackUsage::create([
            'tracking_id' => $first->id,
            'question_id' => $this->checkingQ1->id,
            'feedback_type' => 'Directive',
            'open_count' => 1,
            'time_spent_seconds' => 14,
        ]);
        TrackingFeedbackUsage::create([
            'tracking_id' => $first->id,
            'question_id' => $this->checkingQ2->id,
            'feedback_type' => 'Explanatory',
            'open_count' => 2,
            'time_spent_seconds' => 35,
        ]);
        StudentInteractionEvent::create([
            'user_id' => $this->student->id,
            'unit_id' => $this->unit1->id,
            'exercise_id' => $this->checking->id,
            'question_id' => $this->checkingQ1->id,
            'tracking_id' => $first->id,
            'attempt_number' => 1,
            'event_category' => 'feedback',
            'event_type' => 'directive',
            'duration_seconds' => 14,
            'occurred_at' => '2026-06-01 10:35:15',
        ]);

        // --- U1 Checking understanding: 2 Resets + Intento 2 (Try again) + feedback post-último intento
        $second = $this->makeTracking($this->checking, '2026-06-01 11:35:00', 45, 1, 1, 'try_again', 2);
        $this->makeResponse($second, $this->checkingQ1, 'True');
        $this->makeResponse($second, $this->checkingQ2, '');

        foreach (['2026-06-01 11:34:10', '2026-06-01 11:34:25'] as $rAt) {
            StudentInteractionEvent::create([
                'user_id' => $this->student->id,
                'unit_id' => $this->unit1->id,
                'exercise_id' => $this->checking->id,
                'tracking_id' => $second->id,
                'attempt_number' => 2,
                'event_category' => 'exercise',
                'event_type' => 'reset',
                'occurred_at' => $rAt,
            ]);
        }
        StudentInteractionEvent::create([
            'user_id' => $this->student->id,
            'unit_id' => $this->unit1->id,
            'exercise_id' => $this->checking->id,
            'tracking_id' => $second->id,
            'attempt_number' => 2,
            'event_category' => 'exercise',
            'event_type' => 'try_again',
            'occurred_at' => '2026-06-01 11:35:00',
        ]);

        TrackingFeedbackUsage::create([
            'tracking_id' => $second->id,
            'question_id' => $this->checkingQ1->id,
            'feedback_type' => 'Elaborative',
            'open_count' => 1,
            'time_spent_seconds' => 22,
        ]);
        TrackingFeedbackUsage::create([
            'tracking_id' => $second->id,
            'question_id' => $this->checkingQ2->id,
            'feedback_type' => 'Knowledge of Correct Response',
            'open_count' => 1,
            'time_spent_seconds' => 9,
        ]);
        StudentInteractionEvent::create([
            'user_id' => $this->student->id,
            'unit_id' => $this->unit1->id,
            'exercise_id' => $this->checking->id,
            'question_id' => $this->checkingQ1->id,
            'tracking_id' => $second->id,
            'attempt_number' => 2,
            'event_category' => 'feedback',
            'event_type' => 'elaborative',
            'duration_seconds' => 22,
            'occurred_at' => '2026-06-01 11:35:25',
        ]);

        // --- U2: el estudiante sólo hizo Reset sin enviar intento
        StudentInteractionEvent::create([
            'user_id' => $this->student->id,
            'unit_id' => $this->unit2->id,
            'exercise_id' => $this->u2PreListening->id,
            'attempt_number' => 1,
            'event_category' => 'exercise',
            'event_type' => 'reset',
            'occurred_at' => '2026-06-02 09:00:00',
        ]);
    }

    private function makeStudent(string $userId, string $name): User
    {
        $student = User::create([
            'user_id' => $userId,
            'name' => $name,
            'password' => bcrypt('secret'),
            'role' => 'student',
        ]);
        $student->group_id = $this->group->id;
        $student->save();

        return $student->fresh();
    }

    private function makeSection(Unit $unit, string $name, int $position): Section
    {
        $section = new Section([
            'name' => $name,
            'underscore_name' => strtolower(str_replace([' ', '-'], '_', $name)),
            'position' => $position,
        ]);
        $section->unit_id = $unit->id;
        $section->save();

        return $section;
    }

    private function makeExercise(
        Section $section,
        string $title,
        int $typeId,
        string $subtype,
        int $position,
        string $category = 'comprehension'
    ): Exercise {
        $exercise = new Exercise([
            'title' => $title,
            'position' => $position,
            'category' => $category,
        ]);
        $exercise->subtype = $subtype;
        $exercise->section_id = $section->id;
        $exercise->exercise_type_id = $typeId;
        $exercise->save();

        return $exercise;
    }

    private function makeQuestion(Exercise $exercise, int $position, ?string $correct = null, ?string $answer = null): Question
    {
        $question = new Question([
            'statement' => 'Q' . $position,
            'position' => $position,
            'correct_answer' => $correct,
        ]);
        $question->answer = $answer;
        $question->exercise_id = $exercise->id;
        $question->save();

        return $question;
    }

    private function makeTracking(
        Exercise $exercise,
        string $at,
        int $seconds,
        int $correct,
        int $wrong,
        string $submitAction = 'check',
        int $resetCount = 0
    ): Tracking {
        $tracking = new Tracking;
        $tracking->intent_number = (string) (Tracking::where('exercise_id', $exercise->id)->where('user_id', $this->student->id)->count() + 1);
        $tracking->submit_action = $submitAction;
        $tracking->reset_count = $resetCount;
        $tracking->time_spent_in_seconds = $seconds;
        $tracking->correct_answers = (string) $correct;
        $tracking->wrong_answers = (string) $wrong;
        $tracking->exercise_id = $exercise->id;
        $tracking->unit_id = $exercise->section->unit_id;
        $tracking->user_id = $this->student->id;
        $tracking->created_at = $at;
        $tracking->updated_at = $at;
        $tracking->save();

        return $tracking;
    }

    private function makeResponse(Tracking $tracking, Question $question, string $response): void
    {
        $userResponse = new UserResponse(['response' => $response]);
        $userResponse->question_id = $question->id;
        $userResponse->tracking_id = $tracking->id;
        $userResponse->save();
    }
}
