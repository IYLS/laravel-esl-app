<?php

namespace App\Exports\Sheets;

use App\Exports\TrackingExportContext;
use App\Models\User;

/**
 * Tiempo total que el estudiante interactuó con cada tipo de feedback en cada unidad.
 */
class FeedbackTimeSheet extends StudentMatrixSheet
{
    /** @var array<string,array<string,int>> */
    private array $cache = [];

    public function title(): string
    {
        return 'Feedback (time)';
    }

    protected function columns(): array
    {
        $columns = [];

        foreach ($this->context->units() as $unit) {
            $exerciseIds = $unit->sections
                ->flatMap(fn ($section) => $section->exercises->pluck('id'))
                ->all();

            foreach (TrackingExportContext::FEEDBACK_TYPES as $type => $label) {
                $columns[] = [
                    'heading' => sprintf('%s: Feedback Time: %s', $this->context->unitShortLabel($unit), $label),
                    'type' => $type,
                    'unit_id' => $unit->id,
                    'exercise_ids' => $exerciseIds,
                ];
            }
        }

        return $columns;
    }

    protected function value(User $user, array $column)
    {
        $key = $user->id . ':' . $column['unit_id'];

        if (! isset($this->cache[$key])) {
            $this->cache[$key] = $this->context->feedbackTimeTotals((int) $user->id, $column['exercise_ids']);
        }

        return $this->context->formatSeconds($this->cache[$key][$column['type']] ?? 0);
    }
}
