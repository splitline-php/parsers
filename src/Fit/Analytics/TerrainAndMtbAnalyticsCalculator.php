<?php

declare(strict_types=1);

namespace Splitline\Parsers\Fit\Analytics;

use Splitline\Core\Data\ActivityStreamData;

/**
 * Surface breakdown, MTB jump/braking analytics, and climb/flat/descent terrain split.
 *
 * @phpstan-import-type FitRecord from ActivityStreamData
 * @phpstan-import-type FitSurfaceSegment from ActivityStreamData
 */
final class TerrainAndMtbAnalyticsCalculator
{
    /**
     * Ballistic peak jump height fallback (meters) from hang time (seconds): h = (1/8) * g * t^2.
     */
    public static function estimateJumpPeakHeightMeters(float $hangTimeSeconds): float
    {
        return round(0.125 * 9.80665 * ($hangTimeSeconds ** 2), 2);
    }

    /**
     * @param  list<FitRecord>  $records
     */
    public function hasGritOrFlow(array $records): bool
    {
        foreach ($records as $record) {
            if (isset($record['grit']) || isset($record['flow'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compute top-level paved/unpaved surface breakdown when at least 1.0% of distance is unpaved.
     *
     * @param  list<FitSurfaceSegment>  $surfaceSegments
     * @return array{
     *     paved_pct: float,
     *     unpaved_pct: float,
     *     paved_distance_meters: float,
     *     unpaved_distance_meters: float
     * }|null
     */
    public function computeSurfaceBreakdown(array $surfaceSegments): ?array
    {
        if ($surfaceSegments === []) {
            return null;
        }

        $pavedDist = 0.0;
        $unpavedDist = 0.0;

        foreach ($surfaceSegments as $seg) {
            if ($seg['surface'] === 'paved') {
                $pavedDist += $seg['distance_meters'];
            } elseif ($seg['surface'] === 'unpaved') {
                $unpavedDist += $seg['distance_meters'];
            }
        }

        $totalDist = $pavedDist + $unpavedDist;

        if ($totalDist <= 0.0) {
            return null;
        }

        $unpavedPct = round(($unpavedDist / $totalDist) * 100.0, 1);

        if ($unpavedPct < 1.0) {
            return null;
        }

        return [
            'paved_pct' => round(($pavedDist / $totalDist) * 100.0, 1),
            'unpaved_pct' => $unpavedPct,
            'paved_distance_meters' => round($pavedDist, 2),
            'unpaved_distance_meters' => round($unpavedDist, 2),
        ];
    }

    /**
     * Compute MTB-specific jump and braking analytics strictly for off-road / MTB activities.
     *
     * @return array<string, mixed>
     */
    public function computeMtbAnalytics(FitSensorAnalyticsInput $input): array
    {
        $hasGritOrFlow = $this->hasGritOrFlow($input->records);
        $isTrailOrMtb = $input->isMtbOrOffroad || $input->trailSections !== [] || $hasGritOrFlow;

        if (! $isTrailOrMtb && $input->jumps === []) {
            return [];
        }

        $mtb = [];

        if ($input->jumps !== []) {
            $totalAirTime = 0.0;
            $maxDist = 0.0;
            $maxHang = 0.0;
            $maxHeight = 0.0;
            $scoreSum = 0.0;

            foreach ($input->jumps as $jump) {
                $totalAirTime += $jump['hang_time_seconds'];

                if ($jump['distance_meters'] > $maxDist) {
                    $maxDist = $jump['distance_meters'];
                }

                if ($jump['hang_time_seconds'] > $maxHang) {
                    $maxHang = $jump['hang_time_seconds'];
                }

                $height = $jump['peak_height_meters']
                    ?? self::estimateJumpPeakHeightMeters($jump['hang_time_seconds']);

                if ($height > $maxHeight) {
                    $maxHeight = $height;
                }

                $scoreSum += $jump['score'];
            }

            $mtb['total_air_time_seconds'] = round($totalAirTime, 2);
            $mtb['max_jump_distance_meters'] = round($maxDist, 2);
            $mtb['max_jump_hang_seconds'] = round($maxHang, 2);
            $mtb['max_jump_height_meters'] = round($maxHeight, 2);
            $mtb['avg_jump_score'] = round($scoreSum / count($input->jumps), 1);
        }

        if ($isTrailOrMtb) {
            $brakingHotspots = $this->detectBrakingHotspots($input->records);

            if ($brakingHotspots !== []) {
                $mtb['braking_hotspots'] = $brakingHotspots;
            }
        }

        return $mtb;
    }

    /**
     * Detect top 10 sharpest braking events spaced >= 20s apart, ranked purely by deceleration (m/s^2).
     *
     * @param  list<FitRecord>  $records
     * @return list<array{
     *     time: float,
     *     distance: ?float,
     *     lat: ?float,
     *     lng: ?float,
     *     decel_mps2: float,
     *     speed_before: float,
     *     speed_after: float,
     *     flow: ?float
     * }>
     */
    private function detectBrakingHotspots(array $records): array
    {
        $count = count($records);

        if ($count < 2) {
            return [];
        }

        /** @var list<array{time: float, distance: ?float, lat: ?float, lng: ?float, decel_mps2: float, speed_before: float, speed_after: float, flow: ?float}> $candidates */
        $candidates = [];

        for ($i = 1; $i < $count; $i++) {
            $prevSpeed = $records[$i - 1]['speed'];
            $currSpeed = $records[$i]['speed'];

            if ($prevSpeed === null || $currSpeed === null || $prevSpeed < 2.0) {
                continue;
            }

            $dt = $records[$i]['time'] - $records[$i - 1]['time'];

            if ($dt < 0.5 || $dt > 3.0) {
                continue;
            }

            $decel = ($currSpeed - $prevSpeed) / $dt;

            if ($decel > -1.5) {
                continue;
            }

            // Reject single-sample GPS speed dropouts that immediately snap back to pre-drop speed.
            if ($i + 1 < $count) {
                $nextSpeed = $records[$i + 1]['speed'];
                $nextDt = $records[$i + 1]['time'] - $records[$i]['time'];

                if ($nextSpeed !== null && $nextDt > 0.0 && $nextDt <= 2.0 && $nextSpeed >= ($prevSpeed - 0.5)) {
                    continue;
                }
            }

            $localFlow = null;
            $tCurr = $records[$i]['time'];

            for ($j = max(0, $i - 3); $j <= min($count - 1, $i + 3); $j++) {
                if (abs($records[$j]['time'] - $tCurr) <= 3.0 && isset($records[$j]['flow'])) {
                    $f = $records[$j]['flow'];
                    $localFlow = $localFlow === null ? $f : max($localFlow, $f);
                }
            }

            $candidates[] = [
                'time' => $tCurr,
                'distance' => $records[$i]['distance'],
                'lat' => $records[$i]['lat'],
                'lng' => $records[$i]['lng'],
                'decel_mps2' => round($decel, 2),
                'speed_before' => round($prevSpeed, 2),
                'speed_after' => round($currSpeed, 2),
                'flow' => $localFlow !== null ? round($localFlow, 2) : null,
            ];
        }

        if ($candidates === []) {
            return [];
        }

        usort(
            $candidates,
            static fn (array $a, array $b): int => abs($b['decel_mps2']) <=> abs($a['decel_mps2']),
        );

        $selected = [];

        foreach ($candidates as $candidate) {
            $t = $candidate['time'];
            $tooClose = false;

            foreach ($selected as $picked) {
                if (abs($picked['time'] - $t) < 20.0) {
                    $tooClose = true;

                    break;
                }
            }

            if ($tooClose) {
                continue;
            }

            $selected[] = $candidate;

            if (count($selected) >= 10) {
                break;
            }
        }

        return $selected;
    }

    /**
     * @param  list<FitRecord>  $records
     * @param  list<?float>  $grades
     * @return array{
     *     climb: array{duration_seconds: float, distance_meters: float, avg_speed: ?float, avg_hr: ?int, avg_power: ?int, avg_flow: ?float, elevation_change: float},
     *     flat: array{duration_seconds: float, distance_meters: float, avg_speed: ?float, avg_hr: ?int, avg_power: ?int, avg_flow: ?float, elevation_change: float},
     *     descent: array{duration_seconds: float, distance_meters: float, avg_speed: ?float, avg_hr: ?int, avg_power: ?int, avg_flow: ?float, elevation_change: float}
     * }|null
     */
    public function computeClimbDescentSplit(array $records, array $grades): ?array
    {
        $count = count($records);

        if ($count < 2 || count($grades) !== $count) {
            return null;
        }

        $buckets = [
            'climb' => ['dur' => 0.0, 'dist' => 0.0, 'elev' => 0.0, 'spd_sum' => 0.0, 'spd_cnt' => 0, 'hr_sum' => 0, 'hr_cnt' => 0, 'pwr_sum' => 0, 'pwr_cnt' => 0, 'flow_sum' => 0.0, 'flow_cnt' => 0],
            'flat' => ['dur' => 0.0, 'dist' => 0.0, 'elev' => 0.0, 'spd_sum' => 0.0, 'spd_cnt' => 0, 'hr_sum' => 0, 'hr_cnt' => 0, 'pwr_sum' => 0, 'pwr_cnt' => 0, 'flow_sum' => 0.0, 'flow_cnt' => 0],
            'descent' => ['dur' => 0.0, 'dist' => 0.0, 'elev' => 0.0, 'spd_sum' => 0.0, 'spd_cnt' => 0, 'hr_sum' => 0, 'hr_cnt' => 0, 'pwr_sum' => 0, 'pwr_cnt' => 0, 'flow_sum' => 0.0, 'flow_cnt' => 0],
        ];

        $validCount = 0;

        for ($i = 0; $i < $count; $i++) {
            $grade = $grades[$i];

            if ($grade === null) {
                continue;
            }

            $validCount++;
            $key = $grade >= 2.5 ? 'climb' : ($grade <= -2.5 ? 'descent' : 'flat');

            $dt = $i > 0
                ? max(0.0, min(10.0, $records[$i]['time'] - $records[$i - 1]['time']))
                : 0.0;
            $dd = ($i > 0 && $records[$i]['distance'] !== null && $records[$i - 1]['distance'] !== null)
                ? max(0.0, $records[$i]['distance'] - $records[$i - 1]['distance'])
                : 0.0;
            $dAlt = ($i > 0 && $records[$i]['altitude'] !== null && $records[$i - 1]['altitude'] !== null)
                ? ($records[$i]['altitude'] - $records[$i - 1]['altitude'])
                : 0.0;

            $buckets[$key]['dur'] += $dt;
            $buckets[$key]['dist'] += $dd;
            $buckets[$key]['elev'] += $dAlt;

            if ($records[$i]['speed'] !== null) {
                $buckets[$key]['spd_sum'] += $records[$i]['speed'];
                $buckets[$key]['spd_cnt']++;
            }

            if ($records[$i]['hr'] !== null && $records[$i]['hr'] > 0) {
                $buckets[$key]['hr_sum'] += $records[$i]['hr'];
                $buckets[$key]['hr_cnt']++;
            }

            if ($records[$i]['power'] !== null) {
                $buckets[$key]['pwr_sum'] += $records[$i]['power'];
                $buckets[$key]['pwr_cnt']++;
            }

            if (isset($records[$i]['flow'])) {
                $buckets[$key]['flow_sum'] += $records[$i]['flow'];
                $buckets[$key]['flow_cnt']++;
            }
        }

        if ($validCount === 0) {
            return null;
        }

        $format = static fn (array $b): array => [
            'duration_seconds' => round($b['dur'], 1),
            'distance_meters' => round($b['dist'], 1),
            'avg_speed' => $b['spd_cnt'] > 0 ? round($b['spd_sum'] / $b['spd_cnt'], 3) : null,
            'avg_hr' => $b['hr_cnt'] > 0 ? (int) round($b['hr_sum'] / $b['hr_cnt']) : null,
            'avg_power' => $b['pwr_cnt'] > 0 ? (int) round($b['pwr_sum'] / $b['pwr_cnt']) : null,
            'avg_flow' => $b['flow_cnt'] > 0 ? round($b['flow_sum'] / $b['flow_cnt'], 2) : null,
            'elevation_change' => round($b['elev'], 1),
        ];

        return [
            'climb' => $format($buckets['climb']),
            'flat' => $format($buckets['flat']),
            'descent' => $format($buckets['descent']),
        ];
    }
}
