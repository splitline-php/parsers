<?php

declare(strict_types=1);

namespace Splitline\Parsers\Fit;

use Splitline\Core\Data\ActivityStreamData;
use Splitline\Parsers\Fit\Analytics\CyclingAnalyticsCalculator;
use Splitline\Parsers\Fit\Analytics\FitSensorAnalyticsInput;
use Splitline\Parsers\Fit\Analytics\RunningAnalyticsCalculator;
use Splitline\Parsers\Fit\Analytics\TerrainAndMtbAnalyticsCalculator;
use Splitline\Parsers\Fit\Analytics\WorkoutExecutionCalculator;

/**
 * Thin orchestrator computing full-resolution sensor analytics from parsed FIT telemetry.
 *
 * @phpstan-import-type FitRecord from ActivityStreamData
 * @phpstan-import-type FitEvent from ActivityStreamData
 * @phpstan-import-type FitDeviceInfo from ActivityStreamData
 */
final class FitSensorAnalyticsCalculator
{
    public function __construct(
        private readonly CyclingAnalyticsCalculator $cycling = new CyclingAnalyticsCalculator,
        private readonly RunningAnalyticsCalculator $running = new RunningAnalyticsCalculator,
        private readonly TerrainAndMtbAnalyticsCalculator $terrainAndMtb = new TerrainAndMtbAnalyticsCalculator,
        private readonly WorkoutExecutionCalculator $workoutExecution = new WorkoutExecutionCalculator,
    ) {}

    /**
     * Compute Skiba (2015) / Froncioni-Clarke differential W'bal % [0..100] at every record index.
     *
     * @param  list<FitRecord>  $records
     * @return list<float>
     */
    public function computeWPrimeBalanceSeries(
        array $records,
        float $ftp,
        float $wPrimeMax = CyclingAnalyticsCalculator::DEFAULT_W_PRIME_JOULES,
    ): array {
        return $this->cycling->computeWPrimeBalanceSeries($records, $ftp, $wPrimeMax);
    }

    /**
     * Exact 1Hz sliding-window max mean power curve via prefix sums.
     *
     * @param  list<FitRecord>  $records
     * @return array<int, float>
     */
    public function computePowerCurve1Hz(array $records): array
    {
        return $this->cycling->computePowerCurve1Hz($records);
    }

    /**
     * @return array<string, mixed>
     */
    public function compute(FitSensorAnalyticsInput $input): array
    {
        $analytics = [];
        $pauseWindows = WorkoutExecutionCalculator::buildPauseWindows($input->events);

        $hasCyclingPowerOrCadence = $input->isCycling || $this->cycling->hasCyclingDynamics($input->records);

        if ($hasCyclingPowerOrCadence && $input->records !== []) {
            $cycling = $this->cycling->compute($input, $pauseWindows);

            if ($cycling !== []) {
                $analytics['cycling'] = $cycling;
            }
        }

        if ($input->isRunning && $input->records !== []) {
            $running = $this->running->compute($input);

            if ($running !== []) {
                $analytics['running'] = $running;
            }
        }

        $surface = $this->terrainAndMtb->computeSurfaceBreakdown($input->surfaceSegments);

        if ($surface !== null) {
            $analytics['surface'] = $surface;
        }

        $mtb = $this->terrainAndMtb->computeMtbAnalytics($input);

        if ($mtb !== []) {
            $analytics['mtb'] = $mtb;
        }

        $climbDescent = $this->terrainAndMtb->computeClimbDescentSplit($input->records, $input->grades);

        if ($climbDescent !== null) {
            $analytics['climb_descent_split'] = $climbDescent;
        }

        $sensorQuality = $this->computeSensorQuality(
            $input->records,
            $input->events,
            $input->devices,
            $input->timerStopTimes,
        );

        if ($sensorQuality !== []) {
            $analytics['sensor_quality'] = $sensorQuality;
        }

        $physiology = $this->computePhysiologyAnalytics(
            $input->physioMetrics,
            $input->timeInZones,
            $input->zonesTarget,
        );

        if ($physiology !== null) {
            $analytics['physiology'] = $physiology;
        }

        if ($input->workoutMeta !== null || $input->workoutIntervals !== []) {
            $analytics['workout_execution'] = $this->workoutExecution->compute($input, $pauseWindows);
        }

        return $analytics;
    }

    /**
     * @param  list<FitRecord>  $records
     * @param  list<FitEvent>  $events
     * @param  list<FitDeviceInfo>  $devices
     * @param  list<float>  $timerStopTimes
     * @return array<string, mixed>
     */
    private function computeSensorQuality(
        array $records,
        array $events,
        array $devices,
        array $timerStopTimes,
    ): array {
        $quality = [];

        $hasExternalHrStrap = false;

        foreach ($devices as $device) {
            if ($device['device_role'] === 'heart_rate') {
                $hasExternalHrStrap = true;

                break;
            }
        }

        // Primary HR vs optical wrist HR
        $ohrSamples = 0;
        $ohrDiffCount = 0;
        $ohrAbsDiffSum = 0;
        $ohrMaxDiff = 0;
        $ohrWithin5 = 0;

        foreach ($records as $record) {
            $hr = $record['hr'];
            $wristHr = $record['wrist_hr'] ?? null;

            if ($hr !== null && $hr > 0 && $wristHr !== null && $wristHr > 0) {
                $diff = abs($hr - $wristHr);
                $ohrSamples++;
                $ohrAbsDiffSum += $diff;

                if ($diff > 0) {
                    $ohrDiffCount++;
                }

                if ($diff > $ohrMaxDiff) {
                    $ohrMaxDiff = $diff;
                }

                if ($diff <= 5) {
                    $ohrWithin5++;
                }
            }
        }

        if ($ohrSamples >= 10 && $ohrDiffCount >= 10) {
            $quality['hr_strap_vs_wrist'] = [
                'samples' => $ohrSamples,
                'mean_abs_diff_bpm' => round($ohrAbsDiffSum / $ohrSamples, 2),
                'max_diff_bpm' => $ohrMaxDiff,
                'agreement_within_5bpm_pct' => round(($ohrWithin5 / $ohrSamples) * 100.0, 1),
                'primary_is_chest_strap' => $hasExternalHrStrap,
            ];
        }

        // Recovery HR events
        $recoveryHrEvents = [];

        foreach ($events as $event) {
            if ($event['type'] !== 'recovery_hr' || ! isset($event['hr'])) {
                continue;
            }

            $eventTime = $event['time'];
            $recoveryHr = $event['hr'];
            $stopTime = null;

            foreach ($timerStopTimes as $ts) {
                if ($ts <= $eventTime) {
                    $stopTime = $ts;
                }
            }

            $stopHr = self::findClosestHr($records, $stopTime ?? $eventTime, maxDeltaSeconds: 15.0);
            $dropFromStop = $stopHr !== null ? ($stopHr - $recoveryHr) : null;

            $recoveryHrEvents[] = [
                'time' => $eventTime,
                'hr' => $recoveryHr,
                'drop_from_stop' => $dropFromStop,
            ];
        }

        if ($recoveryHrEvents !== []) {
            $quality['recovery_hr_events'] = $recoveryHrEvents;
        }

        return $quality;
    }

    /**
     * Extract physiological metrics, prioritizing official SDK time_in_zone (f13) and zones_target (f2)
     * for LTHR before falling back to undocumented Garmin MSG 140 (f65).
     *
     * @param  array<int, mixed>|null  $physioMetrics
     * @param  list<array<int, mixed>>  $timeInZones
     * @param  array<int, mixed>|null  $zonesTarget
     * @return array{
     *     vo2max_precise: ?float,
     *     epoc_load: ?float,
     *     lthr: ?int
     * }|null
     */
    private function computePhysiologyAnalytics(
        ?array $physioMetrics,
        array $timeInZones,
        ?array $zonesTarget,
    ): ?array {
        $vo2max = null;
        $epocLoad = null;
        $lthr = null;

        // Official FIT SDK session time_in_zone (MSG 216 f13 = threshold_heart_rate)
        foreach ($timeInZones as $tiz) {
            if (($tiz[0] ?? null) !== 18) {
                continue;
            }

            if (isset($tiz[13]) && is_int($tiz[13]) && $tiz[13] >= 80 && $tiz[13] <= 230) {
                $lthr = $tiz[13];
            }

            break;
        }

        // Official FIT SDK zones_target (MSG 7 f2 = threshold_heart_rate)
        if ($lthr === null && $zonesTarget !== null && isset($zonesTarget[2]) && is_int($zonesTarget[2]) && $zonesTarget[2] >= 80 && $zonesTarget[2] <= 230) {
            $lthr = $zonesTarget[2];
        }

        if ($physioMetrics !== null) {
            $rawVo2 = $physioMetrics[7] ?? null;
            if ((is_int($rawVo2) || is_float($rawVo2)) && $rawVo2 > 0) {
                $candidateVo2 = round((((float) $rawVo2) / 65536.0) * 3.5, 2);

                if ($candidateVo2 >= 15.0 && $candidateVo2 <= 100.0) {
                    $vo2max = $candidateVo2;
                }
            }

            $rawEpoc = $physioMetrics[37] ?? null;
            if ((is_int($rawEpoc) || is_float($rawEpoc)) && $rawEpoc > 0) {
                $epocLoad = round(((float) $rawEpoc) / 65536.0, 1);
            }

            if ($lthr === null) {
                $rawLthr = $physioMetrics[65] ?? null;
                if (is_int($rawLthr) && $rawLthr >= 80 && $rawLthr <= 230) {
                    $lthr = $rawLthr;
                }
            }
        }

        if ($vo2max === null && $epocLoad === null && $lthr === null) {
            return null;
        }

        return [
            'vo2max_precise' => $vo2max,
            'epoc_load' => $epocLoad,
            'lthr' => $lthr,
        ];
    }

    /**
     * Find the record HR closest to a target timestamp within maxDeltaSeconds.
     *
     * @param  list<FitRecord>  $records
     */
    public static function findClosestHr(array $records, float $targetTime, float $maxDeltaSeconds): ?int
    {
        $bestHr = null;
        $bestDelta = $maxDeltaSeconds + 1.0;

        foreach ($records as $record) {
            if ($record['hr'] === null || $record['hr'] <= 0) {
                continue;
            }

            $delta = abs($record['time'] - $targetTime);

            if ($delta <= $maxDeltaSeconds && $delta < $bestDelta) {
                $bestDelta = $delta;
                $bestHr = $record['hr'];
            }
        }

        return $bestHr;
    }
}
