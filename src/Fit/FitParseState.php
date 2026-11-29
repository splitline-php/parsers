<?php

declare(strict_types=1);

namespace Splitline\Parsers\Fit;

use Splitline\Core\Data\ActivityStreamData;

/**
 * Mutable accumulator used while streaming FIT binary messages in a single pass.
 *
 * @internal
 *
 * @phpstan-import-type FitRecord from ActivityStreamData
 */
final class FitParseState
{
    /** @var list<FitRecord> */
    public array $records = [];

    /** @var list<?float> */
    public array $recordFractionalCadences = [];

    /** @var list<int> */
    public array $recordFitTimestamps = [];

    public ?int $firstUnixTimestamp = null;

    /** @var list<array<int, mixed>> */
    public array $rawLaps = [];

    /** @var array<int, mixed>|null */
    public ?array $fileId = null;

    /** @var array<int, mixed>|null */
    public ?array $userProfile = null;

    /** @var array<int, mixed>|null */
    public ?array $zonesTarget = null;

    /** @var array<int, mixed>|null */
    public ?array $session = null;

    /** @var array<int, mixed>|null */
    public ?array $workout = null;

    /** @var list<array<int, mixed>> */
    public array $workoutSteps = [];

    /** @var list<array<int, mixed>> */
    public array $timeInZones = [];

    /** @var list<array<int, mixed>> */
    public array $rawSplits = [];

    /** @var list<array<int, mixed>> */
    public array $rawSplitSummaries = [];

    /** @var list<array<int, mixed>> */
    public array $rawJumps = [];

    /** @var list<array<int, mixed>> */
    public array $rawEvents = [];

    /** @var list<array<int, mixed>> */
    public array $rawDeviceInfos = [];

    /** @var list<array<int, mixed>> */
    public array $rawBatteries = [];

    /** @var array<int, mixed>|null */
    public ?array $physioMetrics = null;

    /** @var list<array<int, mixed>> */
    public array $rawSensors = [];

    /** @var list<array<int, mixed>> */
    public array $rawWeatherSnapshots = [];

    /** @var array<int, float> Map of FIT timestamp -> GPS altitude (m) */
    public array $gpsAltitudeByFitTs = [];

    /** @var array<int, float> Map of record index -> GPS altitude (m) from untimestamped MSG 160 */
    public array $gpsAltitudeByRecordIndex = [];

    public ?float $pendingGpsAltitude = null;
}
