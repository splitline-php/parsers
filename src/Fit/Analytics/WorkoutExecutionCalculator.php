<?php

declare(strict_types=1);

namespace Splitline\Parsers\Fit\Analytics;

use Splitline\Core\Data\ActivityStreamData;

/**
 * Timestamp-aware structured workout execution & target compliance calculator.
 *
 * @phpstan-import-type FitRecord from ActivityStreamData
 * @phpstan-import-type FitLap from ActivityStreamData
 * @phpstan-import-type FitWorkoutInterval from ActivityStreamData
 * @phpstan-import-type FitEvent from ActivityStreamData
 * @phpstan-import-type FitWorkoutExecutionStep from ActivityStreamData
 * @phpstan-import-type FitWorkoutExecution from ActivityStreamData
 *
 * @phpstan-type PlannedWorkoutStep array{
 *     step_index: int,
 *     intensity: ?string,
 *     duration_type: ?string,
 *     duration_value: float|int|null,
 *     target_type: 'speed'|'heart_rate'|'power'|'cadence'|'open'|null,
 *     target_low: float|int|null,
 *     target_high: float|int|null,
 *     repeat_from_step: ?int,
 *     repeat_count: ?int
 * }
 */
final class WorkoutExecutionCalculator
{
    private const int MAX_EXPANDED_WORKOUT_STEPS = 200;

    private const float MAX_SAMPLE_DT_SECONDS = 10.0;

    /**
     * Build sorted timer pause windows [pauseStart, resumeTime] from normalized activity events.
     *
     * @param  list<FitEvent>  $events
     * @return list<array{0: float, 1: float}>
     */
    public static function buildPauseWindows(array $events): array
    {
        $windows = [];
        $pauseStart = null;

        foreach ($events as $event) {
            if ($event['type'] === 'pause' && $pauseStart === null) {
                $pauseStart = $event['time'];
            } elseif ($event['type'] === 'resume' && $pauseStart !== null) {
                if ($event['time'] > $pauseStart) {
                    $windows[] = [$pauseStart, $event['time']];
                }

                $pauseStart = null;
            }
        }

        return $windows;
    }

    /**
     * Compute timestamp-aware structured workout execution & target compliance.
     *
     * @param  list<array{0: float, 1: float}>  $pauseWindows
     * @return FitWorkoutExecution
     */
    public function compute(FitSensorAnalyticsInput $input, array $pauseWindows = []): array
    {
        $workoutMeta = $input->workoutMeta;
        $workoutIntervals = $input->workoutIntervals;
        $laps = $input->laps;
        $events = $input->events;
        $records = $input->records;
        $sessionMetadata = $input->sessionMetadata;

        $rawPlannedSteps = $this->extractPlannedWorkoutSteps($workoutMeta);

        /** @var array<int, PlannedWorkoutStep> $stepsByIndex */
        $stepsByIndex = [];
        foreach ($rawPlannedSteps as $step) {
            if (! str_starts_with($step['duration_type'] ?? '', 'repeat_until_')) {
                $stepsByIndex[$step['step_index']] = $step;
            }
        }

        $expandedSteps = $this->expandPlannedWorkoutSteps($rawPlannedSteps);
        $lapWindows = $this->buildLapWindows($laps);

        /** @var list<array{interval: ?FitWorkoutInterval, lap: ?FitLap, intensity: string, start_time: float, end_time: float, duration_seconds: float, distance_meters: ?float}> $segments */
        $segments = [];

        if ($workoutIntervals !== []) {
            foreach ($workoutIntervals as $interval) {
                $segments[] = [
                    'interval' => $interval,
                    'lap' => null,
                    'intensity' => $interval['type'],
                    'start_time' => $interval['start_time'],
                    'end_time' => $interval['end_time'],
                    'duration_seconds' => $interval['duration_seconds'],
                    'distance_meters' => $interval['distance_meters'],
                ];
            }
        } else {
            $hasIndexedLaps = false;

            foreach ($laps as $lap) {
                if (isset($lap['wkt_step_index'])) {
                    $hasIndexedLaps = true;

                    break;
                }
            }

            $useLapFallback = $laps !== [] && (
                (count($stepsByIndex) > 1 && ($hasIndexedLaps || count($laps) > 1))
                || ($stepsByIndex === [] && $hasIndexedLaps)
            );

            if ($useLapFallback) {
                $cursor = 0.0;

                foreach ($laps as $lap) {
                    $start = $lap['start_time'] ?? $cursor;
                    $elapsed = max(0.0, $lap['elapsed_seconds'] ?? $lap['duration_seconds'] ?? 0.0);
                    $end = $start + $elapsed;

                    if ($elapsed > 0.0) {
                        $segments[] = [
                            'interval' => null,
                            'lap' => $lap,
                            'intensity' => $lap['intensity'] ?? 'active',
                            'start_time' => $start,
                            'end_time' => $end,
                            'duration_seconds' => $lap['duration_seconds'] ?? $elapsed,
                            'distance_meters' => $lap['distance_meters'],
                        ];
                    }

                    $cursor = $end;
                }
            } elseif (count($stepsByIndex) === 1) {
                $onlyStep = reset($stepsByIndex);
                $startTime = $records !== [] ? $records[0]['time'] : 0.0;
                $endTime = $records !== [] ? $records[count($records) - 1]['time'] : 0.0;

                if ($endTime <= $startTime) {
                    $fallbackDuration = $this->resolveFallbackActivityDuration($records, $laps, $sessionMetadata);
                    $endTime = round($startTime + $fallbackDuration, 2);
                }

                if ($records !== [] || $endTime > $startTime) {
                    $durationSeconds = isset($sessionMetadata['total_timer_time'])
                        && (is_float($sessionMetadata['total_timer_time']) || is_int($sessionMetadata['total_timer_time']))
                        && $sessionMetadata['total_timer_time'] > 0
                        ? round((float) $sessionMetadata['total_timer_time'], 2)
                        : round(max(0.0, $endTime - $startTime), 2);

                    $segments[] = [
                        'interval' => null,
                        'lap' => null,
                        'intensity' => $onlyStep['intensity'] ?? 'active',
                        'start_time' => $startTime,
                        'end_time' => $endTime,
                        'duration_seconds' => $durationSeconds,
                        'distance_meters' => null,
                    ];
                }
            }
        }

        /** @var list<FitWorkoutExecutionStep> $executedSteps */
        $executedSteps = [];
        $expandedCursor = 0;

        $totalIn = 0.0;
        $totalBelow = 0.0;
        $totalAbove = 0.0;
        $totalTargeted = 0.0;
        $segmentCount = count($segments);

        foreach ($segments as $idx => $segment) {
            $interval = $segment['interval'];
            $lap = $segment['lap'];
            $startTime = $segment['start_time'];
            $endTime = $segment['end_time'];

            $endExclusive = $idx + 1 < $segmentCount && $segments[$idx + 1]['start_time'] <= $endTime;

            $lapWktStepIndex = $lap !== null
                ? ($lap['wkt_step_index'] ?? null)
                : $this->matchOverlappingLapStepIndex($lapWindows, $startTime, $endTime);

            $plannedStep = null;

            if ($lapWktStepIndex !== null && isset($stepsByIndex[$lapWktStepIndex])) {
                $plannedStep = $stepsByIndex[$lapWktStepIndex];

                for ($scan = $expandedCursor; $scan < count($expandedSteps); $scan++) {
                    if ($expandedSteps[$scan]['step_index'] === $lapWktStepIndex) {
                        $expandedCursor = $scan + 1;

                        break;
                    }
                }
            } else {
                $plannedStep = $this->matchFallbackPlannedStep(
                    $segment['intensity'],
                    $expandedSteps,
                    $expandedCursor,
                );
            }

            $wktStepIndex = $plannedStep !== null ? $plannedStep['step_index'] : $lapWktStepIndex;
            $plannedDuration = ($plannedStep !== null && $plannedStep['duration_type'] === 'time' && $plannedStep['duration_value'] !== null)
                ? round((float) $plannedStep['duration_value'], 1)
                : null;
            $targetType = $plannedStep !== null ? $plannedStep['target_type'] : null;
            $targetLow = $plannedStep !== null ? $plannedStep['target_low'] : null;
            $targetHigh = $plannedStep !== null ? $plannedStep['target_high'] : null;

            $hasTargetRange = $targetType !== null
                && $targetType !== 'open'
                && $targetLow !== null
                && $targetHigh !== null;

            $eval = $this->evaluateStepRecords(
                $records,
                $startTime,
                $endTime,
                $hasTargetRange ? $targetType : null,
                $hasTargetRange ? (float) $targetLow : null,
                $hasTargetRange ? (float) $targetHigh : null,
                $pauseWindows,
                $endExclusive,
            );

            $distanceMeters = $segment['distance_meters']
                ?? $eval['distance_meters']
                ?? (isset($sessionMetadata['total_distance']) && (is_float($sessionMetadata['total_distance']) || is_int($sessionMetadata['total_distance'])) && $segmentCount === 1
                    ? round((float) $sessionMetadata['total_distance'], 2)
                    : 0.0);

            $actualAvgSpeed = $interval['avg_speed'] ?? $lap['avg_speed'] ?? $eval['avg_speed'];
            $actualMaxSpeed = $interval['max_speed'] ?? $lap['max_speed'] ?? $eval['max_speed'];
            $actualGapSecondsPerKm = $interval['gap_seconds_per_km'] ?? $lap['gap_seconds_per_km'] ?? $eval['gap_seconds_per_km'];
            $actualAvgHr = $interval['avg_hr'] ?? $lap['avg_hr'] ?? $eval['avg_hr'];
            $actualMaxHr = $interval['max_hr'] ?? $lap['max_hr'] ?? $eval['max_hr'];
            $actualAvgPower = $interval['avg_power'] ?? $lap['avg_power'] ?? $eval['avg_power'];
            $actualMaxPower = $interval['max_power'] ?? $lap['max_power'] ?? $eval['max_power'];
            $actualAvgCadence = $interval['avg_cadence'] ?? $lap['avg_cadence'] ?? $eval['avg_cadence'];
            $actualGct = $interval['avg_ground_contact_time'] ?? $lap['avg_ground_contact_time'] ?? $eval['gct'];
            $actualStrideLength = $interval['avg_stride_length'] ?? $lap['avg_stride_length'] ?? $eval['stride_length'];
            $actualVerticalRatio = $interval['avg_vertical_ratio'] ?? $lap['avg_vertical_ratio'] ?? $eval['vertical_ratio'];

            $inTargetPct = null;
            $belowTargetPct = null;
            $aboveTargetPct = null;

            if ($hasTargetRange && $eval['valid_seconds'] > 0.0) {
                $inTargetPct = round(($eval['in_seconds'] / $eval['valid_seconds']) * 100.0, 1);
                $belowTargetPct = round(($eval['below_seconds'] / $eval['valid_seconds']) * 100.0, 1);
                $aboveTargetPct = round(($eval['above_seconds'] / $eval['valid_seconds']) * 100.0, 1);

                $totalIn += $eval['in_seconds'];
                $totalBelow += $eval['below_seconds'];
                $totalAbove += $eval['above_seconds'];
                $totalTargeted += $eval['valid_seconds'];
            }

            $actualMetricAvg = match ($targetType) {
                'speed' => $actualAvgSpeed,
                'heart_rate' => $actualAvgHr !== null ? (float) $actualAvgHr : null,
                'power' => $actualAvgPower !== null ? (float) $actualAvgPower : null,
                'cadence' => $actualAvgCadence !== null ? (float) $actualAvgCadence : null,
                default => null,
            };

            $status = $this->resolveStepStatus(
                $hasTargetRange,
                $targetLow !== null ? (float) $targetLow : null,
                $targetHigh !== null ? (float) $targetHigh : null,
                $inTargetPct,
                $belowTargetPct,
                $aboveTargetPct,
                $actualMetricAvg,
            );

            $executedSteps[] = [
                'step_number' => $idx + 1,
                'wkt_step_index' => $wktStepIndex,
                'intensity' => $segment['intensity'],
                'start_time' => $startTime,
                'end_time' => $endTime,
                'planned_duration_seconds' => $plannedDuration,
                'actual_duration_seconds' => round($segment['duration_seconds'], 2),
                'distance_meters' => round($distanceMeters, 2),
                'target_type' => $targetType,
                'target_low' => $targetLow,
                'target_high' => $targetHigh,
                'actual_avg_speed' => $actualAvgSpeed,
                'actual_max_speed' => $actualMaxSpeed,
                'actual_gap_seconds_per_km' => $actualGapSecondsPerKm,
                'actual_avg_hr' => $actualAvgHr,
                'actual_max_hr' => $actualMaxHr,
                'actual_avg_power' => $actualAvgPower,
                'actual_max_power' => $actualMaxPower,
                'actual_avg_cadence' => $actualAvgCadence,
                'actual_gct' => $actualGct,
                'actual_stride_length' => $actualStrideLength,
                'actual_vertical_ratio' => $actualVerticalRatio,
                'in_target_pct' => $inTargetPct,
                'below_target_pct' => $belowTargetPct,
                'above_target_pct' => $aboveTargetPct,
                'status' => $status,
                'hr_recovery_30s' => $interval['hr_recovery_30s'] ?? null,
                'hr_recovery_60s' => $interval['hr_recovery_60s'] ?? null,
            ];
        }

        $workoutName = isset($workoutMeta['name']) && is_string($workoutMeta['name']) && trim($workoutMeta['name']) !== ''
            ? trim($workoutMeta['name'])
            : null;

        $rawDescription = $workoutMeta['description'] ?? $workoutMeta['target_label'] ?? null;
        $description = is_string($rawDescription) && trim($rawDescription) !== ''
            ? trim($rawDescription)
            : null;

        $plannedDurationSeconds = null;
        if (isset($workoutMeta['duration_seconds']) && (is_float($workoutMeta['duration_seconds']) || is_int($workoutMeta['duration_seconds'])) && $workoutMeta['duration_seconds'] > 0) {
            $plannedDurationSeconds = round((float) $workoutMeta['duration_seconds'], 1);
        } elseif ($expandedSteps !== []) {
            $sumPlanned = 0.0;
            foreach ($expandedSteps as $step) {
                if ($step['duration_type'] === 'time' && $step['duration_value'] !== null && $step['duration_value'] > 0) {
                    $sumPlanned += (float) $step['duration_value'];
                }
            }

            if ($sumPlanned > 0.0) {
                $plannedDurationSeconds = round($sumPlanned, 1);
            }
        }

        if (isset($sessionMetadata['total_timer_time']) && (is_float($sessionMetadata['total_timer_time']) || is_int($sessionMetadata['total_timer_time'])) && $sessionMetadata['total_timer_time'] > 0) {
            $actualDurationSeconds = round((float) $sessionMetadata['total_timer_time'], 1);
        } elseif ($executedSteps !== []) {
            $sumActual = 0.0;
            foreach ($executedSteps as $step) {
                $sumActual += $step['actual_duration_seconds'];
            }
            $actualDurationSeconds = round($sumActual, 1);
        } else {
            $actualDurationSeconds = round($this->resolveFallbackActivityDuration($records, $laps, $sessionMetadata), 1);
        }

        $speedAlertCount = 0;
        foreach ($events as $event) {
            if ($event['type'] === 'speed_alert' && ($event['event_type'] ?? null) === 'start') {
                $speedAlertCount++;
            }
        }

        return [
            'workout_name' => $workoutName,
            'description' => $description,
            'planned_duration_seconds' => $plannedDurationSeconds,
            'actual_duration_seconds' => $actualDurationSeconds,
            'primary_target_type' => $this->resolvePrimaryTargetType($executedSteps, $stepsByIndex, $workoutMeta),
            'overall_in_target_pct' => $totalTargeted > 0.0 ? round(($totalIn / $totalTargeted) * 100.0, 1) : null,
            'overall_below_target_pct' => $totalTargeted > 0.0 ? round(($totalBelow / $totalTargeted) * 100.0, 1) : null,
            'overall_above_target_pct' => $totalTargeted > 0.0 ? round(($totalAbove / $totalTargeted) * 100.0, 1) : null,
            'in_target_seconds' => (int) round($totalIn),
            'targeted_seconds' => (int) round($totalTargeted),
            'speed_alert_count' => $speedAlertCount,
            'steps' => $executedSteps,
        ];
    }

    /**
     * Normalize raw workout_meta['steps'] into typed planned workout steps.
     *
     * @param  array<string, mixed>|null  $workoutMeta
     * @return list<PlannedWorkoutStep>
     */
    private function extractPlannedWorkoutSteps(?array $workoutMeta): array
    {
        if ($workoutMeta === null || ! isset($workoutMeta['steps']) || ! is_array($workoutMeta['steps'])) {
            return [];
        }

        /** @var list<PlannedWorkoutStep> $steps */
        $steps = [];

        foreach ($workoutMeta['steps'] as $idx => $rawStep) {
            if (! is_array($rawStep)) {
                continue;
            }

            $stepIndex = isset($rawStep['step_index']) && is_int($rawStep['step_index'])
                ? $rawStep['step_index']
                : (is_int($idx) ? $idx : count($steps));

            $durationValue = isset($rawStep['duration_value']) && (is_int($rawStep['duration_value']) || is_float($rawStep['duration_value']))
                ? $rawStep['duration_value']
                : null;

            $targetLow = isset($rawStep['target_low']) && (is_int($rawStep['target_low']) || is_float($rawStep['target_low']))
                ? $rawStep['target_low']
                : null;

            $targetHigh = isset($rawStep['target_high']) && (is_int($rawStep['target_high']) || is_float($rawStep['target_high']))
                ? $rawStep['target_high']
                : null;

            $steps[] = [
                'step_index' => $stepIndex,
                'intensity' => isset($rawStep['intensity']) && is_string($rawStep['intensity']) ? $rawStep['intensity'] : null,
                'duration_type' => isset($rawStep['duration_type']) && is_string($rawStep['duration_type']) ? $rawStep['duration_type'] : null,
                'duration_value' => $durationValue,
                'target_type' => $this->normalizeTargetType($rawStep['target_type'] ?? null),
                'target_low' => $targetLow,
                'target_high' => $targetHigh,
                'repeat_from_step' => isset($rawStep['repeat_from_step']) && is_int($rawStep['repeat_from_step']) ? $rawStep['repeat_from_step'] : null,
                'repeat_count' => isset($rawStep['repeat_count']) && is_int($rawStep['repeat_count']) ? $rawStep['repeat_count'] : null,
            ];
        }

        usort(
            $steps,
            static fn (array $a, array $b): int => $a['step_index'] <=> $b['step_index'],
        );

        return $steps;
    }

    /**
     * Expand planned MSG 27 steps including nested repeat_until_steps_cmplt loops (capped at 200 steps).
     *
     * @param  list<PlannedWorkoutStep>  $steps
     * @return list<PlannedWorkoutStep>
     */
    private function expandPlannedWorkoutSteps(array $steps): array
    {
        $count = count($steps);

        if ($count === 0) {
            return [];
        }

        /** @var array<int, int> $indexToPos */
        $indexToPos = [];
        foreach ($steps as $pos => $step) {
            $indexToPos[$step['step_index']] = $pos;
        }

        /** @var list<PlannedWorkoutStep> $expanded */
        $expanded = [];

        /** @var array<int, int> $remainingRepeats */
        $remainingRepeats = [];

        $cursor = 0;
        $iterations = 0;
        $maxIterations = self::MAX_EXPANDED_WORKOUT_STEPS * 5;

        while ($cursor < $count && count($expanded) < self::MAX_EXPANDED_WORKOUT_STEPS && $iterations < $maxIterations) {
            $iterations++;
            $step = $steps[$cursor];

            if ($step['duration_type'] !== 'repeat_until_steps_cmplt') {
                // Condition-based repeats (until time/distance/HR/power) have no fixed count: play the block once.
                if (! str_starts_with($step['duration_type'] ?? '', 'repeat_until_')) {
                    $expanded[] = $step;
                }

                $cursor++;

                continue;
            }

            $targetStepIndex = $step['repeat_from_step']
                ?? ($step['duration_value'] !== null ? (int) round((float) $step['duration_value']) : null);
            $repeatCount = $step['repeat_count'] ?? 1;

            if (
                $targetStepIndex === null
                || ! isset($indexToPos[$targetStepIndex])
                || $indexToPos[$targetStepIndex] >= $cursor
                || $repeatCount <= 1
            ) {
                $cursor++;

                continue;
            }

            $targetPos = $indexToPos[$targetStepIndex];

            if (! isset($remainingRepeats[$cursor])) {
                $remainingRepeats[$cursor] = min(self::MAX_EXPANDED_WORKOUT_STEPS, $repeatCount - 1);
            }

            if ($remainingRepeats[$cursor] > 0) {
                $remainingRepeats[$cursor]--;

                foreach (array_keys($remainingRepeats) as $innerPos) {
                    if ($innerPos >= $targetPos && $innerPos < $cursor) {
                        unset($remainingRepeats[$innerPos]);
                    }
                }

                $cursor = $targetPos;
            } else {
                unset($remainingRepeats[$cursor]);
                $cursor++;
            }
        }

        return $expanded;
    }

    /**
     * Build lap time windows from lap start_time, falling back to accumulated elapsed_seconds (or duration_seconds).
     *
     * @param  list<FitLap>  $laps
     * @return list<array{start: float, end: float, wkt_step_index: ?int}>
     */
    private function buildLapWindows(array $laps): array
    {
        $windows = [];
        $cursor = 0.0;

        foreach ($laps as $lap) {
            $start = $lap['start_time'] ?? $cursor;
            $duration = max(0.0, $lap['elapsed_seconds'] ?? $lap['duration_seconds'] ?? 0.0);
            $end = $start + $duration;

            if ($duration > 0.0) {
                $windows[] = [
                    'start' => $start,
                    'end' => $end,
                    'wkt_step_index' => $lap['wkt_step_index'] ?? null,
                ];
            }

            $cursor = $end;
        }

        return $windows;
    }

    /**
     * Match overlapping laps to resolve the dominant wkt_step_index.
     *
     * @param  list<array{start: float, end: float, wkt_step_index: ?int}>  $lapWindows
     */
    private function matchOverlappingLapStepIndex(array $lapWindows, float $startTime, float $endTime): ?int
    {
        if ($lapWindows === [] || $endTime <= $startTime) {
            return null;
        }

        /** @var array<int, float> $overlapByStep */
        $overlapByStep = [];

        foreach ($lapWindows as $window) {
            $overlap = min($endTime, $window['end']) - max($startTime, $window['start']);

            if ($overlap <= 0.0 || $window['wkt_step_index'] === null) {
                continue;
            }

            $wktIdx = $window['wkt_step_index'];
            $overlapByStep[$wktIdx] = ($overlapByStep[$wktIdx] ?? 0.0) + $overlap;
        }

        if ($overlapByStep === []) {
            return null;
        }

        arsort($overlapByStep);

        return array_key_first($overlapByStep);
    }

    /**
     * Fallback matching when laps do not provide wkt_step_index: align strictly in expanded plan order.
     * Once the expanded workout plan is exhausted, surplus intervals remain untargeted (null).
     *
     * @param  list<PlannedWorkoutStep>  $expandedSteps
     * @return PlannedWorkoutStep|null
     */
    private function matchFallbackPlannedStep(
        string $intervalType,
        array $expandedSteps,
        int &$expandedCursor,
    ): ?array {
        $expandedCount = count($expandedSteps);

        if ($expandedCount === 0 || $expandedCursor >= $expandedCount) {
            return null;
        }

        if ($expandedCount === 1) {
            $expandedCursor = 1;

            return $expandedSteps[0];
        }

        for ($i = $expandedCursor; $i < $expandedCount; $i++) {
            if ($this->intensitiesMatch($intervalType, $expandedSteps[$i]['intensity'])) {
                $expandedCursor = $i + 1;

                return $expandedSteps[$i];
            }
        }

        if ($expandedSteps[$expandedCursor]['intensity'] === null) {
            $matched = $expandedSteps[$expandedCursor];
            $expandedCursor++;

            return $matched;
        }

        return null;
    }

    private function intensitiesMatch(string $intervalType, ?string $stepIntensity): bool
    {
        if ($stepIntensity === null) {
            return false;
        }

        if ($intervalType === $stepIntensity) {
            return true;
        }

        return ($intervalType === 'active' && $stepIntensity === 'interval')
            || ($intervalType === 'interval' && $stepIntensity === 'active');
    }

    /**
     * Evaluate timestamp-weighted records inside [startTime, endTime] (or [startTime, endTime) when endExclusive)
     * for target compliance and fallback step metrics.
     *
     * @param  list<FitRecord>  $records
     * @param  'speed'|'heart_rate'|'power'|'cadence'|null  $targetType
     * @param  list<array{0: float, 1: float}>  $pauseWindows
     * @return array{
     *     below_seconds: float,
     *     in_seconds: float,
     *     above_seconds: float,
     *     valid_seconds: float,
     *     distance_meters: ?float,
     *     avg_speed: ?float,
     *     max_speed: ?float,
     *     gap_seconds_per_km: ?float,
     *     avg_hr: ?int,
     *     max_hr: ?int,
     *     avg_power: ?int,
     *     max_power: ?int,
     *     avg_cadence: ?int,
     *     gct: ?float,
     *     stride_length: ?float,
     *     vertical_ratio: ?float
     * }
     */
    private function evaluateStepRecords(
        array $records,
        float $startTime,
        float $endTime,
        ?string $targetType,
        ?float $targetLow,
        ?float $targetHigh,
        array $pauseWindows = [],
        bool $endExclusive = false,
    ): array {
        $belowSeconds = 0.0;
        $inSeconds = 0.0;
        $aboveSeconds = 0.0;
        $prevActiveTime = null;

        $firstDistance = null;
        $lastDistance = null;

        $speedSum = 0.0;
        $speedCount = 0;
        $maxSpeed = null;

        $gapSpeedSum = 0.0;
        $gapSpeedCount = 0;

        $hrSum = 0;
        $hrCount = 0;
        $maxHr = null;

        $powerSum = 0;
        $powerCount = 0;
        $maxPower = null;

        $cadenceSum = 0;
        $cadenceCount = 0;

        $gctSum = 0.0;
        $gctCount = 0;

        $strideSum = 0.0;
        $strideCount = 0;

        $vertRatioSum = 0.0;
        $vertRatioCount = 0;

        foreach ($records as $record) {
            $time = $record['time'];

            if ($time < $startTime || ($endExclusive ? $time >= $endTime : $time > $endTime)) {
                continue;
            }

            if ($pauseWindows !== []) {
                $isPaused = false;

                foreach ($pauseWindows as [$pauseStart, $pauseEnd]) {
                    if ($time > $pauseStart && $time < $pauseEnd) {
                        $isPaused = true;

                        break;
                    }
                }

                if ($isPaused) {
                    continue;
                }
            }

            $crossedPause = false;
            if ($prevActiveTime !== null && $pauseWindows !== []) {
                foreach ($pauseWindows as [$pauseStart, $pauseEnd]) {
                    if ($pauseStart < $time && $pauseEnd > $prevActiveTime) {
                        $crossedPause = true;

                        break;
                    }
                }
            }

            if ($prevActiveTime === null || $crossedPause) {
                $dt = 1.0;
            } else {
                $rawDt = $time - $prevActiveTime;
                $dt = $rawDt > 0.0 ? min(self::MAX_SAMPLE_DT_SECONDS, $rawDt) : 0.0;
            }

            $prevActiveTime = $time;

            if ($record['distance'] !== null) {
                if ($firstDistance === null) {
                    $firstDistance = $record['distance'];
                }

                $lastDistance = $record['distance'];
            }

            if ($record['speed'] !== null && $record['speed'] > 0.0) {
                $speedSum += $record['speed'];
                $speedCount++;
                $maxSpeed = $maxSpeed === null ? $record['speed'] : max($maxSpeed, $record['speed']);
            }

            if (isset($record['gap_speed']) && $record['gap_speed'] > 0.0) {
                $gapSpeedSum += $record['gap_speed'];
                $gapSpeedCount++;
            }

            if ($record['hr'] !== null && $record['hr'] > 0) {
                $hrSum += $record['hr'];
                $hrCount++;
                $maxHr = $maxHr === null ? $record['hr'] : max($maxHr, $record['hr']);
            }

            if ($record['power'] !== null) {
                $powerSum += $record['power'];
                $powerCount++;
                $maxPower = $maxPower === null ? $record['power'] : max($maxPower, $record['power']);
            }

            if ($record['cadence'] !== null && $record['cadence'] > 0) {
                $cadenceSum += $record['cadence'];
                $cadenceCount++;
            }

            if (isset($record['gct']) && $record['gct'] > 0.0) {
                $gctSum += $record['gct'];
                $gctCount++;
            }

            if (isset($record['stride_length']) && $record['stride_length'] > 0.0) {
                $strideSum += $record['stride_length'];
                $strideCount++;
            }

            if (isset($record['vertical_ratio']) && $record['vertical_ratio'] > 0.0) {
                $vertRatioSum += $record['vertical_ratio'];
                $vertRatioCount++;
            }

            if ($targetType === null || $targetLow === null || $targetHigh === null || $dt <= 0.0) {
                continue;
            }

            $sampleValue = match ($targetType) {
                'speed' => ($record['speed'] !== null && $record['speed'] > 0.0) ? $record['speed'] : null,
                'heart_rate' => ($record['hr'] !== null && $record['hr'] > 0) ? (float) $record['hr'] : null,
                'power' => $record['power'] !== null ? (float) $record['power'] : null,
                'cadence' => $record['cadence'] !== null ? (float) $record['cadence'] : null,
            };

            if ($sampleValue === null) {
                continue;
            }

            if ($sampleValue < $targetLow) {
                $belowSeconds += $dt;
            } elseif ($sampleValue > $targetHigh) {
                $aboveSeconds += $dt;
            } else {
                $inSeconds += $dt;
            }
        }

        $distanceMeters = ($firstDistance !== null && $lastDistance !== null)
            ? round(max(0.0, $lastDistance - $firstDistance), 2)
            : null;

        $gapSecondsPerKm = $gapSpeedCount > 0
            ? round(1000.0 / ($gapSpeedSum / $gapSpeedCount), 2)
            : null;

        return [
            'below_seconds' => $belowSeconds,
            'in_seconds' => $inSeconds,
            'above_seconds' => $aboveSeconds,
            'valid_seconds' => $belowSeconds + $inSeconds + $aboveSeconds,
            'distance_meters' => $distanceMeters,
            'avg_speed' => $speedCount > 0 ? round($speedSum / $speedCount, 3) : null,
            'max_speed' => $maxSpeed !== null ? round($maxSpeed, 3) : null,
            'gap_seconds_per_km' => $gapSecondsPerKm,
            'avg_hr' => $hrCount > 0 ? (int) round($hrSum / $hrCount) : null,
            'max_hr' => $maxHr,
            'avg_power' => $powerCount > 0 ? (int) round($powerSum / $powerCount) : null,
            'max_power' => $maxPower,
            'avg_cadence' => $cadenceCount > 0 ? (int) round($cadenceSum / $cadenceCount) : null,
            'gct' => $gctCount > 0 ? round($gctSum / $gctCount, 1) : null,
            'stride_length' => $strideCount > 0 ? round($strideSum / $strideCount, 3) : null,
            'vertical_ratio' => $vertRatioCount > 0 ? round($vertRatioSum / $vertRatioCount, 2) : null,
        ];
    }

    /**
     * @return 'open'|'on_target'|'above'|'below'
     */
    private function resolveStepStatus(
        bool $hasTargetRange,
        ?float $targetLow,
        ?float $targetHigh,
        ?float $inTargetPct,
        ?float $belowTargetPct,
        ?float $aboveTargetPct,
        ?float $actualAvg,
    ): string {
        if (! $hasTargetRange || $targetLow === null || $targetHigh === null) {
            return 'open';
        }

        if ($inTargetPct !== null) {
            if ($inTargetPct >= 60.0) {
                return 'on_target';
            }

            if ($aboveTargetPct !== null && $belowTargetPct !== null && $aboveTargetPct !== $belowTargetPct) {
                return $aboveTargetPct > $belowTargetPct ? 'above' : 'below';
            }

            if ($actualAvg !== null && $actualAvg > $targetHigh) {
                return 'above';
            }

            return 'below';
        }

        if ($actualAvg === null) {
            return 'open';
        }

        if ($actualAvg >= $targetLow && $actualAvg <= $targetHigh) {
            return 'on_target';
        }

        return $actualAvg > $targetHigh ? 'above' : 'below';
    }

    /**
     * Determine the dominant workout target metric across executed steps (or planned steps as fallback).
     *
     * @param  list<FitWorkoutExecutionStep>  $executedSteps
     * @param  array<int, PlannedWorkoutStep>  $stepsByIndex
     * @param  array<string, mixed>|null  $workoutMeta
     * @return 'speed'|'heart_rate'|'power'|'cadence'|null
     */
    private function resolvePrimaryTargetType(
        array $executedSteps,
        array $stepsByIndex,
        ?array $workoutMeta,
    ): ?string {
        /** @var array<'speed'|'heart_rate'|'power'|'cadence', float> $activeWeights */
        $activeWeights = [];

        /** @var array<'speed'|'heart_rate'|'power'|'cadence', float> $allWeights */
        $allWeights = [];

        foreach ($executedSteps as $step) {
            $type = $step['target_type'];

            if ($type === null || $type === 'open') {
                continue;
            }

            $weight = max(1.0, $step['actual_duration_seconds']);
            $allWeights[$type] = ($allWeights[$type] ?? 0.0) + $weight;

            if ($step['intensity'] === 'active' || $step['intensity'] === 'interval') {
                $activeWeights[$type] = ($activeWeights[$type] ?? 0.0) + $weight;
            }
        }

        if ($activeWeights !== []) {
            arsort($activeWeights);

            return array_key_first($activeWeights);
        }

        if ($allWeights !== []) {
            arsort($allWeights);

            return array_key_first($allWeights);
        }

        /** @var array<'speed'|'heart_rate'|'power'|'cadence', int> $plannedCounts */
        $plannedCounts = [];
        foreach ($stepsByIndex as $step) {
            $type = $step['target_type'];
            if ($type !== null && $type !== 'open') {
                $plannedCounts[$type] = ($plannedCounts[$type] ?? 0) + 1;
            }
        }

        if ($plannedCounts !== []) {
            arsort($plannedCounts);

            return array_key_first($plannedCounts);
        }

        if (isset($workoutMeta['target_hr_low'], $workoutMeta['target_hr_high'])) {
            return 'heart_rate';
        }

        return null;
    }

    /**
     * @param  list<FitRecord>  $records
     * @param  list<FitLap>  $laps
     * @param  array<string, mixed>  $sessionMetadata
     */
    private function resolveFallbackActivityDuration(
        array $records,
        array $laps,
        array $sessionMetadata,
    ): float {
        if (isset($sessionMetadata['total_timer_time']) && (is_float($sessionMetadata['total_timer_time']) || is_int($sessionMetadata['total_timer_time'])) && $sessionMetadata['total_timer_time'] > 0) {
            return (float) $sessionMetadata['total_timer_time'];
        }

        if (isset($sessionMetadata['total_elapsed_time']) && (is_float($sessionMetadata['total_elapsed_time']) || is_int($sessionMetadata['total_elapsed_time'])) && $sessionMetadata['total_elapsed_time'] > 0) {
            return (float) $sessionMetadata['total_elapsed_time'];
        }

        if ($records !== []) {
            return max(0.0, $records[count($records) - 1]['time'] - $records[0]['time']);
        }

        $lapTotal = 0.0;
        foreach ($laps as $lap) {
            $lapTotal += max(0.0, $lap['duration_seconds'] ?? $lap['elapsed_seconds'] ?? 0.0);
        }

        return $lapTotal;
    }

    /**
     * @return 'speed'|'heart_rate'|'power'|'cadence'|'open'|null
     */
    private function normalizeTargetType(mixed $value): ?string
    {
        return match ($value) {
            'speed', 'heart_rate', 'power', 'cadence', 'open' => $value,
            default => null,
        };
    }
}
