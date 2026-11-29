<?php

declare(strict_types=1);

namespace Splitline\Parsers\Fit\Analytics;

use Splitline\Core\Data\ActivityStreamData;

/**
 * Cycling-specific 1Hz power, torque, W'bal, quadrant, and L/R balance analytics.
 *
 * @phpstan-import-type FitRecord from ActivityStreamData
 */
final class CyclingAnalyticsCalculator
{
    /**
     * @var list<int>
     */
    private const array POWER_CURVE_DURATIONS = [
        1, 2, 5, 10, 15, 20, 30, 60, 120, 300, 600, 1200, 1800, 3600, 7200,
    ];

    public const float DEFAULT_W_PRIME_JOULES = 20000.0;

    private const float DEFAULT_CRANK_LENGTH_MM = 172.5;

    private const int MAX_POWER_GRID_SECONDS = 172800;

    private const int MAX_INTERPOLATION_GAP_SECONDS = 5;

    /**
     * Compute instantaneous crank torque in N·m from power (W) and cadence (rpm).
     */
    public static function computeTorqueNm(float $power, float $cadence): ?float
    {
        if ($power <= 0.0 || $cadence < 20.0) {
            return null;
        }

        return $power / (2.0 * M_PI * ($cadence / 60.0));
    }

    /**
     * @param  list<FitRecord>  $records
     */
    public function hasCyclingDynamics(array $records): bool
    {
        foreach ($records as $record) {
            if (
                isset($record['left_balance'])
                || isset($record['left_te'])
                || isset($record['right_te'])
                || isset($record['left_ps'])
                || isset($record['right_ps'])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compute Skiba (2015) / Froncioni-Clarke differential W'bal % [0..100] at every record index.
     *
     * Depletes linearly above FTP and recovers exponentially below FTP using
     * W'bal(t) = W' - (W' - W'bal(t-1)) * exp(-dt / tau) where
     * tau = 546 * exp(-0.01 * (ftp - power)) + 316, assuming W' = 20 kJ when unconfigured.
     *
     * @param  list<FitRecord>  $records
     * @return list<float>
     */
    public function computeWPrimeBalanceSeries(
        array $records,
        float $ftp,
        float $wPrimeMax = self::DEFAULT_W_PRIME_JOULES,
    ): array {
        $count = count($records);

        if ($count === 0 || $ftp <= 0.0 || $wPrimeMax <= 0.0) {
            return [];
        }

        $wBal = $wPrimeMax;
        $series = [];

        for ($i = 0; $i < $count; $i++) {
            $dt = $i > 0
                ? max(0.0, min(3600.0, $records[$i]['time'] - $records[$i - 1]['time']))
                : 1.0;

            $power = (float) max(0, $records[$i]['power'] ?? 0);

            if ($dt > 0.0) {
                if ($power > $ftp) {
                    $wBal -= ($power - $ftp) * $dt;
                } else {
                    $dcp = $ftp - $power;
                    $tau = (546.0 * exp(-0.01 * $dcp)) + 316.0;
                    $wBal = $wPrimeMax - (($wPrimeMax - $wBal) * exp(-$dt / $tau));
                }

                $wBal = max(0.0, min($wPrimeMax, $wBal));
            }

            $series[] = round(($wBal / $wPrimeMax) * 100.0, 1);
        }

        return $series;
    }

    /**
     * Exact 1Hz sliding-window max mean power curve via prefix sums.
     *
     * @param  list<FitRecord>  $records
     * @return array<int, float>
     */
    public function computePowerCurve1Hz(array $records): array
    {
        $count = count($records);

        if ($count === 0) {
            return [];
        }

        $hasPositivePower = false;
        $maxTimeSec = 0;

        foreach ($records as $record) {
            if ($record['power'] !== null && $record['power'] > 0) {
                $hasPositivePower = true;
            }

            $sec = (int) round($record['time']);

            if ($sec > $maxTimeSec) {
                $maxTimeSec = $sec;
            }
        }

        if (! $hasPositivePower || $maxTimeSec > self::MAX_POWER_GRID_SECONDS) {
            return [];
        }

        $gridLen = $maxTimeSec + 1;
        $grid = array_fill(0, $gridLen, 0);
        $prevSec = null;

        foreach ($records as $record) {
            $sec = max(0, (int) round($record['time']));
            $power = max(0, $record['power'] ?? 0);

            if ($prevSec !== null && $sec > $prevSec && ($sec - $prevSec) <= self::MAX_INTERPOLATION_GAP_SECONDS) {
                for ($s = $prevSec + 1; $s <= $sec; $s++) {
                    $grid[$s] = $power;
                }
            } else {
                $grid[$sec] = $power;
            }

            $prevSec = $sec;
        }

        $prefix = [0];
        $runningSum = 0;

        for ($i = 0; $i < $gridLen; $i++) {
            $runningSum += $grid[$i];
            $prefix[] = $runningSum;
        }

        $curve = [];

        foreach (self::POWER_CURVE_DURATIONS as $duration) {
            if ($duration > $gridLen) {
                break;
            }

            $maxWindowSum = 0;

            for ($end = $duration; $end <= $gridLen; $end++) {
                $windowSum = $prefix[$end] - $prefix[$end - $duration];

                if ($windowSum > $maxWindowSum) {
                    $maxWindowSum = $windowSum;
                }
            }

            if ($maxWindowSum > 0) {
                $curve[$duration] = round($maxWindowSum / $duration, 1);
            }
        }

        return $curve;
    }

    /**
     * Compute timestamp-aware 30-second rolling average 4th-root Normalized Power.
     *
     * Resamples power records onto a 1Hz grid (filling small smart-recording gaps <= 5s) and resets
     * the 30-second rolling window across gaps > 5s or explicit timer pause windows.
     *
     * @param  list<FitRecord>  $records
     * @param  list<array{0: float, 1: float}>  $pauseWindows
     */
    public function computeNormalizedPower(array $records, array $pauseWindows = []): ?float
    {
        if ($records === []) {
            return null;
        }

        $hasAnyPower = false;
        $maxTimeSec = 0;

        foreach ($records as $record) {
            if ($record['power'] === null) {
                continue;
            }

            $hasAnyPower = true;
            $sec = (int) round($record['time']);

            if ($sec > $maxTimeSec) {
                $maxTimeSec = $sec;
            }
        }

        if (! $hasAnyPower || $maxTimeSec > self::MAX_POWER_GRID_SECONDS) {
            return null;
        }

        $gridLen = $maxTimeSec + 1;

        /** @var list<int|null> $grid */
        $grid = array_fill(0, $gridLen, null);
        $prevSec = null;

        foreach ($records as $record) {
            if ($record['power'] === null) {
                continue;
            }

            $time = $record['time'];

            if ($this->isInPauseWindow($time, $pauseWindows)) {
                $prevSec = null;

                continue;
            }

            $sec = max(0, (int) round($time));
            $power = max(0, $record['power']);

            if (
                $prevSec !== null
                && $sec > $prevSec
                && ($sec - $prevSec) <= self::MAX_INTERPOLATION_GAP_SECONDS
                && ! $this->hasPauseBetween((float) $prevSec, (float) $sec, $pauseWindows)
            ) {
                for ($s = $prevSec + 1; $s <= $sec; $s++) {
                    $grid[$s] = $power;
                }
            } else {
                $grid[$sec] = $power;
            }

            $prevSec = $sec;
        }

        $fourthSum = 0.0;
        $windowCount = 0;

        /** @var list<int> $segment */
        $segment = [];
        $segLen = 0;
        $windowSum = 0;

        for ($s = 0; $s < $gridLen; $s++) {
            $value = $grid[$s];

            if ($value === null) {
                $segment = [];
                $segLen = 0;
                $windowSum = 0;

                continue;
            }

            $segment[] = $value;
            $windowSum += $value;
            $segLen++;

            if ($segLen > 30) {
                $windowSum -= $segment[$segLen - 31];
            }

            if ($segLen >= 30) {
                $avg30 = $windowSum / 30.0;
                $fourthSum += $avg30 ** 4;
                $windowCount++;
            }
        }

        if ($windowCount === 0 || $fourthSum <= 0.0) {
            return null;
        }

        return round(($fourthSum / $windowCount) ** 0.25, 1);
    }

    /**
     * @param  list<array{0: float, 1: float}>  $pauseWindows
     * @return array<string, mixed>
     */
    public function compute(FitSensorAnalyticsInput $input, array $pauseWindows = []): array
    {
        $records = $input->records;

        if ($records === []) {
            return [];
        }

        $hasPower = false;
        $hasCadence = false;

        foreach ($records as $record) {
            if ($record['power'] !== null) {
                $hasPower = true;
            }

            if ($record['cadence'] !== null) {
                $hasCadence = true;
            }
        }

        if (! $hasPower && ! $hasCadence) {
            return [];
        }

        $crankLengthMm = self::DEFAULT_CRANK_LENGTH_MM;

        foreach ($input->devices as $device) {
            if (isset($device['crank_length_mm']) && $device['crank_length_mm'] >= 150.0 && $device['crank_length_mm'] <= 210.0) {
                $crankLengthMm = $device['crank_length_mm'];

                break;
            }
        }

        $crankMeters = $crankLengthMm / 1000.0;
        $ftp = $input->ftp;

        $pedalingSeconds = 0.0;
        $coastingSeconds = 0.0;
        $stoppedSeconds = 0.0;

        $powerAllSum = 0.0;
        $powerAllCount = 0;
        $powerNonZeroSum = 0.0;
        $powerNonZeroCount = 0;

        $cadenceNonZeroSum = 0.0;
        $cadenceNonZeroCount = 0;

        $timeAboveFtp = 0.0;
        $workAboveFtpJ = 0.0;
        $surgesCount = 0;
        $currentSurgeSec = 0.0;
        $inSurgeCounted = false;
        $surgeThreshold = $ftp !== null && $ftp > 0.0 ? ($ftp * 1.2) : null;

        /** @var list<array{torque: float, force: float, cpv: float}> $pedalSamples */
        $pedalSamples = [];
        $torqueSum = 0.0;
        $maxTorque = 0.0;
        $forceSum = 0.0;

        /** @var list<array{balance: float, power: int}> $lrSamples */
        $lrSamples = [];

        $count = count($records);

        for ($i = 0; $i < $count; $i++) {
            $record = $records[$i];
            $dt = $i > 0
                ? max(0.0, min(10.0, $record['time'] - $records[$i - 1]['time']))
                : 1.0;

            $power = $record['power'];
            $cadence = $record['cadence'];
            $speed = $record['speed'];

            if ($power !== null) {
                $powerAllSum += $power;
                $powerAllCount++;

                if ($power > 0) {
                    $powerNonZeroSum += $power;
                    $powerNonZeroCount++;
                }
            }

            if ($cadence !== null && $cadence > 0) {
                $cadenceNonZeroSum += $cadence;
                $cadenceNonZeroCount++;
            }

            $isStopped = $speed !== null && $speed < 0.5 && ($power === null || $power === 0);
            $isPedaling = $hasPower
                ? ($power !== null && $power > 0)
                : ($cadence !== null && $cadence > 0);
            $isCoasting = ! $isPedaling && ! $isStopped && (
                ($hasPower && $power === 0 && $speed !== null && $speed >= 0.5)
                || (! $hasPower && $cadence === 0 && $speed !== null && $speed >= 0.5)
            );

            if ($isPedaling) {
                $pedalingSeconds += $dt;
            } elseif ($isCoasting) {
                $coastingSeconds += $dt;
            } elseif ($isStopped) {
                $stoppedSeconds += $dt;
            }

            if ($ftp !== null && $ftp > 0.0 && $power !== null) {
                if ($power > $ftp) {
                    $timeAboveFtp += $dt;
                    $workAboveFtpJ += ($power - $ftp) * $dt;
                }

                if ($surgeThreshold !== null && $power >= $surgeThreshold) {
                    $currentSurgeSec += $dt;

                    if (! $inSurgeCounted && $currentSurgeSec >= 5.0) {
                        $surgesCount++;
                        $inSurgeCounted = true;
                    }
                } else {
                    $currentSurgeSec = 0.0;
                    $inSurgeCounted = false;
                }
            }

            if ($power !== null && $cadence !== null) {
                $torque = self::computeTorqueNm((float) $power, (float) $cadence);

                if ($torque !== null) {
                    $omega = 2.0 * M_PI * ($cadence / 60.0);
                    $force = $torque / $crankMeters;
                    $cpv = $omega * $crankMeters;

                    $pedalSamples[] = [
                        'torque' => $torque,
                        'force' => $force,
                        'cpv' => $cpv,
                    ];
                    $torqueSum += $torque;
                    $forceSum += $force;

                    if ($torque > $maxTorque) {
                        $maxTorque = $torque;
                    }
                }
            }

            if (
                isset($record['left_balance'])
                && $record['left_balance'] >= 25.0
                && $record['left_balance'] <= 75.0
                && $power !== null
                && $power > 0
            ) {
                $lrSamples[] = [
                    'balance' => $record['left_balance'],
                    'power' => $power,
                ];
            }
        }

        $totalStateSeconds = $pedalingSeconds + $coastingSeconds + $stoppedSeconds;
        $cycling = [
            'pedaling_seconds' => round($pedalingSeconds, 1),
            'pedaling_pct' => $totalStateSeconds > 0.0 ? round(($pedalingSeconds / $totalStateSeconds) * 100.0, 1) : 0.0,
            'coasting_pct' => $totalStateSeconds > 0.0 ? round(($coastingSeconds / $totalStateSeconds) * 100.0, 1) : 0.0,
        ];

        if ($powerNonZeroCount > 0) {
            $cycling['avg_power_excl_zeros'] = round($powerNonZeroSum / $powerNonZeroCount, 1);
        }

        if ($cadenceNonZeroCount > 0) {
            $cycling['avg_cadence_excl_zeros'] = round($cadenceNonZeroSum / $cadenceNonZeroCount, 1);
        }

        $avgPower = isset($input->sessionMetadata['avg_power'])
            && (is_float($input->sessionMetadata['avg_power']) || is_int($input->sessionMetadata['avg_power']))
            ? (float) $input->sessionMetadata['avg_power']
            : ($powerAllCount > 0 ? ($powerAllSum / $powerAllCount) : null);

        $normalizedPower = isset($input->sessionSummary['normalized_power'])
            && (is_float($input->sessionSummary['normalized_power']) || is_int($input->sessionSummary['normalized_power']))
            ? (float) $input->sessionSummary['normalized_power']
            : $this->computeNormalizedPower($records, $pauseWindows);

        if ($normalizedPower !== null && $avgPower !== null && $avgPower > 0.0) {
            $cycling['variability_index'] = round($normalizedPower / $avgPower, 3);
        }

        if ($ftp !== null && $ftp > 0.0 && $hasPower) {
            $cycling['ftp_used'] = round($ftp, 1);
            $cycling['time_above_ftp_seconds'] = round($timeAboveFtp, 1);
            $cycling['work_above_ftp_kj'] = round($workAboveFtpJ / 1000.0, 1);
            $cycling['surges_count'] = $surgesCount;

            if ($input->wPrimeSeries !== []) {
                $cycling['w_prime_min_pct'] = min($input->wPrimeSeries);
                $cycling['w_prime_assumed_kj'] = round(self::DEFAULT_W_PRIME_JOULES / 1000.0, 1);
            }
        }

        $pedalCount = count($pedalSamples);

        if ($pedalCount > 0) {
            $cycling['avg_torque_nm'] = round($torqueSum / $pedalCount, 1);
            $cycling['max_torque_nm'] = round($maxTorque, 1);
            $cycling['crank_length_mm'] = round($crankLengthMm, 1);
            $cycling['avg_pedal_force_n'] = round($forceSum / $pedalCount, 1);

            $threshOmega = 2.0 * M_PI * (85.0 / 60.0);
            $threshVel = $threshOmega * $crankMeters;
            $refPower = ($ftp !== null && $ftp > 0.0)
                ? $ftp
                : ($powerNonZeroSum / $powerNonZeroCount);
            $threshForce = $refPower / $threshVel;

            $q1 = 0;
            $q2 = 0;
            $q3 = 0;
            $q4 = 0;

            foreach ($pedalSamples as $sample) {
                $highForce = $sample['force'] >= $threshForce;
                $fastVel = $sample['cpv'] >= $threshVel;

                if ($highForce && $fastVel) {
                    $q1++;
                } elseif ($highForce) {
                    $q2++;
                } elseif (! $fastVel) {
                    $q3++;
                } else {
                    $q4++;
                }
            }

            $cycling['quadrant_pct'] = [
                'q1_high_force_fast' => round(($q1 / $pedalCount) * 100.0, 1),
                'q2_high_force_slow' => round(($q2 / $pedalCount) * 100.0, 1),
                'q3_low_force_slow' => round(($q3 / $pedalCount) * 100.0, 1),
                'q4_low_force_fast' => round(($q4 / $pedalCount) * 100.0, 1),
            ];
        }

        $lrCount = count($lrSamples);

        if ($lrCount >= 2) {
            $usedFtp = $ftp !== null && $ftp > 0.0;

            if ($usedFtp) {
                $lowPowerThresh = 0.60 * $ftp;
                $highPowerThresh = 0.85 * $ftp;
            } else {
                $lrPowers = array_column($lrSamples, 'power');
                sort($lrPowers);
                $lowPowerThresh = (float) $lrPowers[(int) floor(($lrCount - 1) * 0.35)];
                $highPowerThresh = (float) $lrPowers[(int) floor(($lrCount - 1) * 0.75)];
            }

            $lowSum = 0.0;
            $lowCnt = 0;
            $highSum = 0.0;
            $highCnt = 0;

            foreach ($lrSamples as $sample) {
                if ($sample['power'] < $lowPowerThresh) {
                    $lowSum += $sample['balance'];
                    $lowCnt++;
                } elseif ($sample['power'] >= $highPowerThresh) {
                    $highSum += $sample['balance'];
                    $highCnt++;
                }
            }

            if ($lowCnt > 0) {
                $cycling['lr_balance_low_power'] = round($lowSum / $lowCnt, 1);
            }

            if ($highCnt > 0) {
                $cycling['lr_balance_high_power'] = round($highSum / $highCnt, 1);
            }

            if ($lowCnt > 0 || $highCnt > 0) {
                $cycling['lr_balance_threshold_basis'] = $usedFtp ? 'ftp' : 'percentile';
            }
        }

        return $cycling;
    }

    /**
     * @param  list<array{0: float, 1: float}>  $pauseWindows
     */
    private function isInPauseWindow(float $time, array $pauseWindows): bool
    {
        foreach ($pauseWindows as [$pauseStart, $pauseEnd]) {
            if ($time > $pauseStart && $time < $pauseEnd) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{0: float, 1: float}>  $pauseWindows
     */
    private function hasPauseBetween(float $prevTime, float $currTime, array $pauseWindows): bool
    {
        foreach ($pauseWindows as [$pauseStart, $pauseEnd]) {
            if ($pauseStart < $currTime && $pauseEnd > $prevTime) {
                return true;
            }
        }

        return false;
    }
}
