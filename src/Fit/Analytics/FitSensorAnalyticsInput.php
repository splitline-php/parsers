<?php

declare(strict_types=1);

namespace Splitline\Parsers\Fit\Analytics;

use Splitline\Core\Data\ActivityStreamData;

/**
 * Immutable input bundle for full-resolution FIT sensor analytics calculators.
 *
 * @phpstan-import-type FitRecord from ActivityStreamData
 * @phpstan-import-type FitLap from ActivityStreamData
 * @phpstan-import-type FitJumpEvent from ActivityStreamData
 * @phpstan-import-type FitWorkoutInterval from ActivityStreamData
 * @phpstan-import-type FitSurfaceSegment from ActivityStreamData
 * @phpstan-import-type FitTrailSection from ActivityStreamData
 * @phpstan-import-type FitEvent from ActivityStreamData
 * @phpstan-import-type FitDeviceInfo from ActivityStreamData
 */
final readonly class FitSensorAnalyticsInput
{
    /**
     * @param  list<FitRecord>  $records
     * @param  list<?float>  $grades
     * @param  list<FitJumpEvent>  $jumps
     * @param  list<FitSurfaceSegment>  $surfaceSegments
     * @param  list<FitTrailSection>  $trailSections
     * @param  list<FitEvent>  $events
     * @param  list<FitDeviceInfo>  $devices
     * @param  array<string, mixed>  $sessionSummary
     * @param  array<string, mixed>  $sessionMetadata
     * @param  array<int, mixed>|null  $physioMetrics
     * @param  array<int, mixed>|null  $userProfile
     * @param  array<int, mixed>|null  $zonesTarget
     * @param  list<array<int, mixed>>  $timeInZones
     * @param  list<float>  $timerStopTimes
     * @param  list<float>  $wPrimeSeries
     * @param  array<string, mixed>|null  $workoutMeta
     * @param  list<FitWorkoutInterval>  $workoutIntervals
     * @param  list<FitLap>  $laps
     */
    public function __construct(
        public array $records,
        public array $grades,
        public array $jumps = [],
        public array $surfaceSegments = [],
        public array $trailSections = [],
        public array $events = [],
        public array $devices = [],
        public array $sessionSummary = [],
        public array $sessionMetadata = [],
        public ?array $physioMetrics = null,
        public ?array $userProfile = null,
        public ?array $zonesTarget = null,
        public array $timeInZones = [],
        public array $timerStopTimes = [],
        public bool $isCycling = false,
        public bool $isRunning = false,
        public bool $isMtbOrOffroad = false,
        public ?float $ftp = null,
        public array $wPrimeSeries = [],
        public ?array $workoutMeta = null,
        public array $workoutIntervals = [],
        public array $laps = [],
    ) {}
}
