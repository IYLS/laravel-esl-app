<?php

namespace App\Exports;

use App\Models\Exercise;
use App\Models\Question;
use App\Models\StudentInteractionEvent;
use App\Models\Tracking;
use App\Models\Unit;
use App\Models\User;
use Carbon\Carbon;
use Generator;
use Illuminate\Support\Collection;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Export "Línea de tiempo de interacciones":
 *
 * 1. Pestaña "Por Unidad e Intento": una fila por (Estudiante, Unidad, Intento n),
 *    con bloque de clics de video de la unidad (play, pause, stop, rewind, forward)
 *    y, por cada ejercicio interactivo de la unidad, la acción ejecutada
 *    (CHECK / TRY AGAIN / SOLO RESET), clics de Try again, clics de Reset,
 *    selección del estudiante por pregunta (P1, P2...), buenas/malas, tiempo,
 *    fecha/hora, aperturas de feedback y tiempo invertido en cada tipo de feedback.
 *
 * 2. Pestaña "Línea de Tiempo Eventos": secuencia cronológica detallada evento por
 *    evento ordenada por fecha/hora exacta.
 *
 * 3. Pestaña "Notas": documentación de columnas y criterios de cálculo.
 */
class InteractionTimelineExport
{
    public const SHEET_BY_UNIT_ATTEMPT = 'Por Unidad e Intento';
    public const SHEET_EVENT_STREAM = 'Línea de Tiempo Eventos';
    public const SHEET_NOTES = 'Notas';

    public const DICTATION_CLOZE_TYPE_ID = 3;
    public const DICTATION_CLOZE_SUBTYPE = '1';

    public const INTERACTION_CHECK = 'CHECK';
    public const INTERACTION_TRY_AGAIN = 'TRY AGAIN';
    public const INTERACTION_RESET_ONLY = 'SOLO RESET';
    public const INTERACTION_FEEDBACK = 'USUARIO ABRE FEEDBACK';

    public const LEADING_COLUMNS = ['ESTUDIANTE', 'ID', 'UNIDAD', 'INTENTO'];

    public const VIDEO_COLUMNS = [
        'VIDEO PLAY',
        'VIDEO PAUSE',
        'VIDEO STOP',
        'VIDEO REWIND',
        'VIDEO FORWARD',
        'DETALLE VIDEO',
    ];

    public const ATTEMPT_COLUMNS = [
        'EJERCICIO',
        'INTERACCION',
        'CLICS TRY AGAIN',
        'CLICS RESET',
        'SELECCION POR PREGUNTA',
        'BUENAS',
        'MALAS',
        'TIEMPO',
        'FECHA/HORA',
    ];

    public const FEEDBACK_COLUMNS = [
        'INTERACCION FEEDBACK',
        'DETALLE FEEDBACK',
        'TOTAL APERTURAS',
        'TIEMPO DIRECTIVE',
        'TIEMPO EXPLANATORY',
        'TIEMPO ELABORATIVE',
        'TIEMPO KNOWLEDGE',
        'TIEMPO TOTAL FEEDBACK',
    ];

    public const EVENT_STREAM_COLUMNS = [
        'FECHA/HORA',
        'ESTUDIANTE',
        'ID',
        'UNIDAD',
        'STAGE',
        'EJERCICIO',
        'INTENTO',
        'CATEGORIA',
        'ACCION',
        'DETALLE / SELECCION',
        'DURACION',
    ];

    private const VIDEO_HEADER_COLOR = 'D9E2F3';
    private const BLOCK_COLORS = ['4A86E8', 'FFE599'];
    private const MAX_CELL_LENGTH = 32767;

    private const CANONICAL_FEEDBACK_ORDER = [
        'Directive',
        'Explanatory',
        'Elaborative',
        'Knowledge of Correct Response',
    ];

    /** @var int[] */
    protected array $userIds;

    protected TrackingExportContext $context;

    /**
     * exercise_id => metadata del ejercicio objetivo.
     *
     * @var array<int,array{
     *     exercise:Exercise,
     *     unit:Unit,
     *     unit_id:int,
     *     unit_label:string,
     *     stage_name:string,
     *     label:string,
     *     title:string,
     *     questionLabels:array<int,string>
     * }>|null
     */
    protected ?array $targets = null;

    /**
     * user_id => exercise_id => lista 0-indexed de intentos en orden cronológico.
     *
     * @var array<int,array<int,array<int,array<string,mixed>>>>|null
     */
    protected ?array $attempts = null;

    /**
     * tracking_id => número 1-based del intento dentro de su ejercicio.
     *
     * @var array<int,int>
     */
    protected array $trackingRankById = [];

    /**
     * tracking_id => unit_id.
     *
     * @var array<int,int>
     */
    protected array $trackingUnitById = [];

    /**
     * Eventos cargados desde student_interaction_events indexados por user_id.
     *
     * @var array<int,array<int,array<string,mixed>>>|null
     */
    protected ?array $eventsByUser = null;

    /**
     * tracking_id => bool (si tiene eventos de categoría feedback en student_interaction_events).
     *
     * @var array<int,bool>
     */
    protected array $hasDirectFeedbackEvents = [];

    /**
     * tracking_id => bool (si tiene evento explícito check/try_again en student_interaction_events).
     *
     * @var array<int,string>
     */
    protected array $explicitSubmitEventByTracking = [];

    public function __construct(array $userIds)
    {
        $this->userIds = array_values(array_unique(array_map('intval', $userIds)));
        $this->context = new TrackingExportContext($this->userIds);
    }

    public function download(string $fileName): BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'timeline-export-');

        try {
            $this->store($path);
        } catch (Throwable $e) {
            @unlink($path);

            throw $e;
        }

        return response()->download($path, $fileName)->deleteFileAfterSend();
    }

    public function store(string $path): void
    {
        $writer = new Writer();
        $writer->openToFile($path);

        try {
            $writer->getCurrentSheet()->setName(self::SHEET_BY_UNIT_ATTEMPT);
            $this->writeTimelineSheet($writer);

            $writer->addNewSheetAndMakeItCurrent()->setName(self::SHEET_EVENT_STREAM);
            $this->writeEventStreamSheet($writer);

            $writer->addNewSheetAndMakeItCurrent()->setName(self::SHEET_NOTES);
            $bold = (new Style())->setFontBold();
            $writer->addRow(Row::fromValues(['Notas sobre los datos'], $bold));
            foreach ($this->notes() as $note) {
                $writer->addRow(Row::fromValues([$note]));
            }
        } finally {
            $writer->close();
        }
    }

    // -----------------------------------------------------------------
    // Pestaña 1: Por Unidad e Intento
    // -----------------------------------------------------------------

    protected function writeTimelineSheet(Writer $writer): void
    {
        $targets = $this->targets();

        $titleCells = [];
        $headingCells = [];

        foreach (self::LEADING_COLUMNS as $col) {
            $titleCells[] = Cell::fromValue('', $this->headerStyle(null));
            $headingCells[] = Cell::fromValue($col, $this->headerStyle(null));
        }

        $videoStyle = $this->headerStyle(self::VIDEO_HEADER_COLOR);
        foreach (self::VIDEO_COLUMNS as $pos => $col) {
            $titleCells[] = Cell::fromValue($pos === 0 ? 'VIDEO DE LA UNIDAD' : '', $videoStyle);
            $headingCells[] = Cell::fromValue($col, $videoStyle);
        }

        foreach (array_values($targets) as $index => $target) {
            $style = $this->headerStyle(self::BLOCK_COLORS[$index % 2]);
            $columns = array_merge(self::ATTEMPT_COLUMNS, self::FEEDBACK_COLUMNS);

            foreach ($columns as $position => $heading) {
                $titleCells[] = Cell::fromValue($position === 0 ? $target['title'] : '', $style);
                $headingCells[] = Cell::fromValue($heading, $style);
            }
        }

        $writer->addRow(new Row($titleCells));
        $writer->addRow(new Row($headingCells));

        foreach ($this->rows() as $values) {
            $writer->addRow(Row::fromValues(array_map([$this, 'cellValue'], $values)));
        }
    }

    /**
     * Filas de datos de la pestaña "Por Unidad e Intento".
     *
     * @return Generator<int,array<int,mixed>>
     */
    public function rows(): Generator
    {
        $targets = $this->targets();
        $attempts = $this->attempts();
        $eventsByUser = $this->eventsByUser();
        $units = $this->context->units();

        $exerciseBlockWidth = count(self::ATTEMPT_COLUMNS) + count(self::FEEDBACK_COLUMNS);
        $totalTrailingCols = count(self::VIDEO_COLUMNS) + ($exerciseBlockWidth * count($targets));

        $targetsByUnit = [];
        foreach ($targets as $exerciseId => $target) {
            $targetsByUnit[$target['unit_id']][$exerciseId] = $target;
        }

        foreach ($this->context->users() as $user) {
            $uid = (int) $user->id;
            $userAttempts = $attempts[$uid] ?? [];
            $userEvents = $eventsByUser[$uid] ?? [];
            $emittedForStudent = false;

            foreach ($units as $unit) {
                $unitId = (int) $unit->id;
                $unitLabel = $this->context->unitShortLabel($unit);
                $unitTargets = $targetsByUnit[$unitId] ?? [];

                $maxSubmitted = 0;
                foreach ($unitTargets as $exerciseId => $_target) {
                    $maxSubmitted = max($maxSubmitted, count($userAttempts[$exerciseId] ?? []));
                }

                $unitEvents = array_values(array_filter(
                    $userEvents,
                    fn (array $ev) => $this->resolveEventUnitId($ev, $targets) === $unitId
                ));

                $maxEventAttempt = 0;
                foreach ($unitEvents as $ev) {
                    if ($ev['category'] === StudentInteractionEvent::CATEGORY_VIDEO) {
                        $maxEventAttempt = max($maxEventAttempt, $this->resolveEventAttemptRank($ev, $maxSubmitted));
                    } elseif ($ev['category'] === StudentInteractionEvent::CATEGORY_EXERCISE && $ev['type'] === 'reset') {
                        $exId = (int) ($ev['exercise_id'] ?? 0);
                        if ($exId > 0 && isset($unitTargets[$exId])) {
                            $exSubmitted = count($userAttempts[$exId] ?? []);
                            $rank = $this->resolveEventAttemptRank($ev, $exSubmitted);
                            $maxEventAttempt = max($maxEventAttempt, $rank);
                        }
                    }
                }

                $totalRowsForUnit = max($maxSubmitted, $maxEventAttempt);
                if ($totalRowsForUnit === 0) {
                    continue;
                }

                $videoByAttempt = $this->bucketVideoEventsByAttempt($unitEvents, $totalRowsForUnit);
                $exerciseEventsByAttempt = $this->bucketExerciseEventsByAttempt($unitEvents, $unitTargets, $userAttempts, $totalRowsForUnit);

                for ($n = 1; $n <= $totalRowsForUnit; $n++) {
                    $emittedForStudent = true;
                    $row = [
                        $this->studentName($user),
                        $user->user_id,
                        $unitLabel,
                        'INTENTO ' . $n,
                    ];

                    $row = array_merge($row, $this->buildVideoCells($videoByAttempt[$n] ?? []));

                    foreach ($targets as $exerciseId => $target) {
                        if ($target['unit_id'] !== $unitId) {
                            $row = array_merge($row, array_fill(0, $exerciseBlockWidth, ''));
                            continue;
                        }

                        $exAttempts = $userAttempts[$exerciseId] ?? [];
                        $exBucketEvents = $exerciseEventsByAttempt[$exerciseId][$n] ?? [];
                        $row = array_merge($row, $this->buildExerciseBlock($target, $exAttempts, $exBucketEvents, $n));
                    }

                    yield $row;
                }
            }

            if (! $emittedForStudent) {
                yield array_merge(
                    [$this->studentName($user), $user->user_id, '', ''],
                    array_fill(0, $totalTrailingCols, '')
                );
            }
        }
    }

    /**
     * @param  array<int,array<string,mixed>>  $unitEvents
     * @return array<int,array<int,array<string,mixed>>>
     */
    protected function bucketVideoEventsByAttempt(array $unitEvents, int $totalRowsForUnit): array
    {
        $buckets = [];
        foreach ($unitEvents as $ev) {
            if ($ev['category'] !== StudentInteractionEvent::CATEGORY_VIDEO) {
                continue;
            }
            $rank = $this->resolveEventAttemptRank($ev, $totalRowsForUnit);
            $bucketIdx = min(max(1, $rank), $totalRowsForUnit);
            $buckets[$bucketIdx][] = $ev;
        }

        return $buckets;
    }

    /**
     * @param  array<int,array<string,mixed>>  $unitEvents
     * @param  array<int,array<string,mixed>>  $unitTargets
     * @param  array<int,array<int,array<string,mixed>>>  $userAttempts
     * @return array<int,array<int,array<int,array<string,mixed>>>>
     */
    protected function bucketExerciseEventsByAttempt(
        array $unitEvents,
        array $unitTargets,
        array $userAttempts,
        int $totalRowsForUnit
    ): array {
        $buckets = [];

        foreach ($unitEvents as $ev) {
            if ($ev['category'] !== StudentInteractionEvent::CATEGORY_EXERCISE) {
                continue;
            }
            $exId = (int) ($ev['exercise_id'] ?? 0);
            if ($exId <= 0 || ! isset($unitTargets[$exId])) {
                continue;
            }

            $exMax = max(count($userAttempts[$exId] ?? []), $totalRowsForUnit);
            $rank = $this->resolveEventAttemptRank($ev, $exMax);
            $bucketIdx = min(max(1, $rank), $totalRowsForUnit);
            $buckets[$exId][$bucketIdx][] = $ev;
        }

        return $buckets;
    }

    protected function resolveEventAttemptRank(array $ev, int $fallbackMax): int
    {
        $tid = (int) ($ev['tracking_id'] ?? 0);
        if ($tid > 0 && isset($this->trackingRankById[$tid])) {
            return $this->trackingRankById[$tid];
        }

        $attemptNum = max(1, (int) ($ev['attempt_number'] ?? 1));

        return $fallbackMax > 0 ? min($attemptNum, max($attemptNum, $fallbackMax)) : $attemptNum;
    }

    /**
     * @param  array<int,array<string,mixed>>  $videoEvents
     * @return array<int,mixed>
     */
    protected function buildVideoCells(array $videoEvents): array
    {
        $counts = [
            'play' => 0,
            'pause' => 0,
            'stop' => 0,
            'rewind' => 0,
            'forward' => 0,
        ];
        $details = [];

        foreach ($videoEvents as $ev) {
            $type = $ev['type'];
            if (! isset($counts[$type])) {
                continue;
            }
            $counts[$type]++;
            $details[] = $this->formatSingleVideoEventDetail($ev);
        }

        return [
            $counts['play'],
            $counts['pause'],
            $counts['stop'],
            $counts['rewind'],
            $counts['forward'],
            implode('; ', $details),
        ];
    }

    protected function formatSingleVideoEventDetail(array $ev): string
    {
        $label = ucfirst((string) $ev['type']);
        $from = $ev['video_time_from'];
        $to = $ev['video_time_to'];

        if (in_array($ev['type'], ['rewind', 'forward', 'stop'], true) && $from !== null && $to !== null) {
            return sprintf(
                '%s (%s->%s)',
                $label,
                $this->context->formatSeconds((int) round((float) $from)),
                $this->context->formatSeconds((int) round((float) $to))
            );
        }

        if ($from !== null) {
            return sprintf('%s (%s)', $label, $this->context->formatSeconds((int) round((float) $from)));
        }

        return $label;
    }

    /**
     * Construye las 17 celdas (9 de intento + 8 de feedback) de un ejercicio para la fila del intento n.
     *
     * @param  array<string,mixed>  $target
     * @param  array<int,array<string,mixed>>  $attempts
     * @param  array<int,array<string,mixed>>  $bucketEvents
     * @return array<int,mixed>
     */
    protected function buildExerciseBlock(array $target, array $attempts, array $bucketEvents, int $n): array
    {
        $blockWidth = count(self::ATTEMPT_COLUMNS) + count(self::FEEDBACK_COLUMNS);
        $attempt = $attempts[$n - 1] ?? null;

        $resetEvents = array_values(array_filter($bucketEvents, fn (array $ev) => $ev['type'] === 'reset'));
        $tryAgainEvents = array_values(array_filter($bucketEvents, fn (array $ev) => $ev['type'] === 'try_again'));

        if ($attempt === null) {
            if (empty($resetEvents)) {
                return array_fill(0, $blockWidth, '');
            }

            $lastReset = end($resetEvents);
            $lastAt = $lastReset['occurred_at'] instanceof Carbon
                ? $lastReset['occurred_at']->format('d-m-Y H:i:s')
                : '';

            return array_merge(
                [
                    $target['label'],
                    self::INTERACTION_RESET_ONLY,
                    count($tryAgainEvents),
                    count($resetEvents),
                    '',
                    '',
                    '',
                    '',
                    $lastAt,
                ],
                array_fill(0, count(self::FEEDBACK_COLUMNS), '')
            );
        }

        $trackingId = (int) $attempt['id'];
        $explicitAction = $this->explicitSubmitEventByTracking[$trackingId] ?? null;
        $isTryAgain = $explicitAction === 'try_again'
            || $attempt['submitAction'] === 'try_again'
            || ($n > 1 && $explicitAction !== 'check');

        $interactionLabel = $isTryAgain ? self::INTERACTION_TRY_AGAIN : self::INTERACTION_CHECK;
        $tryAgainCount = max($isTryAgain ? 1 : 0, count($tryAgainEvents));
        $resetCount = max((int) $attempt['resetCount'], count($resetEvents));

        $selectionsText = $this->formatQuestionSelections($target, $attempt['responses']);

        $cells = [
            $target['label'],
            $interactionLabel,
            $tryAgainCount,
            $resetCount,
            $selectionsText,
            $attempt['isGradable'] ? $attempt['correct'] : '',
            $attempt['isGradable'] ? $attempt['wrong'] : '',
            $this->context->formatSeconds($attempt['seconds']),
            $attempt['createdAt'] ? $attempt['createdAt']->format('d-m-Y H:i:s') : '',
        ];

        $feedbackMap = $this->resolveFeedbackForAttempt($attempts, $n);
        [$detailText, $totalOpens, $secondsByType, $totalFeedbackSeconds] = $this->describeFeedback($target, $feedbackMap);

        $hasFeedbackActivity = $totalOpens > 0 || $totalFeedbackSeconds > 0;
        $nextAttempt = $attempts[$n] ?? null;
        $usesDirectAttribution = $this->usesDirectFeedbackAttribution($attempt, $nextAttempt);

        $openCellValue = $hasFeedbackActivity
            ? $totalOpens
            : (($usesDirectAttribution || $nextAttempt !== null) ? 0 : '');

        $cells[] = $hasFeedbackActivity ? self::INTERACTION_FEEDBACK : '';
        $cells[] = $detailText;
        $cells[] = $openCellValue;
        $cells[] = $this->context->formatSeconds($secondsByType['Directive']);
        $cells[] = $this->context->formatSeconds($secondsByType['Explanatory']);
        $cells[] = $this->context->formatSeconds($secondsByType['Elaborative']);
        $cells[] = $this->context->formatSeconds($secondsByType['Knowledge of Correct Response']);
        $cells[] = $this->context->formatSeconds($totalFeedbackSeconds);

        return $cells;
    }

    /**
     * Determina si el feedback de este intento proviene del nuevo tracker directo
     * (eventos en student_interaction_events o tiempos medidos > 0) o del esquema
     * histórico donde el feedback tras el intento n se enviaba junto con el intento n+1.
     *
     * @param  array<string,mixed>  $attempt
     * @param  array<string,mixed>|null  $nextAttempt
     */
    protected function usesDirectFeedbackAttribution(array $attempt, ?array $nextAttempt): bool
    {
        $tid = (int) $attempt['id'];
        if (! empty($this->hasDirectFeedbackEvents[$tid]) || (int) $attempt['totalFeedbackSeconds'] > 0) {
            return true;
        }

        if ($nextAttempt !== null) {
            $nextTid = (int) $nextAttempt['id'];
            if (! empty($this->hasDirectFeedbackEvents[$nextTid]) || (int) $nextAttempt['totalFeedbackSeconds'] > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int,array<string,mixed>>  $attempts
     * @return array<int,array{data:array<int,array<string,array{count:int,seconds:int}>>,suffix:string}>
     */
    protected function resolveFeedbackForAttempt(array $attempts, int $n): array
    {
        $attempt = $attempts[$n - 1];
        $nextAttempt = $attempts[$n] ?? null;

        if ($this->usesDirectFeedbackAttribution($attempt, $nextAttempt)) {
            return [
                ['data' => $attempt['feedback'], 'suffix' => ''],
            ];
        }

        // Modo legado (datos históricos previos al tracker asíncrono):
        // lo guardado en n+1 se abrió tras ver el resultado de n.
        $segments = [];
        if ($n === 1 && ! empty($attempt['feedback'])) {
            $segments[] = ['data' => $attempt['feedback'], 'suffix' => ' (antes del 1er envío)'];
        }
        if ($nextAttempt !== null && ! empty($nextAttempt['feedback'])) {
            $segments[] = ['data' => $nextAttempt['feedback'], 'suffix' => ''];
        }

        return $segments;
    }

    /**
     * @param  array<string,mixed>  $target
     * @param  array<int,array{data:array<int,array<string,array{count:int,seconds:int}>>,suffix:string}>  $segments
     * @return array{0:string,1:int,2:array<string,int>,3:int}
     */
    protected function describeFeedback(array $target, array $segments): array
    {
        $secondsByType = array_fill_keys(self::CANONICAL_FEEDBACK_ORDER, 0);
        $totalOpens = 0;
        $totalSeconds = 0;
        $segmentTexts = [];

        $questionOrder = array_flip(array_keys($target['questionLabels']));

        foreach ($segments as $segment) {
            $feedback = $segment['data'];
            $suffix = $segment['suffix'];
            $parts = [];

            uksort(
                $feedback,
                fn ($a, $b) => ($questionOrder[$a] ?? PHP_INT_MAX) <=> ($questionOrder[$b] ?? PHP_INT_MAX) ?: $a <=> $b
            );

            foreach ($feedback as $questionId => $types) {
                $questionLabel = $target['questionLabels'][$questionId]
                    ?? ($questionId > 0 ? 'Q#' . $questionId : 'Ejercicio');

                foreach ($this->sortFeedbackTypes($types) as $type => $metrics) {
                    $count = (int) ($metrics['count'] ?? 0);
                    $secs = (int) ($metrics['seconds'] ?? 0);
                    if ($count <= 0 && $secs <= 0) {
                        continue;
                    }

                    $typeLabel = TrackingExportContext::FEEDBACK_TYPES[$type] ?? $type;
                    if ($secs > 0) {
                        $parts[] = sprintf(
                            '%s x%d (%s, %s)',
                            $typeLabel,
                            $count,
                            $this->context->formatSeconds($secs),
                            $questionLabel
                        );
                    } else {
                        $parts[] = sprintf('%s x%d (%s)', $typeLabel, $count, $questionLabel);
                    }

                    $totalOpens += $count;
                    $totalSeconds += $secs;
                    if (isset($secondsByType[$type])) {
                        $secondsByType[$type] += $secs;
                    }
                }
            }

            if (! empty($parts)) {
                $segmentTexts[] = implode('; ', $parts) . $suffix;
            }
        }

        return [implode('; ', $segmentTexts), $totalOpens, $secondsByType, $totalSeconds];
    }

    /**
     * Formatea la selección del estudiante en cada pregunta del ejercicio ("P1: True | P2: False").
     *
     * @param  array<string,mixed>  $target
     * @param  array<int,string[]>  $responsesByQuestion
     */
    protected function formatQuestionSelections(array $target, array $responsesByQuestion): string
    {
        /** @var Exercise $exercise */
        $exercise = $target['exercise'];
        $questions = $exercise->questions->values();

        if ($questions->isEmpty()) {
            return '';
        }

        $isFillGaps = (int) $exercise->exercise_type_id === self::DICTATION_CLOZE_TYPE_ID;
        $parts = [];

        foreach ($questions as $idx => $question) {
            $qLabel = 'P' . ($idx + 1);
            $rawList = $responsesByQuestion[(int) $question->id] ?? [];

            if ($isFillGaps) {
                if (empty($rawList)) {
                    $parts[] = "{$qLabel}: (sin respuesta)";
                    continue;
                }
                $rawJoined = (string) $rawList[0];
                if (trim($rawJoined) === '') {
                    $parts[] = "{$qLabel}: (sin respuesta)";
                    continue;
                }
                $gaps = array_map(function (string $gap) {
                    $clean = $this->cleanSelectionText($gap);

                    return $clean === '' ? '(vacío)' : $clean;
                }, explode(',', $rawJoined));
                $parts[] = "{$qLabel}: " . implode(', ', $gaps);
                continue;
            }

            $cleaned = [];
            foreach ($rawList as $val) {
                $text = $this->cleanSelectionText((string) $val);
                if ($text !== '') {
                    $cleaned[] = $text;
                }
            }

            $parts[] = empty($cleaned)
                ? "{$qLabel}: (sin respuesta)"
                : "{$qLabel}: " . implode('; ', $cleaned);
        }

        return implode(' | ', $parts);
    }

    protected function cleanSelectionText(string $value): string
    {
        $decoded = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $decoded) ?? '');
    }

    // -----------------------------------------------------------------
    // Pestaña 2: Línea de Tiempo Eventos (secuencia cronológica)
    // -----------------------------------------------------------------

    protected function writeEventStreamSheet(Writer $writer): void
    {
        $bold = $this->headerStyle('D9E2F3');
        $writer->addRow(Row::fromValues(self::EVENT_STREAM_COLUMNS, $bold));

        foreach ($this->eventStreamRows() as $values) {
            $writer->addRow(Row::fromValues(array_map([$this, 'cellValue'], $values)));
        }
    }

    /**
     * Filas cronológicas segundo a segundo para todos los estudiantes exportados.
     *
     * @return Generator<int,array<int,mixed>>
     */
    public function eventStreamRows(): Generator
    {
        $targets = $this->targets();
        $attempts = $this->attempts();
        $eventsByUser = $this->eventsByUser();
        $unitsById = $this->context->units()->keyBy('id');

        $attemptsByTrackingId = [];
        foreach ($attempts as $uid => $byEx) {
            foreach ($byEx as $exId => $list) {
                foreach ($list as $idx => $att) {
                    $attemptsByTrackingId[(int) $att['id']] = $att + ['rank' => $idx + 1, 'exercise_id' => $exId];
                }
            }
        }

        foreach ($this->context->users() as $user) {
            $uid = (int) $user->id;
            $studentName = $this->studentName($user);
            $timelineItems = [];

            // 1. Eventos registrados en student_interaction_events
            foreach ($eventsByUser[$uid] ?? [] as $seq => $ev) {
                $unitId = $this->resolveEventUnitId($ev, $targets);
                $unit = $unitId && isset($unitsById[$unitId]) ? $unitsById[$unitId] : null;
                $unitLabel = $unit ? $this->context->unitShortLabel($unit) : ($unitId ? 'U' . $unitId : '');

                $exId = (int) ($ev['exercise_id'] ?? 0);
                $target = $exId > 0 && isset($targets[$exId]) ? $targets[$exId] : null;
                $stageName = $target ? $target['stage_name'] : '—';
                $exerciseTitle = $target
                    ? $this->context->exerciseTitle($target['exercise'])
                    : ($ev['category'] === StudentInteractionEvent::CATEGORY_VIDEO ? 'Video de la unidad' : '—');

                $tid = (int) ($ev['tracking_id'] ?? 0);
                $linkedAttempt = $tid > 0 && isset($attemptsByTrackingId[$tid]) ? $attemptsByTrackingId[$tid] : null;
                $attemptNum = $linkedAttempt
                    ? (int) $linkedAttempt['rank']
                    : max(1, (int) ($ev['attempt_number'] ?? 1));

                [$categoryLabel, $actionLabel, $detail, $duration] = $this->describeStreamEvent($ev, $target, $linkedAttempt);

                /** @var Carbon|null $at */
                $at = $ev['occurred_at'];
                $timelineItems[] = [
                    'ts' => $at ? $at->getTimestamp() : 0,
                    'seq' => $seq,
                    'row' => [
                        $at ? $at->format('d-m-Y H:i:s') : '',
                        $studentName,
                        $user->user_id,
                        $unitLabel,
                        $stageName,
                        $exerciseTitle,
                        'INTENTO ' . $attemptNum,
                        $categoryLabel,
                        $actionLabel,
                        $detail,
                        $duration,
                    ],
                ];
            }

            // 2. Respaldo para intentos históricos que no tienen fila en student_interaction_events
            $syntheticSeq = 1_000_000;
            foreach ($attempts[$uid] ?? [] as $exId => $exAttempts) {
                $target = $targets[$exId] ?? null;
                if ($target === null) {
                    continue;
                }

                foreach ($exAttempts as $idx => $att) {
                    $tid = (int) $att['id'];
                    if (isset($this->explicitSubmitEventByTracking[$tid])) {
                        continue;
                    }

                    $rank = $idx + 1;
                    $actionLabel = ($att['submitAction'] === 'try_again' || $rank > 1)
                        ? self::INTERACTION_TRY_AGAIN
                        : self::INTERACTION_CHECK;

                    $selections = $this->formatQuestionSelections($target, $att['responses']);
                    $scorePrefix = $att['isGradable']
                        ? sprintf('Buenas: %d, Malas: %d', $att['correct'], $att['wrong'])
                        : '';
                    $detail = $scorePrefix !== '' && $selections !== ''
                        ? "{$scorePrefix} | {$selections}"
                        : ($selections !== '' ? $selections : $scorePrefix);

                    /** @var Carbon|null $at */
                    $at = $att['createdAt'];
                    $timelineItems[] = [
                        'ts' => $at ? $at->getTimestamp() : 0,
                        'seq' => $syntheticSeq++,
                        'row' => [
                            $at ? $at->format('d-m-Y H:i:s') : '',
                            $studentName,
                            $user->user_id,
                            $target['unit_label'],
                            $target['stage_name'],
                            $this->context->exerciseTitle($target['exercise']),
                            'INTENTO ' . $rank,
                            'EJERCICIO',
                            $actionLabel,
                            $detail,
                            $this->context->formatSeconds($att['seconds']),
                        ],
                    ];
                }
            }

            usort($timelineItems, fn (array $a, array $b) => $a['ts'] <=> $b['ts'] ?: $a['seq'] <=> $b['seq']);

            foreach ($timelineItems as $item) {
                yield $item['row'];
            }
        }
    }

    /**
     * @param  array<string,mixed>  $ev
     * @param  array<string,mixed>|null  $target
     * @param  array<string,mixed>|null  $linkedAttempt
     * @return array{0:string,1:string,2:string,3:string}
     */
    protected function describeStreamEvent(array $ev, ?array $target, ?array $linkedAttempt): array
    {
        $cat = $ev['category'];
        $type = $ev['type'];

        if ($cat === StudentInteractionEvent::CATEGORY_VIDEO) {
            return [
                'VIDEO',
                mb_strtoupper($type),
                $this->formatSingleVideoEventDetail($ev),
                '',
            ];
        }

        if ($cat === StudentInteractionEvent::CATEGORY_FEEDBACK) {
            $canonical = StudentInteractionEvent::FEEDBACK_TYPE_LABELS[$type] ?? ucfirst($type);
            $label = TrackingExportContext::FEEDBACK_TYPES[$canonical] ?? $canonical;
            $qid = (int) ($ev['question_id'] ?? 0);
            $qLabel = ($target && $qid > 0 && isset($target['questionLabels'][$qid]))
                ? $target['questionLabels'][$qid]
                : ($qid > 0 ? 'Q#' . $qid : 'Ejercicio');
            $secs = (int) ($ev['duration_seconds'] ?? 0);

            return [
                'FEEDBACK',
                'FEEDBACK ' . mb_strtoupper($type),
                "{$label} ({$qLabel})",
                $this->context->formatSeconds($secs),
            ];
        }

        // Categoría EXERCISE (check, try_again, reset)
        if ($type === 'reset') {
            return ['EJERCICIO', 'RESET', 'Reinicio de respuestas del ejercicio', ''];
        }

        $actionLabel = $type === 'try_again' ? self::INTERACTION_TRY_AGAIN : self::INTERACTION_CHECK;
        $detail = '';
        $duration = '';

        if ($linkedAttempt !== null && $target !== null) {
            $selections = $this->formatQuestionSelections($target, $linkedAttempt['responses']);
            $scorePrefix = $linkedAttempt['isGradable']
                ? sprintf('Buenas: %d, Malas: %d', $linkedAttempt['correct'], $linkedAttempt['wrong'])
                : '';
            $detail = $scorePrefix !== '' && $selections !== ''
                ? "{$scorePrefix} | {$selections}"
                : ($selections !== '' ? $selections : $scorePrefix);
            $duration = $this->context->formatSeconds($linkedAttempt['seconds']);
        }

        return ['EJERCICIO', $actionLabel, $detail, $duration];
    }

    protected function resolveEventUnitId(array $ev, array $targets): ?int
    {
        $unitId = (int) ($ev['unit_id'] ?? 0);
        if ($unitId > 0) {
            return $unitId;
        }

        $tid = (int) ($ev['tracking_id'] ?? 0);
        if ($tid > 0 && isset($this->trackingUnitById[$tid])) {
            return $this->trackingUnitById[$tid];
        }

        $exId = (int) ($ev['exercise_id'] ?? 0);
        if ($exId > 0 && isset($targets[$exId])) {
            return (int) $targets[$exId]['unit_id'];
        }

        return null;
    }

    /**
     * @param  array<string,mixed>  $types
     * @return array<string,mixed>
     */
    protected function sortFeedbackTypes(array $types): array
    {
        $order = array_flip(self::CANONICAL_FEEDBACK_ORDER);
        uksort($types, fn ($a, $b) => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX) ?: strcmp($a, $b));

        return $types;
    }

    /**
     * @return string[]
     */
    public function notes(): array
    {
        return [
            'Pestaña "' . self::SHEET_BY_UNIT_ATTEMPT . '": cada fila representa el INTENTO n de un estudiante dentro de una UNIDAD concreta (U1, U2, ...).',
            'Bloque VIDEO DE LA UNIDAD: contabiliza los clics ejecutados por el estudiante en el reproductor del dashboard (PLAY, PAUSE, STOP, REWIND, FORWARD) asociados a ese intento de la unidad, más su detalle cronológico.',
            'INTERACCION: distingue el primer envío (CHECK), los reintentos (TRY AGAIN) y los casos donde el estudiante reinició respuestas sin enviar intento (SOLO RESET).',
            'CLICS TRY AGAIN y CLICS RESET: cantidad de veces que el estudiante pulsó "Try again" y "Reset" en ese intento del ejercicio.',
            'SELECCION POR PREGUNTA: opción o texto ingresado por el estudiante en cada pregunta del ejercicio (P1, P2, ...), marcando "(sin respuesta)" o "(vacío)" cuando no contestó.',
            'BUENAS / MALAS: respuestas correctas e incorrectas en ejercicios autoevaluables (en Dictation Cloze se contabilizan por espacio a completar).',
            'TIEMPO DIRECTIVE / EXPLANATORY / ELABORATIVE / KNOWLEDGE / TOTAL FEEDBACK: tiempo real de interacción (MM:SS) con cada tipo de feedback abierto tras el intento, incluyendo aperturas posteriores al último envío.',
            'Pestaña "' . self::SHEET_EVENT_STREAM . '": bitácora cronológica segundo a segundo de todos los clics de video, envíos (Check / Try again), Resets y sesiones de Feedback.',
        ];
    }

    // -----------------------------------------------------------------
    // Carga e indexación de datos
    // -----------------------------------------------------------------

    /**
     * Todos los ejercicios interactivos de las unidades asignadas al grupo, en orden de currículum.
     *
     * @return array<int,array<string,mixed>>
     */
    public function targets(): array
    {
        if ($this->targets !== null) {
            return $this->targets;
        }

        $targets = [];

        foreach ($this->context->exerciseRows() as $row) {
            /** @var Exercise $exercise */
            $exercise = $row['exercise'];
            if (! $this->context->countsTowardsCompletion($exercise)) {
                continue;
            }

            /** @var Unit $unit */
            $unit = $row['unit'];
            $unitLabel = $this->context->unitShortLabel($unit);
            $exerciseTitle = $this->context->exerciseTitle($exercise);
            $stageName = $this->context->stageFullName($row['section']);

            $targets[$exercise->id] = [
                'exercise' => $exercise,
                'unit' => $unit,
                'unit_id' => (int) $unit->id,
                'unit_label' => $unitLabel,
                'stage_name' => $stageName,
                'label' => $unitLabel . ' · ' . $exerciseTitle,
                'title' => $unitLabel . ' · ' . $exerciseTitle . ' (' . $stageName . ')',
                'questionLabels' => $this->questionLabels($exercise->questions),
            ];
        }

        return $this->targets = $targets;
    }

    /**
     * @return array<int,string>
     */
    protected function questionLabels(Collection $questions): array
    {
        $labels = [];
        foreach ($questions->values() as $index => $question) {
            $labels[(int) $question->id] = 'P' . ($index + 1);
        }

        return $labels;
    }

    /**
     * @return array<int,array<int,array<int,array<string,mixed>>>>
     */
    protected function attempts(): array
    {
        if ($this->attempts !== null) {
            return $this->attempts;
        }

        $targets = $this->targets();
        $index = [];

        if (! empty($targets) && ! empty($this->userIds)) {
            Tracking::select([
                'id',
                'user_id',
                'exercise_id',
                'unit_id',
                'intent_number',
                'submit_action',
                'reset_count',
                'created_at',
                'time_spent_in_seconds',
                'correct_answers',
                'wrong_answers',
            ])
                ->with([
                    'feedbackUsage:id,tracking_id,question_id,feedback_type,open_count,time_spent_seconds',
                    'userResponses:id,tracking_id,question_id,response',
                ])
                ->whereIn('user_id', $this->userIds)
                ->whereIn('exercise_id', array_keys($targets))
                ->orderBy('created_at')
                ->orderBy('id')
                ->chunk(500, function ($trackings) use (&$index, $targets) {
                    foreach ($trackings as $tracking) {
                        $exId = (int) $tracking->exercise_id;
                        $uid = (int) $tracking->user_id;
                        $target = $targets[$exId];
                        $summary = $this->summarize($tracking, $target['exercise']);

                        $index[$uid][$exId][] = $summary;
                        $rank = count($index[$uid][$exId]);
                        $this->trackingRankById[(int) $tracking->id] = $rank;
                        $this->trackingUnitById[(int) $tracking->id] = (int) ($tracking->unit_id ?: $target['unit_id']);
                    }
                });
        }

        return $this->attempts = $index;
    }

    /**
     * @return array<int,array<int,array<string,mixed>>>
     */
    protected function eventsByUser(): array
    {
        if ($this->eventsByUser !== null) {
            return $this->eventsByUser;
        }

        // Asegurar que trackingRankById esté poblado primero
        $this->attempts();

        $index = [];

        if (! empty($this->userIds)) {
            StudentInteractionEvent::select([
                'id',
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
                'occurred_at',
            ])
                ->whereIn('user_id', $this->userIds)
                ->orderBy('occurred_at')
                ->orderBy('id')
                ->chunk(1000, function ($events) use (&$index) {
                    foreach ($events as $event) {
                        $uid = (int) $event->user_id;
                        $tid = $event->tracking_id ? (int) $event->tracking_id : null;
                        $cat = (string) $event->event_category;
                        $type = (string) $event->event_type;

                        if ($tid !== null && $cat === StudentInteractionEvent::CATEGORY_FEEDBACK) {
                            $this->hasDirectFeedbackEvents[$tid] = true;
                        }
                        if ($tid !== null && $cat === StudentInteractionEvent::CATEGORY_EXERCISE && in_array($type, ['check', 'try_again'], true)) {
                            $this->explicitSubmitEventByTracking[$tid] = $type;
                        }

                        $index[$uid][] = [
                            'id' => (int) $event->id,
                            'unit_id' => (int) $event->unit_id,
                            'exercise_id' => $event->exercise_id ? (int) $event->exercise_id : null,
                            'question_id' => $event->question_id ? (int) $event->question_id : null,
                            'tracking_id' => $tid,
                            'attempt_number' => (int) $event->attempt_number,
                            'category' => $cat,
                            'type' => $type,
                            'duration_seconds' => $event->duration_seconds !== null ? (int) $event->duration_seconds : null,
                            'video_time_from' => $event->video_time_from !== null ? (float) $event->video_time_from : null,
                            'video_time_to' => $event->video_time_to !== null ? (float) $event->video_time_to : null,
                            'occurred_at' => $event->occurred_at,
                        ];
                    }
                });
        }

        return $this->eventsByUser = $index;
    }

    /**
     * @return array<string,mixed>
     */
    protected function summarize(Tracking $tracking, Exercise $exercise): array
    {
        $isGradable = $this->isGradableForTimeline($exercise);
        $correct = (int) $tracking->correct_answers;
        $wrong = (int) $tracking->wrong_answers;

        if ($isGradable && $correct === 0 && $wrong === 0 && $tracking->userResponses->isNotEmpty()) {
            [$correct, $wrong] = $this->gradeResponses($exercise, $tracking->userResponses);
        }

        $feedback = [];
        $totalFeedbackSeconds = 0;

        foreach ($tracking->feedbackUsage as $usage) {
            $questionId = $usage->question_id !== null ? (int) $usage->question_id : 0;
            $type = (string) $usage->feedback_type;
            $count = (int) $usage->open_count;
            $secs = (int) ($usage->time_spent_seconds ?? 0);

            $feedback[$questionId][$type]['count'] = ($feedback[$questionId][$type]['count'] ?? 0) + $count;
            $feedback[$questionId][$type]['seconds'] = ($feedback[$questionId][$type]['seconds'] ?? 0) + $secs;
            $totalFeedbackSeconds += $secs;
        }

        $responses = [];
        foreach ($tracking->userResponses as $resp) {
            $responses[(int) $resp->question_id][] = (string) $resp->response;
        }

        return [
            'id' => (int) $tracking->id,
            'createdAt' => $tracking->created_at,
            'seconds' => (int) $tracking->time_spent_in_seconds,
            'submitAction' => strtolower(trim((string) ($tracking->submit_action ?: 'check'))),
            'resetCount' => (int) ($tracking->reset_count ?? 0),
            'isGradable' => $isGradable,
            'correct' => $correct,
            'wrong' => $wrong,
            'responses' => $responses,
            'feedback' => $feedback,
            'totalFeedbackSeconds' => $totalFeedbackSeconds,
        ];
    }

    protected function isGradableForTimeline(Exercise $exercise): bool
    {
        if ((int) $exercise->exercise_type_id === self::DICTATION_CLOZE_TYPE_ID) {
            return true;
        }

        return $this->context->isGradableComprehension($exercise);
    }

    /**
     * @return array{0:int,1:int}
     */
    protected function gradeResponses(Exercise $exercise, Collection $responses): array
    {
        $byQuestion = $responses->keyBy(fn ($response) => (int) $response->question_id);
        $correct = 0;
        $wrong = 0;

        foreach ($exercise->questions as $question) {
            /** @var Question $question */
            $response = $byQuestion->get((int) $question->id);

            if ((int) $exercise->exercise_type_id === self::DICTATION_CLOZE_TYPE_ID
                && trim((string) $exercise->subtype) === self::DICTATION_CLOZE_SUBTYPE) {
                $answer = (string) $question->answer;
                foreach (explode(',', (string) optional($response)->response) as $gap) {
                    if ($gap !== '' && str_contains($answer, $gap)) {
                        $correct++;
                    } else {
                        $wrong++;
                    }
                }
                continue;
            }

            if (! $this->context->isGradableQuestion($exercise, $question)) {
                continue;
            }

            if ($response !== null && $this->context->isResponseCorrect($exercise, $question, (string) $response->response)) {
                $correct++;
            } else {
                $wrong++;
            }
        }

        return [$correct, $wrong];
    }

    // -----------------------------------------------------------------
    // Utilidades
    // -----------------------------------------------------------------

    protected function studentName(User $user): string
    {
        return mb_strtoupper(trim((string) $user->name));
    }

    protected function headerStyle(?string $color): Style
    {
        $style = (new Style())->setFontBold();

        return $color !== null ? $style->setBackgroundColor($color) : $style;
    }

    private function cellValue($value)
    {
        if (! is_string($value)) {
            return $value;
        }

        if (preg_match('/^-?(0|[1-9]\d*)(\.\d+)?$/', $value) && strlen($value) <= 15) {
            return str_contains($value, '.') ? (float) $value : (int) $value;
        }

        return mb_strlen($value) > self::MAX_CELL_LENGTH
            ? mb_substr($value, 0, self::MAX_CELL_LENGTH)
            : $value;
    }
}
