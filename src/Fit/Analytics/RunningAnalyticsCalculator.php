<?php

declare(strict_types=1);

namespace Splitline\Parsers\Fit\Analytics;

/**
 * Running-specific biomechanics analytics (flight time, duty factor, and running effectiveness).
 */
final class RunningAnalyticsCalculator
{
    /**
     * Compute aerial flight time (ms) per step from doubled cadence (spm) and ground contact time (ms).
     */
    public static function computeFlightTimeMs(float $cadence, float $gctMs): ?float
    {
        if ($cadence <= 100.0 || $gctMs <= 80.0) {
            return null;
        }

        $stepMs = 60000.0 / $cadence;

        return max(0.0, $stepMs - $gctMs);
    }

    /**
     * Compute duty factor (%) from doubled cadence (spm) and ground contact time (ms).
     */
    public static function computeDutyFactorPct(float $cadence, float $gctMs): ?float
    {
        if ($cadence <= 100.0 || $gctMs <= 80.0) {
            return null;
        }

        $stepMs = 60000.0 / $cadence;

        return ($gctMs / (2.0 * $stepMs)) * 100.0;
    }

    /**
     * @return array<string, mixed>
     */
    public function compute(FitSensorAnalyticsInput $input): array
    {
        if (! $input->isRunning || $input->records === []) {
            return [];
        }

        $flightSum = 0.0;
        $dutySum = 0.0;
        $mechanicsCount = 0;

        $effSpeedSum = 0.0;
        $effPowerSum = 0.0;
        $effCount = 0;

        foreach ($input->records as $record) {
            $cadence = $record['cadence'];
            $gct = $record['gct'] ?? null;
            $speed = $record['speed'];
            $power = $record['power'];

            if ($speed !== null && $speed > 0.0 && $power !== null && $power > 0) {
                $effSpeedSum += $speed;
                $effPowerSum += $power;
                $effCount++;
            }

            if ($cadence === null || $gct === null) {
                continue;
            }

            $flightMs = self::computeFlightTimeMs((float) $cadence, $gct);
            $dutyPct = self::computeDutyFactorPct((float) $cadence, $gct);

            if ($flightMs === null || $dutyPct === null) {
                continue;
            }

            $flightSum += $flightMs;
            $dutySum += $dutyPct;
            $mechanicsCount++;
        }

        $running = [];

        if ($mechanicsCount > 0) {
            $running['avg_flight_time_ms'] = round($flightSum / $mechanicsCount, 1);
            $running['avg_duty_factor_pct'] = round($dutySum / $mechanicsCount, 1);
        }

        if ($input->userProfile !== null) {
            $rawWeight = $input->userProfile[4] ?? null;

            if ((is_int($rawWeight) || is_float($rawWeight)) && $rawWeight > 0) {
                $weightKg = ((float) $rawWeight) / 10.0;

                if ($weightKg >= 30.0 && $weightKg <= 200.0) {
                    $running['body_weight_kg'] = round($weightKg, 1);

                    if ($effCount > 0) {
                        $avgSpeed = $effSpeedSum / $effCount;
                        $avgPower = $effPowerSum / $effCount;

                        if ($avgPower > 0.0) {
                            $running['running_effectiveness'] = round($avgSpeed / ($avgPower / $weightKg), 3);
                        }
                    }
                }
            }
        }

        return $running;
    }
}
