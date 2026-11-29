<?php

declare(strict_types=1);

namespace Splitline\Parsers\Fit;

use Splitline\Core\Data\ActivityStreamData;
use Splitline\Core\Support\FitHardwareCatalog;
use Splitline\Parsers\Exceptions\ParseException;
use Splitline\Parsers\Fit\Analytics\CyclingAnalyticsCalculator;
use Splitline\Parsers\Fit\Analytics\FitSensorAnalyticsInput;
use Splitline\Parsers\Fit\Analytics\RunningAnalyticsCalculator;
use Splitline\Parsers\Fit\Analytics\TerrainAndMtbAnalyticsCalculator;
use ZipArchive;

/**
 * Pure PHP binary FIT protocol v1/v2 reader for endurance activity files and ZIP archives.
 *
 * Field numbers follow the Garmin FIT SDK profile (21.222) except for the following, which are
 * absent from the SDK and were reverse-engineered from Forerunner 965 / Epix Pro / Edge 1050 files:
 *
 * - record (20): 90 performance_condition (signed sint8 PC, e.g. -20..+20), 136 wrist_hr,
 *   137 stamina_potential, 138 stamina, 140 grade_adjusted_speed, 143 body_battery
 * - lap (19): 152 execution_score, 163 unpaved_pct
 * - session (18): 177 calories_consumed, 178 sweat_loss_ml, 179 water_consumed_ml, 185 execution_score,
 *   205-207 begin/end/min stamina, 212 wind_enabled, 215-216 begin/end body_battery, 219 unpaved_pct
 * - split (312): types 34 unpaved, 42 paved, 50 trail section; 107-109 start/end/min stamina,
 *   133 trail difficulty tier
 * - event (21): event 39 performance_condition uses dual encoding (100 + PC, whereas record f90
 *   stores signed sint8 PC directly; empirically verified identically across real Garmin files
 *   #1398, #1396, and #46)
 * - device_info (23): standard SDK f32 battery_level, f10 battery_voltage, f21 ant_device_number,
 *   and f27 product_name are read first, with Garmin fallbacks f9 battery_pct and f24 sensor id,
 *   plus f15 rx_packets and f16 dropped_packets
 * - physiological metrics (140), sensor settings (147) and weather snapshot (288) messages
 *
 * @phpstan-import-type FitRecord from ActivityStreamData
 * @phpstan-import-type FitSeriesPoint from ActivityStreamData
 * @phpstan-import-type FitLap from ActivityStreamData
 * @phpstan-import-type FitKmSplit from ActivityStreamData
 * @phpstan-import-type FitRunWalkSegment from ActivityStreamData
 * @phpstan-import-type FitJumpEvent from ActivityStreamData
 * @phpstan-import-type FitWorkoutInterval from ActivityStreamData
 * @phpstan-import-type FitSurfaceSegment from ActivityStreamData
 * @phpstan-import-type FitTrailSection from ActivityStreamData
 * @phpstan-import-type FitEvent from ActivityStreamData
 * @phpstan-import-type FitDeviceInfo from ActivityStreamData
 * @phpstan-import-type FitWeatherSnapshot from ActivityStreamData
 */
class FitParser
{
    private const int FIT_EPOCH_OFFSET = 631065600;

    private const float SEMICIRCLE_TO_DEGREES = 180.0 / 2147483648.0;

    private const int MESSAGE_INDEX_MASK = 0x0FFF;

    private const int MSG_FILE_ID = 0;

    private const int MSG_USER_PROFILE = 3;

    private const int MSG_ZONES_TARGET = 7;

    private const int MSG_SESSION = 18;

    private const int MSG_LAP = 19;

    private const int MSG_RECORD = 20;

    private const int MSG_EVENT = 21;

    private const int MSG_DEVICE_INFO = 23;

    private const int MSG_WORKOUT = 26;

    private const int MSG_WORKOUT_STEP = 27;

    private const int MSG_BATTERY = 104;

    private const int MSG_PHYSIO_METRICS = 140;

    private const int MSG_SENSOR = 147;

    private const int MSG_GPS_METADATA = 160;

    private const int MSG_TIME_IN_ZONE = 216;

    private const int MSG_JUMP = 285;

    private const int MSG_WEATHER_SNAPSHOT = 288;

    private const int MSG_SPLIT = 312;

    private const int MSG_SPLIT_SUMMARY = 313;

    /**
     * @var array<int, true>
     */
    private const array RECORD_FIELD_NUMS = [
        0 => true,   // position_lat
        1 => true,   // position_long
        2 => true,   // altitude (legacy)
        3 => true,   // heart_rate
        4 => true,   // cadence
        5 => true,   // distance
        6 => true,   // speed (legacy)
        7 => true,   // power
        13 => true,  // temperature
        30 => true,  // left_right_balance
        39 => true,  // vertical_oscillation
        41 => true,  // stance_time (GCT)
        43 => true,  // left_torque_effectiveness
        44 => true,  // right_torque_effectiveness
        45 => true,  // left_pedal_smoothness
        46 => true,  // right_pedal_smoothness
        53 => true,  // fractional_cadence
        73 => true,  // enhanced_speed
        78 => true,  // enhanced_altitude
        83 => true,  // vertical_ratio
        85 => true,  // step_length (stride length)
        90 => true,  // performance_condition
        108 => true, // enhanced_respiration_rate
        114 => true, // grit
        115 => true, // flow
        136 => true, // wrist_hr (optical HR)
        137 => true, // stamina_potential
        138 => true, // stamina
        140 => true, // grade_adjusted_speed
        143 => true, // body_battery
        253 => true, // timestamp
    ];

    /**
     * @var array<int, true>
     */
    private const array GPS_METADATA_FIELD_NUMS = [
        3 => true,   // enhanced_altitude
        253 => true, // timestamp
    ];

    /**
     * @var list<int>
     */
    private const array DOUBLE_CADENCE_SPORTS = [
        1,  // running
        11, // walking
        17, // hiking
    ];

    /**
     * @var list<int>
     */
    private const array CYCLING_SPORTS = [
        2,  // cycling
        21, // e_biking
    ];

    /**
     * Off-road cycling FIT SDK sub_sport IDs (trail, mountain, downhill, cyclocross, gravel, e-MTB).
     *
     * @var list<int>
     */
    private const array OFFROAD_CYCLING_SUB_SPORTS = [
        3,  // trail
        8,  // mountain
        9,  // downhill
        11, // cyclocross
        46, // gravel_cycling
        47, // e_bike_mountain
        49, // gravel_cycling (legacy Garmin code)
    ];

    /**
     * @var array<int, string>
     */
    private const array INTENSITY_MAP = [
        0 => 'active',
        1 => 'rest',
        2 => 'warmup',
        3 => 'cooldown',
        4 => 'recovery',
        5 => 'interval',
        6 => 'other',
    ];

    /**
     * FIT SDK wkt_step_duration enum.
     *
     * @var array<int, string>
     */
    private const array WORKOUT_DURATION_TYPES = [
        0 => 'time',
        1 => 'distance',
        2 => 'hr_less_than',
        3 => 'hr_greater_than',
        4 => 'calories',
        5 => 'open',
        6 => 'repeat_until_steps_cmplt',
        7 => 'repeat_until_time',
        8 => 'repeat_until_distance',
        9 => 'repeat_until_calories',
        10 => 'repeat_until_hr_less_than',
        11 => 'repeat_until_hr_greater_than',
        12 => 'repeat_until_power_less_than',
        13 => 'repeat_until_power_greater_than',
        14 => 'power_less_than',
        15 => 'power_greater_than',
        16 => 'training_peaks_tss',
        17 => 'repeat_until_power_last_lap_less_than',
        18 => 'repeat_until_max_power_last_lap_less_than',
        19 => 'power_3s_less_than',
        20 => 'power_10s_less_than',
        21 => 'power_30s_less_than',
        22 => 'power_3s_greater_than',
        23 => 'power_10s_greater_than',
        24 => 'power_30s_greater_than',
        25 => 'power_lap_less_than',
        26 => 'power_lap_greater_than',
        27 => 'repeat_until_training_peaks_tss',
        28 => 'repetition_time',
        29 => 'reps',
        31 => 'time_only',
    ];

    /**
     * FIT SDK wkt_step_target enum. Smoothed and lap-averaged variants (power_3s/10s/30s/lap,
     * speed_lap, heart_rate_lap) are evaluated against their base metric.
     *
     * @var array<int, string>
     */
    private const array WORKOUT_TARGET_TYPES = [
        0 => 'speed',
        1 => 'heart_rate',
        2 => 'open',
        3 => 'cadence',
        4 => 'power',
        5 => 'grade',
        6 => 'resistance',
        7 => 'power',
        8 => 'power',
        9 => 'power',
        10 => 'power',
        11 => 'swim_stroke',
        12 => 'speed',
        13 => 'heart_rate',
    ];

    /**
     * @var array<int, string>
     */
    private const array BATTERY_STATUS_MAP = [
        1 => 'new',
        2 => 'good',
        3 => 'ok',
        4 => 'low',
        5 => 'critical',
        6 => 'charging',
        7 => 'unknown',
    ];

    /**
     * FIT SDK source_type enum for device_info (MSG 23 f25).
     *
     * @var array<int, string>
     */
    private const array SOURCE_TYPE_MAP = [
        0 => 'ant',
        1 => 'antplus',
        2 => 'bluetooth',
        3 => 'bluetooth_low_energy',
        4 => 'wifi',
        5 => 'local',
    ];

    /**
     * @var array<int, true>
     */
    private const array TIMESTAMP_ONLY_FIELD_NUMS = [
        253 => true,
    ];

    private const int MAX_SERIES_POINTS = 600;

    private const int MAX_POLYLINE_POINTS = 400;

    private const float EARTH_RADIUS_METERS = 6371000.0;

    private const float MINETTI_FLAT_COST = 3.6;

    /**
     * Extract and return the first .fit file entry from raw ZIP bytes.
     *
     * @throws ParseException
     */
    public function extractFitFromZip(string $zipBytes): string
    {
        $tempPath = tempnam(sys_get_temp_dir(), 'splitline_fit_');

        if ($tempPath === false) {
            throw new ParseException('Unable to create temporary file for FIT ZIP extraction.');
        }

        try {
            if (file_put_contents($tempPath, $zipBytes) === false) {
                throw new ParseException('Unable to write FIT ZIP bytes to temporary file.');
            }

            $zip = new ZipArchive;
            $openResult = $zip->open($tempPath);

            if ($openResult !== true) {
                throw new ParseException("Unable to open FIT ZIP archive (code {$openResult}).");
            }

            try {
                for ($index = 0; $index < $zip->numFiles; $index++) {
                    $entryName = $zip->getNameIndex($index);

                    if (! is_string($entryName)) {
                        continue;
                    }

                    if (strtolower(pathinfo($entryName, PATHINFO_EXTENSION)) === 'fit') {
                        $contents = $zip->getFromIndex($index);

                        if (is_string($contents)) {
                            return $contents;
                        }
                    }
                }
            } finally {
                $zip->close();
            }

            throw new ParseException('No .fit file found inside FIT ZIP archive.');
        } finally {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    /**
     * Extract the first .fit file from raw ZIP bytes and parse it.
     *
     * @throws ParseException
     */
    public function parseZip(string $zipBytes): ActivityStreamData
    {
        return $this->parseBinary($this->extractFitFromZip($zipBytes));
    }

    /**
     * Parse raw FIT binary bytes into normalized telemetry records, series, polyline, laps, and km splits.
     *
     * @throws ParseException
     */
    public function parseBinary(string $binary): ActivityStreamData
    {
        $length = strlen($binary);

        if ($length < 12) {
            throw new ParseException('FIT binary is too short to contain a valid header.');
        }

        $headerSize = ord($binary[0]);

        if ($headerSize !== 12 && $headerSize !== 14) {
            throw new ParseException("Unsupported FIT header size: {$headerSize}.");
        }

        if ($length < $headerSize) {
            throw new ParseException('FIT binary is truncated within the header.');
        }

        if (substr($binary, 8, 4) !== '.FIT') {
            throw new ParseException('Invalid FIT header signature (expected .FIT).');
        }

        $dataSize = $this->unpackUint32(substr($binary, 4, 4), isBigEndian: false);
        $endOffset = min($length, $headerSize + $dataSize);

        /**
         * @var array<int, array{
         *     global_msg: int,
         *     big_endian: bool,
         *     fields: list<array{num: int, size: int, base_type: int}>,
         *     dev_size: int,
         *     data_size: int
         * }> $definitions
         */
        $definitions = [];
        $state = new FitParseState;
        $lastTimestamp = null;
        $offset = $headerSize;

        while ($offset < $endOffset) {
            $header = ord($binary[$offset]);
            $offset++;

            if (($header & 0x80) === 0x80) {
                $localType = ($header >> 5) & 0x03;
                $timeOffset = $header & 0x1F;

                if (! isset($definitions[$localType])) {
                    break;
                }

                $definition = $definitions[$localType];

                if ($offset + $definition['data_size'] > $endOffset) {
                    break;
                }

                $fields = $this->readDataFields($binary, $offset, $definition);
                $offset += $definition['data_size'];

                if ($lastTimestamp !== null) {
                    if ($timeOffset >= ($lastTimestamp & 0x1F)) {
                        $timestamp = ($lastTimestamp & ~0x1F) + $timeOffset;
                    } else {
                        $timestamp = ($lastTimestamp & ~0x1F) + 0x20 + $timeOffset;
                    }

                    $lastTimestamp = $timestamp;

                    if (! isset($fields[253])) {
                        $fields[253] = $timestamp;
                    }
                }

                $this->collectMessage($definition['global_msg'], $fields, $state);

                continue;
            }

            if (($header & 0x40) === 0x40) {
                $hasDeveloperFields = ($header & 0x20) === 0x20;
                $localType = $header & 0x0F;

                if ($offset + 5 > $endOffset) {
                    break;
                }

                $offset++; // reserved byte
                $isBigEndian = ord($binary[$offset]) === 1;
                $offset++;

                $globalMsg = $this->unpackUint16(substr($binary, $offset, 2), $isBigEndian);
                $offset += 2;

                $fieldCount = ord($binary[$offset]);
                $offset++;

                if ($offset + ($fieldCount * 3) > $endOffset) {
                    break;
                }

                $fields = [];
                $standardDataSize = 0;

                for ($i = 0; $i < $fieldCount; $i++) {
                    $fieldNum = ord($binary[$offset]);
                    $fieldSize = ord($binary[$offset + 1]);
                    $baseType = ord($binary[$offset + 2]);
                    $offset += 3;

                    $fields[] = [
                        'num' => $fieldNum,
                        'size' => $fieldSize,
                        'base_type' => $baseType,
                    ];

                    $standardDataSize += $fieldSize;
                }

                $developerDataSize = 0;

                if ($hasDeveloperFields) {
                    if ($offset + 1 > $endOffset) {
                        break;
                    }

                    $devFieldCount = ord($binary[$offset]);
                    $offset++;

                    if ($offset + ($devFieldCount * 3) > $endOffset) {
                        break;
                    }

                    for ($i = 0; $i < $devFieldCount; $i++) {
                        $developerDataSize += ord($binary[$offset + 1]);
                        $offset += 3;
                    }
                }

                $definitions[$localType] = [
                    'global_msg' => $globalMsg,
                    'big_endian' => $isBigEndian,
                    'fields' => $fields,
                    'dev_size' => $developerDataSize,
                    'data_size' => $standardDataSize + $developerDataSize,
                ];

                continue;
            }

            $localType = $header & 0x0F;

            if (! isset($definitions[$localType])) {
                break;
            }

            $definition = $definitions[$localType];

            if ($offset + $definition['data_size'] > $endOffset) {
                break;
            }

            $fields = $this->readDataFields($binary, $offset, $definition);
            $offset += $definition['data_size'];

            if (isset($fields[253]) && is_int($fields[253])) {
                $lastTimestamp = $fields[253];
            }

            $this->collectMessage($definition['global_msg'], $fields, $state);
        }

        $records = $this->attachGpsAltitude($state);

        $isDoubleCadenceSport = $this->isDoubleCadenceSport($state->session);
        $isCyclingSport = $this->isCyclingSport($state->session);
        $isRunningSport = $this->isRunningSport($state->session);
        $isMtbOrOffroadSport = $this->isMtbOrOffroadSport($state->session);
        $records = $this->applyRunningCadenceNormalization($records, $state->recordFractionalCadences, $isDoubleCadenceSport);
        $records = $this->populateHaversineDistanceIfMissing($records);
        $grades = $this->computeSmoothedGrades($records);
        $polyline = $this->buildSimplifiedPolyline($records);
        $laps = $this->normalizeLaps($state->rawLaps, $state->timeInZones, $state->firstUnixTimestamp, $isDoubleCadenceSport);
        $kmSplits = $this->buildKmSplits($records);
        $runWalkSegments = $this->normalizeRunWalkSegments($state->rawSplits, $state->firstUnixTimestamp);
        $jumps = $this->normalizeJumps($state->rawJumps, $state->firstUnixTimestamp);
        $workoutIntervals = $this->normalizeWorkoutIntervals($state->rawSplits, $records, $state->firstUnixTimestamp, $isDoubleCadenceSport);
        $surfaceSegments = $this->normalizeSurfaceSegments($state->rawSplits, $state->firstUnixTimestamp);
        $trailSections = $this->normalizeTrailSections($state->rawSplits, $jumps, $state->firstUnixTimestamp);
        [$events, $timerStopTimes] = $this->normalizeEvents($state->rawEvents, $state->firstUnixTimestamp);
        $devices = $this->normalizeDevices($state->rawDeviceInfos, $state->rawSensors, $state->rawBatteries);
        $weatherSnapshots = $this->normalizeWeatherSnapshots($state->rawWeatherSnapshots, $state->firstUnixTimestamp);
        $sessionMetadata = $this->buildSessionMetadata($state->session, $state->fileId);
        $sessionSummary = $this->buildSessionSummary(
            $state->session,
            $records,
            $state->timeInZones,
            $state->workout,
            $state->workoutSteps,
            $state->rawSplitSummaries,
            $runWalkSegments,
            $state->physioMetrics,
            $state->zonesTarget,
            $sessionMetadata,
            $isDoubleCadenceSport,
        );

        $ftp = $this->resolveFtp($sessionSummary);
        $analyticsCalculator = new FitSensorAnalyticsCalculator;
        $powerCurve = $analyticsCalculator->computePowerCurve1Hz($records);
        $hasPositivePower = $this->hasPositivePower($records);
        $wPrimeSeries = ($isCyclingSport && $ftp !== null && $ftp > 0.0 && $hasPositivePower)
            ? $analyticsCalculator->computeWPrimeBalanceSeries($records, $ftp)
            : [];

        $series = $this->buildDownsampledSeries(
            $records,
            $grades,
            $surfaceSegments,
            $trailSections,
            $isCyclingSport,
            $isRunningSport,
            $wPrimeSeries,
        );

        /** @var array<string, mixed>|null $workoutMeta */
        $workoutMeta = isset($sessionSummary['workout_meta']) && is_array($sessionSummary['workout_meta'])
            ? $sessionSummary['workout_meta']
            : null;

        $sensorAnalytics = $analyticsCalculator->compute(new FitSensorAnalyticsInput(
            records: $records,
            grades: $grades,
            jumps: $jumps,
            surfaceSegments: $surfaceSegments,
            trailSections: $trailSections,
            events: $events,
            devices: $devices,
            sessionSummary: $sessionSummary,
            sessionMetadata: $sessionMetadata,
            physioMetrics: $state->physioMetrics,
            userProfile: $state->userProfile,
            zonesTarget: $state->zonesTarget,
            timeInZones: $state->timeInZones,
            timerStopTimes: $timerStopTimes,
            isCycling: $isCyclingSport,
            isRunning: $isRunningSport,
            isMtbOrOffroad: $isMtbOrOffroadSport,
            ftp: $ftp,
            wPrimeSeries: $wPrimeSeries,
            workoutMeta: $workoutMeta,
            workoutIntervals: $workoutIntervals,
            laps: $laps,
        ));

        return new ActivityStreamData(
            records: $records,
            series: $series,
            polyline: $polyline,
            laps: $laps,
            kmSplits: $kmSplits,
            runWalkSegments: $runWalkSegments,
            jumps: $jumps,
            sessionSummary: $sessionSummary,
            sessionMetadata: $sessionMetadata,
            workoutIntervals: $workoutIntervals,
            surfaceSegments: $surfaceSegments,
            trailSections: $trailSections,
            events: $events,
            devices: $devices,
            weatherSnapshots: $weatherSnapshots,
            sensorAnalytics: $sensorAnalytics,
            powerCurve: $powerCurve,
        );
    }

    /**
     * @param  array<int, mixed>  $fields
     */
    private function collectMessage(int $globalMsg, array $fields, FitParseState $state): void
    {
        if ($globalMsg === self::MSG_RECORD) {
            $normalized = $this->normalizeRecord($fields, $state->firstUnixTimestamp);

            if ($normalized !== null) {
                $fitTs = $this->fieldInt($fields, 253);
                $recordIndex = count($state->records);

                if ($state->pendingGpsAltitude !== null) {
                    $state->gpsAltitudeByRecordIndex[$recordIndex] = $state->pendingGpsAltitude;
                    $state->pendingGpsAltitude = null;
                }

                $state->records[] = $normalized;
                $rawFractional = $this->fieldInt($fields, 53);
                $state->recordFractionalCadences[] = $rawFractional !== null ? ($rawFractional / 128.0) : null;
                $state->recordFitTimestamps[] = $fitTs ?? 0;
            }
        } elseif ($globalMsg === self::MSG_GPS_METADATA) {
            $gpsAltitude = $this->extractGpsAltitude($fields);

            if ($gpsAltitude !== null) {
                $fitTs = $this->fieldInt($fields, 253);

                if ($fitTs !== null) {
                    $state->gpsAltitudeByFitTs[$fitTs] = $gpsAltitude;
                } else {
                    $state->pendingGpsAltitude = $gpsAltitude;
                }
            }
        } elseif ($globalMsg === self::MSG_LAP) {
            $state->rawLaps[] = $fields;
        } elseif ($globalMsg === self::MSG_FILE_ID) {
            $state->fileId = $fields;
        } elseif ($globalMsg === self::MSG_USER_PROFILE) {
            $state->userProfile = $fields;
        } elseif ($globalMsg === self::MSG_ZONES_TARGET) {
            $state->zonesTarget = $fields;
        } elseif ($globalMsg === self::MSG_SESSION) {
            $state->session = $fields;
        } elseif ($globalMsg === self::MSG_WORKOUT) {
            $state->workout = $fields;
        } elseif ($globalMsg === self::MSG_WORKOUT_STEP) {
            $state->workoutSteps[] = $fields;
        } elseif ($globalMsg === self::MSG_TIME_IN_ZONE) {
            $state->timeInZones[] = $fields;
        } elseif ($globalMsg === self::MSG_SPLIT) {
            $state->rawSplits[] = $fields;
        } elseif ($globalMsg === self::MSG_SPLIT_SUMMARY) {
            $state->rawSplitSummaries[] = $fields;
        } elseif ($globalMsg === self::MSG_JUMP) {
            $state->rawJumps[] = $fields;
        } elseif ($globalMsg === self::MSG_EVENT) {
            $state->rawEvents[] = $fields;
        } elseif ($globalMsg === self::MSG_DEVICE_INFO) {
            $state->rawDeviceInfos[] = $fields;
        } elseif ($globalMsg === self::MSG_BATTERY) {
            $state->rawBatteries[] = $fields;
        } elseif ($globalMsg === self::MSG_PHYSIO_METRICS) {
            $state->physioMetrics = $fields;
        } elseif ($globalMsg === self::MSG_SENSOR) {
            $state->rawSensors[] = $fields;
        } elseif ($globalMsg === self::MSG_WEATHER_SNAPSHOT) {
            $state->rawWeatherSnapshots[] = $fields;
        }
    }

    /**
     * @param  array{
     *     global_msg: int,
     *     big_endian: bool,
     *     fields: list<array{num: int, size: int, base_type: int}>,
     *     dev_size: int,
     *     data_size: int
     * }  $definition
     * @return array<int, mixed>
     */
    private function readDataFields(string $binary, int $startOffset, array $definition): array
    {
        $fields = [];
        $cursor = $startOffset;
        $isBigEndian = $definition['big_endian'];
        $allowedFields = match ($definition['global_msg']) {
            self::MSG_RECORD => self::RECORD_FIELD_NUMS,
            self::MSG_GPS_METADATA => self::GPS_METADATA_FIELD_NUMS,
            self::MSG_LAP,
            self::MSG_FILE_ID,
            self::MSG_USER_PROFILE,
            self::MSG_ZONES_TARGET,
            self::MSG_SESSION,
            self::MSG_EVENT,
            self::MSG_DEVICE_INFO,
            self::MSG_WORKOUT,
            self::MSG_WORKOUT_STEP,
            self::MSG_BATTERY,
            self::MSG_PHYSIO_METRICS,
            self::MSG_SENSOR,
            self::MSG_TIME_IN_ZONE,
            self::MSG_JUMP,
            self::MSG_WEATHER_SNAPSHOT,
            self::MSG_SPLIT,
            self::MSG_SPLIT_SUMMARY => null,
            default => self::TIMESTAMP_ONLY_FIELD_NUMS,
        };

        foreach ($definition['fields'] as $fieldDef) {
            $size = $fieldDef['size'];
            $fieldNum = $fieldDef['num'];

            if ($allowedFields !== null && ! isset($allowedFields[$fieldNum])) {
                $cursor += $size;

                continue;
            }

            $raw = substr($binary, $cursor, $size);
            $cursor += $size;

            $decoded = $this->decodeFieldValue($raw, $fieldDef['base_type'], $isBigEndian);

            if ($decoded !== null) {
                $fields[$fieldNum] = $decoded;
            }
        }

        return $fields;
    }

    private function decodeFieldValue(string $raw, int $baseType, bool $isBigEndian): mixed
    {
        $size = strlen($raw);

        if ($size === 0) {
            return null;
        }

        $typeNum = $baseType & 0x1F;

        if ($typeNum === 7) {
            $nullPos = strpos($raw, "\0");
            $value = $nullPos !== false ? substr($raw, 0, $nullPos) : $raw;

            return $value !== '' ? $value : null;
        }

        if ($typeNum === 13) {
            if ($raw === str_repeat("\xFF", $size)) {
                return null;
            }

            return $size === 1 ? ord($raw[0]) : $raw;
        }

        $unitSize = $this->baseTypeSize($typeNum);

        if ($unitSize === 0 || $size < $unitSize) {
            return null;
        }

        if ($size === $unitSize) {
            return $this->decodeScalar($raw, $typeNum, $isBigEndian);
        }

        if ($size % $unitSize !== 0) {
            return null;
        }

        $values = [];
        $count = intdiv($size, $unitSize);

        for ($i = 0; $i < $count; $i++) {
            $chunk = substr($raw, $i * $unitSize, $unitSize);
            $values[] = $this->decodeScalar($chunk, $typeNum, $isBigEndian);
        }

        foreach ($values as $value) {
            if ($value !== null) {
                return $values;
            }
        }

        return null;
    }

    private function baseTypeSize(int $typeNum): int
    {
        return match ($typeNum) {
            0, 1, 2, 10, 13 => 1,
            3, 4, 11 => 2,
            5, 6, 8, 12 => 4,
            9, 14, 15, 16 => 8,
            default => 0,
        };
    }

    private function decodeScalar(string $raw, int $typeNum, bool $isBigEndian): int|float|null
    {
        return match ($typeNum) {
            0, 2 => $this->decodeUint8($raw, invalidSentinel: 0xFF),
            10 => $this->decodeUint8($raw, invalidSentinel: 0x00),
            1 => $this->decodeSint8($raw),
            3 => $this->decodeSint16($raw, $isBigEndian),
            4 => $this->decodeUint16($raw, $isBigEndian, invalidSentinel: 0xFFFF),
            11 => $this->decodeUint16($raw, $isBigEndian, invalidSentinel: 0x0000),
            5 => $this->decodeSint32($raw, $isBigEndian),
            6 => $this->decodeUint32($raw, $isBigEndian, invalidSentinel: 0xFFFFFFFF),
            12 => $this->decodeUint32($raw, $isBigEndian, invalidSentinel: 0x00000000),
            8 => $this->decodeFloat32($raw, $isBigEndian),
            9 => $this->decodeFloat64($raw, $isBigEndian),
            14 => $this->decodeSint64($raw, $isBigEndian),
            15 => $this->decodeUint64($raw, $isBigEndian, invalidBytes: "\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF"),
            16 => $this->decodeUint64($raw, $isBigEndian, invalidBytes: "\x00\x00\x00\x00\x00\x00\x00\x00"),
            default => null,
        };
    }

    private function decodeUint8(string $raw, int $invalidSentinel): ?int
    {
        $value = ord($raw[0]);

        return $value === $invalidSentinel ? null : $value;
    }

    private function decodeSint8(string $raw): ?int
    {
        $value = ord($raw[0]);

        if ($value === 0x7F) {
            return null;
        }

        return $value >= 0x80 ? $value - 0x100 : $value;
    }

    private function decodeSint16(string $raw, bool $isBigEndian): ?int
    {
        $unsigned = $this->unpackUint16($raw, $isBigEndian);

        if ($unsigned === 0x7FFF) {
            return null;
        }

        return $unsigned >= 0x8000 ? $unsigned - 0x10000 : $unsigned;
    }

    private function decodeUint16(string $raw, bool $isBigEndian, int $invalidSentinel): ?int
    {
        $value = $this->unpackUint16($raw, $isBigEndian);

        return $value === $invalidSentinel ? null : $value;
    }

    private function decodeSint32(string $raw, bool $isBigEndian): ?int
    {
        $unsigned = $this->unpackUint32($raw, $isBigEndian);

        if ($unsigned === 0x7FFFFFFF) {
            return null;
        }

        return $unsigned >= 0x80000000 ? $unsigned - 0x100000000 : $unsigned;
    }

    private function decodeUint32(string $raw, bool $isBigEndian, int $invalidSentinel): ?int
    {
        $value = $this->unpackUint32($raw, $isBigEndian);

        return $value === $invalidSentinel ? null : $value;
    }

    private function decodeFloat32(string $raw, bool $isBigEndian): ?float
    {
        if ($this->unpackUint32($raw, $isBigEndian) === 0xFFFFFFFF) {
            return null;
        }

        $unpacked = unpack($isBigEndian ? 'Gvalue' : 'gvalue', $raw);

        if ($unpacked === false || ! isset($unpacked['value']) || ! is_float($unpacked['value'])) {
            return null;
        }

        $value = $unpacked['value'];

        return is_nan($value) || is_infinite($value) ? null : $value;
    }

    private function decodeFloat64(string $raw, bool $isBigEndian): ?float
    {
        if ($raw === "\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF") {
            return null;
        }

        $unpacked = unpack($isBigEndian ? 'Evalue' : 'evalue', $raw);

        if ($unpacked === false || ! isset($unpacked['value']) || ! is_float($unpacked['value'])) {
            return null;
        }

        $value = $unpacked['value'];

        return is_nan($value) || is_infinite($value) ? null : $value;
    }

    private function decodeSint64(string $raw, bool $isBigEndian): ?int
    {
        $value = $this->unpackInt64($raw, $isBigEndian);

        return $value === PHP_INT_MAX ? null : $value;
    }

    private function decodeUint64(string $raw, bool $isBigEndian, string $invalidBytes): ?int
    {
        if ($raw === $invalidBytes) {
            return null;
        }

        return $this->unpackInt64($raw, $isBigEndian);
    }

    private function unpackUint16(string $raw, bool $isBigEndian): int
    {
        $unpacked = unpack($isBigEndian ? 'nvalue' : 'vvalue', $raw);

        return $unpacked !== false && isset($unpacked['value']) && is_int($unpacked['value'])
            ? $unpacked['value']
            : 0;
    }

    private function unpackUint32(string $raw, bool $isBigEndian): int
    {
        $unpacked = unpack($isBigEndian ? 'Nvalue' : 'Vvalue', $raw);

        return $unpacked !== false && isset($unpacked['value']) && is_int($unpacked['value'])
            ? $unpacked['value']
            : 0;
    }

    private function unpackInt64(string $raw, bool $isBigEndian): int
    {
        $unpacked = unpack($isBigEndian ? 'Jvalue' : 'Pvalue', $raw);

        return $unpacked !== false && isset($unpacked['value']) && is_int($unpacked['value'])
            ? $unpacked['value']
            : 0;
    }

    /**
     * @param  array<int, mixed>  $raw
     * @return FitRecord|null
     */
    private function normalizeRecord(array $raw, ?int &$firstUnixTimestamp): ?array
    {
        $fitTimestamp = $this->fieldInt($raw, 253);

        if ($fitTimestamp === null) {
            return null;
        }

        $unixTimestamp = $fitTimestamp + self::FIT_EPOCH_OFFSET;

        if ($firstUnixTimestamp === null) {
            $firstUnixTimestamp = $unixTimestamp;
        }

        $elapsedTime = (float) max(0, $unixTimestamp - $firstUnixTimestamp);

        $rawLat = $this->fieldInt($raw, 0);
        $rawLng = $this->fieldInt($raw, 1);
        $lat = $rawLat !== null ? round($rawLat * self::SEMICIRCLE_TO_DEGREES, 7) : null;
        $lng = $rawLng !== null ? round($rawLng * self::SEMICIRCLE_TO_DEGREES, 7) : null;

        if ($lat !== null && ($lat < -90.0 || $lat > 90.0)) {
            $lat = null;
        }

        if ($lng !== null && ($lng < -180.0 || $lng > 180.0)) {
            $lng = null;
        }

        $enhancedAltitude = $this->fieldNumber($raw, 78);
        $legacyAltitude = $this->fieldNumber($raw, 2);
        $rawAltitude = $enhancedAltitude ?? $legacyAltitude;
        $altitude = $rawAltitude !== null ? round(($rawAltitude / 5.0) - 500.0, 2) : null;

        $rawDistance = $this->fieldNumber($raw, 5);
        $distance = $rawDistance !== null ? round($rawDistance / 100.0, 2) : null;

        $enhancedSpeed = $this->fieldNumber($raw, 73);
        $legacySpeed = $this->fieldNumber($raw, 6);
        $rawSpeed = $enhancedSpeed ?? $legacySpeed;
        $speed = $rawSpeed !== null ? round($rawSpeed / 1000.0, 3) : null;

        $rawGapSpeed = $this->fieldNumber($raw, 140);
        $gapSpeed = $rawGapSpeed !== null && $rawGapSpeed > 0.0 ? round($rawGapSpeed / 1000.0, 3) : null;

        $rawStaminaPotential = $this->fieldInt($raw, 137);
        $staminaPotential = $rawStaminaPotential !== null && $rawStaminaPotential <= 100
            ? $rawStaminaPotential
            : null;

        $rawStamina = $this->fieldInt($raw, 138);
        $stamina = $rawStamina !== null && $rawStamina <= 100
            ? $rawStamina
            : null;

        $rawPerfCondition = $this->fieldInt($raw, 90);
        $perfCondition = $rawPerfCondition !== null && $rawPerfCondition >= -20 && $rawPerfCondition <= 20
            ? $rawPerfCondition
            : null;

        $rawStepLength = $this->fieldNumber($raw, 85);
        $strideLength = $rawStepLength !== null && $rawStepLength > 0.0
            ? round($rawStepLength / 10000.0, 3)
            : null;

        $rawVertOsc = $this->fieldNumber($raw, 39);
        $vertOsc = $rawVertOsc !== null && $rawVertOsc > 0.0
            ? round($rawVertOsc / 100.0, 2)
            : null;

        $rawVertRatio = $this->fieldNumber($raw, 83);
        $vertRatio = $rawVertRatio !== null && $rawVertRatio > 0.0
            ? round($rawVertRatio / 100.0, 2)
            : null;

        $rawGct = $this->fieldNumber($raw, 41);
        $gct = $rawGct !== null && $rawGct > 0.0
            ? round($rawGct / 10.0, 1)
            : null;

        $rawResp = $this->fieldNumber($raw, 108);
        $respiration = $rawResp !== null && $rawResp > 0.0
            ? round($rawResp / 100.0, 1)
            : null;

        $rawTemp = $this->fieldNumber($raw, 13);
        $temperature = $rawTemp !== null && $rawTemp >= -50.0 && $rawTemp <= 80.0
            ? round($rawTemp, 1)
            : null;

        $leftBalance = $this->decodeLeftBalance($this->fieldInt($raw, 30));

        $rawLeftTe = $this->fieldNumber($raw, 43);
        $leftTe = $rawLeftTe !== null && $rawLeftTe <= 200.0 ? round($rawLeftTe / 2.0, 1) : null;

        $rawRightTe = $this->fieldNumber($raw, 44);
        $rightTe = $rawRightTe !== null && $rawRightTe <= 200.0 ? round($rawRightTe / 2.0, 1) : null;

        $rawLeftPs = $this->fieldNumber($raw, 45);
        $leftPs = $rawLeftPs !== null && $rawLeftPs <= 200.0 ? round($rawLeftPs / 2.0, 1) : null;

        $rawRightPs = $this->fieldNumber($raw, 46);
        $rightPs = $rawRightPs !== null && $rawRightPs <= 200.0 ? round($rawRightPs / 2.0, 1) : null;

        $rawGrit = $this->fieldNumber($raw, 114);
        $grit = $rawGrit !== null && $rawGrit >= 0.0 ? round($rawGrit, 2) : null;

        $rawFlow = $this->fieldNumber($raw, 115);
        $flow = $rawFlow !== null && $rawFlow >= 0.0 ? round($rawFlow, 2) : null;

        $rawWristHr = $this->fieldInt($raw, 136);
        $wristHr = $rawWristHr !== null && $rawWristHr >= 30 && $rawWristHr <= 250 ? $rawWristHr : null;

        $rawBodyBattery = $this->fieldInt($raw, 143);
        $bodyBattery = $rawBodyBattery !== null && $rawBodyBattery <= 100 ? $rawBodyBattery : null;

        $record = [
            'time' => $elapsedTime,
            'distance' => $distance,
            'altitude' => $altitude,
            'speed' => $speed,
            'hr' => $this->fieldInt($raw, 3),
            'cadence' => $this->fieldInt($raw, 4),
            'power' => $this->fieldInt($raw, 7),
            'lat' => $lat,
            'lng' => $lng,
        ];

        $optionalIntFields = [
            'stamina' => $stamina,
            'stamina_potential' => $staminaPotential,
            'performance_condition' => $perfCondition,
            'wrist_hr' => $wristHr,
            'body_battery' => $bodyBattery,
        ];

        foreach ($optionalIntFields as $key => $value) {
            if ($value !== null) {
                $record[$key] = $value;
            }
        }

        $optionalFloatFields = [
            'gap_speed' => $gapSpeed,
            'stride_length' => $strideLength,
            'vertical_oscillation' => $vertOsc,
            'vertical_ratio' => $vertRatio,
            'gct' => $gct,
            'respiration' => $respiration,
            'temperature' => $temperature,
            'left_balance' => $leftBalance,
            'left_te' => $leftTe,
            'right_te' => $rightTe,
            'left_ps' => $leftPs,
            'right_ps' => $rightPs,
            'grit' => $grit,
            'flow' => $flow,
        ];

        foreach ($optionalFloatFields as $key => $value) {
            if ($value !== null) {
                $record[$key] = $value;
            }
        }

        return $record;
    }

    /**
     * @param  array<int, mixed>  $fields
     */
    private function extractGpsAltitude(array $fields): ?float
    {
        $rawAlt = $this->fieldNumber($fields, 3);

        return $rawAlt !== null ? round(($rawAlt / 5.0) - 500.0, 2) : null;
    }

    /**
     * Attach MSG 160 GPS altitude entries (timestamped or paired by arrival order) in a single pass.
     *
     * @return list<FitRecord>
     */
    private function attachGpsAltitude(FitParseState $state): array
    {
        $records = $state->records;

        if ($state->gpsAltitudeByFitTs === [] && $state->gpsAltitudeByRecordIndex === []) {
            return $records;
        }

        foreach ($records as $idx => $record) {
            $fitTs = $state->recordFitTimestamps[$idx] ?? 0;

            if ($fitTs > 0 && isset($state->gpsAltitudeByFitTs[$fitTs])) {
                $records[$idx]['gps_altitude'] = $state->gpsAltitudeByFitTs[$fitTs];
            } elseif (isset($state->gpsAltitudeByRecordIndex[$idx])) {
                $records[$idx]['gps_altitude'] = $state->gpsAltitudeByRecordIndex[$idx];
            }
        }

        return $records;
    }

    private function decodeLeftBalance(?int $raw): ?float
    {
        if ($raw === null) {
            return null;
        }

        $pct = $raw & 0x7F;

        if ($pct > 100) {
            return null;
        }

        $isRight = ($raw & 0x80) !== 0;

        return (float) ($isRight ? (100 - $pct) : $pct);
    }

    /**
     * Decode uint16 left_right_balance_100 used in FIT lap (f34) and session (f37) messages.
     */
    private function decodeUint16LeftBalance(?int $raw): ?float
    {
        if ($raw === null || $raw < 0) {
            return null;
        }

        $pct = ($raw & 0x3FFF) / 100.0;

        if ($pct > 100.0) {
            return null;
        }

        $isRight = ($raw & 0x8000) !== 0;

        return round($isRight ? (100.0 - $pct) : $pct, 2);
    }

    /**
     * @param  array<int, mixed>|null  $session
     */
    private function isDoubleCadenceSport(?array $session): bool
    {
        if ($session === null) {
            return false;
        }

        $sport = $this->fieldInt($session, 5);

        return $sport !== null && in_array($sport, self::DOUBLE_CADENCE_SPORTS, true);
    }

    /**
     * @param  array<int, mixed>|null  $session
     */
    private function isCyclingSport(?array $session): bool
    {
        if ($session === null) {
            return false;
        }

        $sport = $this->fieldInt($session, 5);

        return $sport !== null && in_array($sport, self::CYCLING_SPORTS, true);
    }

    /**
     * @param  array<int, mixed>|null  $session
     */
    private function isRunningSport(?array $session): bool
    {
        if ($session === null) {
            return false;
        }

        return $this->fieldInt($session, 5) === 1;
    }

    /**
     * @param  array<int, mixed>|null  $session
     */
    private function isMtbOrOffroadSport(?array $session): bool
    {
        if ($session === null) {
            return false;
        }

        $sport = $this->fieldInt($session, 5);
        $subSport = $this->fieldInt($session, 6);

        return $sport !== null
            && in_array($sport, self::CYCLING_SPORTS, true)
            && $subSport !== null
            && in_array($subSport, self::OFFROAD_CYCLING_SUB_SPORTS, true);
    }

    /**
     * @param  list<FitRecord>  $records
     */
    private function hasPositivePower(array $records): bool
    {
        foreach ($records as $record) {
            if ($record['power'] !== null && $record['power'] > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve max HR for decoding %max-HR workout step targets.
     *
     * @param  list<FitRecord>  $records
     * @param  array<string, mixed>  $sessionMetadata
     * @param  list<array<int, mixed>>  $timeInZones
     * @param  array<int, mixed>|null  $zonesTarget
     */
    private function resolveMaxHrForTargets(
        array $records,
        array $sessionMetadata,
        array $timeInZones,
        ?array $zonesTarget,
    ): ?int {
        if ($zonesTarget !== null) {
            $maxHr = $this->fieldInt($zonesTarget, 1);
            if ($maxHr !== null && $maxHr >= 100 && $maxHr <= 230) {
                return $maxHr;
            }
        }

        foreach ($timeInZones as $tiz) {
            if ($this->fieldInt($tiz, 0) === self::MSG_SESSION) {
                $maxHr = $this->fieldInt($tiz, 11);
                if ($maxHr !== null && $maxHr >= 100 && $maxHr <= 230) {
                    return $maxHr;
                }
            }
        }

        if (isset($sessionMetadata['max_hr']) && is_int($sessionMetadata['max_hr']) && $sessionMetadata['max_hr'] >= 100) {
            return $sessionMetadata['max_hr'];
        }

        $maxHr = null;
        foreach ($records as $record) {
            if ($record['hr'] !== null && $record['hr'] >= 100) {
                $maxHr = $maxHr === null ? $record['hr'] : max($maxHr, $record['hr']);
            }
        }

        return $maxHr;
    }

    /**
     * @param  array<string, mixed>  $sessionSummary
     */
    private function resolveFtp(array $sessionSummary): ?float
    {
        $ftp = $sessionSummary['ftp'] ?? $sessionSummary['threshold_power'] ?? null;

        return (is_float($ftp) || is_int($ftp)) && $ftp > 0 ? (float) $ftp : null;
    }

    /**
     * FIT running/walking/hiking cadence is recorded per-foot (0..127 strides/min + fractional_cadence/128).
     * Double single-foot values (<= 127) to steps per minute while leaving already-doubled values untouched.
     *
     * @param  list<FitRecord>  $records
     * @param  list<?float>  $fractionalCadences
     * @return list<FitRecord>
     */
    private function applyRunningCadenceNormalization(
        array $records,
        array $fractionalCadences,
        bool $isDoubleCadenceSport,
    ): array {
        if (! $isDoubleCadenceSport) {
            return $records;
        }

        foreach ($records as $index => $record) {
            $cadence = $record['cadence'];

            if ($cadence !== null && $cadence > 0 && $cadence <= 127) {
                $fractional = $fractionalCadences[$index] ?? 0.0;
                $records[$index]['cadence'] = (int) round(($cadence + $fractional) * 2.0);
            }
        }

        return $records;
    }

    /**
     * @param  list<FitRecord>  $records
     * @return list<FitRecord>
     */
    private function populateHaversineDistanceIfMissing(array $records): array
    {
        foreach ($records as $record) {
            if ($record['distance'] !== null) {
                return $records;
            }
        }

        $cumulativeMeters = 0.0;
        $prevLat = null;
        $prevLng = null;

        foreach ($records as $index => $record) {
            $lat = $record['lat'];
            $lng = $record['lng'];

            if ($lat === null || $lng === null) {
                continue;
            }

            if ($prevLat !== null && $prevLng !== null) {
                $cumulativeMeters += $this->haversineMeters($prevLat, $prevLng, $lat, $lng);
            }

            $records[$index]['distance'] = round($cumulativeMeters, 2);
            $prevLat = $lat;
            $prevLng = $lng;
        }

        return $records;
    }

    /**
     * @param  list<FitRecord>  $records
     * @param  list<?float>  $grades
     * @param  list<FitSurfaceSegment>  $surfaceSegments
     * @param  list<FitTrailSection>  $trailSections
     * @param  list<float>  $wPrimeSeries
     * @return list<FitSeriesPoint>
     */
    private function buildDownsampledSeries(
        array $records,
        array $grades,
        array $surfaceSegments = [],
        array $trailSections = [],
        bool $isCycling = false,
        bool $isRunning = false,
        array $wPrimeSeries = [],
    ): array {
        $count = count($records);

        if ($count === 0) {
            return [];
        }

        $includeWristHr = $this->shouldIncludeWristHr($records);
        $surfaceCursor = 0;
        $trailCursor = 0;

        if ($count <= self::MAX_SERIES_POINTS) {
            $series = [];

            foreach ($records as $index => $record) {
                $point = $this->buildSeriesPoint($record, $grades[$index] ?? null, $includeWristHr);
                $point = $this->enrichSeriesPoint(
                    $point,
                    $surfaceSegments,
                    $surfaceCursor,
                    $trailSections,
                    $trailCursor,
                    $isCycling,
                    $isRunning,
                    $wPrimeSeries[$index] ?? null,
                );
                $series[] = $point;
            }

            return $series;
        }

        $series = [];
        $lastIndex = $count - 1;
        $maxSteps = self::MAX_SERIES_POINTS - 1;

        for ($step = 0; $step < self::MAX_SERIES_POINTS; $step++) {
            $index = (int) round(($step * $lastIndex) / $maxSteps);
            $prevIndex = $step > 0 ? (int) round((($step - 1) * $lastIndex) / $maxSteps) : 0;
            $nextIndex = $step < $maxSteps ? (int) round((($step + 1) * $lastIndex) / $maxSteps) : $lastIndex;

            // Strictly disjoint partition covering [0..$lastIndex]
            $binStart = $step === 0 ? 0 : ((int) floor(($prevIndex + $index) / 2) + 1);
            $binEnd = $step === $maxSteps ? $lastIndex : (int) floor(($index + $nextIndex) / 2);

            $point = $this->buildSeriesPoint($records[$index], $grades[$index] ?? null, $includeWristHr);

            // Normalize grit to per-second rate (grit/s) so short and long rides share the same scale
            $gritSum = $this->sumBinMetric($records, $binStart, $binEnd, 'grit');
            if ($gritSum !== null) {
                $tailStep = $binEnd < $lastIndex
                    ? min(10.0, max(1.0, $records[$binEnd + 1]['time'] - $records[$binEnd]['time']))
                    : 1.0;
                $binDurationSeconds = max(1.0, ($records[$binEnd]['time'] - $records[$binStart]['time']) + $tailStep);
                $point['grit'] = round($gritSum / $binDurationSeconds, 2);
            } else {
                unset($point['grit']);
            }

            // Mean flow across the bin including zeros to match Garmin session avg_flow
            $avgFlow = $this->averageBinMetric($records, $binStart, $binEnd, 'flow', positiveOnly: false);
            if ($avgFlow !== null) {
                $point['flow'] = round($avgFlow, 2);
            } else {
                unset($point['flow']);
            }

            // Bin-average power (including zeros) and speed across the bin
            $avgPower = $this->averageBinMetric($records, $binStart, $binEnd, 'power');
            if ($avgPower !== null) {
                $point['power'] = (int) round($avgPower);
            }

            $avgSpeed = $this->averageBinMetric($records, $binStart, $binEnd, 'speed');
            if ($avgSpeed !== null) {
                $point['speed'] = round($avgSpeed, 3);
            }

            // Bin-average positive cadence across the bin
            $avgCadence = $this->averageBinMetric($records, $binStart, $binEnd, 'cadence', positiveOnly: true);
            if ($avgCadence !== null) {
                $point['cadence'] = (int) round($avgCadence);
            }

            // Bin-average positive running/physiology streams across the bin
            $positiveFloatMetrics = [
                'gap_speed' => 3,
                'stride_length' => 3,
                'vertical_oscillation' => 2,
                'vertical_ratio' => 2,
                'gct' => 1,
                'respiration' => 1,
            ];

            foreach ($positiveFloatMetrics as $metricKey => $precision) {
                $avgVal = $this->averageBinMetric($records, $binStart, $binEnd, $metricKey, positiveOnly: true);
                if ($avgVal !== null) {
                    $point[$metricKey] = round($avgVal, $precision);
                } else {
                    unset($point[$metricKey]);
                }
            }

            // Bucket-average noisy cycling pedaling metrics across the downsampled window
            $avgBalance = $this->averageBinMetric($records, $binStart, $binEnd, 'left_balance', minVal: 25.0, maxVal: 75.0, requirePower: true);
            if ($avgBalance !== null) {
                $point['left_balance'] = round($avgBalance, 1);
            } else {
                unset($point['left_balance']);
            }

            foreach (['left_te', 'right_te', 'left_ps', 'right_ps'] as $metricKey) {
                $avgMetric = $this->averageBinMetric($records, $binStart, $binEnd, $metricKey, minVal: 0.1, maxVal: 100.0, requirePower: true);
                if ($avgMetric !== null) {
                    $point[$metricKey] = round($avgMetric, 1);
                } else {
                    unset($point[$metricKey]);
                }
            }

            $point = $this->enrichSeriesPoint(
                $point,
                $surfaceSegments,
                $surfaceCursor,
                $trailSections,
                $trailCursor,
                $isCycling,
                $isRunning,
                $wPrimeSeries[$index] ?? null,
            );

            $series[] = $point;
        }

        return $series;
    }

    /**
     * Only expose wrist_hr on the downsampled series when it meaningfully differs from primary HR (>= 10 samples).
     *
     * @param  list<FitRecord>  $records
     */
    private function shouldIncludeWristHr(array $records): bool
    {
        $diffCount = 0;

        foreach ($records as $record) {
            if (isset($record['wrist_hr']) && $record['hr'] !== null && $record['wrist_hr'] !== $record['hr']) {
                $diffCount++;

                if ($diffCount >= 10) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  FitSeriesPoint  $point
     * @param  list<FitSurfaceSegment>  $surfaceSegments
     * @param  list<FitTrailSection>  $trailSections
     * @return FitSeriesPoint
     */
    private function enrichSeriesPoint(
        array $point,
        array $surfaceSegments,
        int &$surfaceCursor,
        array $trailSections,
        int &$trailCursor,
        bool $isCycling,
        bool $isRunning,
        ?float $wPrimeBalPct,
    ): array {
        $time = $point['time'];

        $surfaceCount = count($surfaceSegments);
        while ($surfaceCursor < $surfaceCount && $surfaceSegments[$surfaceCursor]['end_time'] < $time) {
            $surfaceCursor++;
        }

        if (
            $surfaceCursor < $surfaceCount
            && $surfaceSegments[$surfaceCursor]['start_time'] <= $time
            && $time <= $surfaceSegments[$surfaceCursor]['end_time']
        ) {
            $point['surface_type'] = $surfaceSegments[$surfaceCursor]['surface'];
        }

        $trailCount = count($trailSections);
        while ($trailCursor < $trailCount && $trailSections[$trailCursor]['end_time'] < $time) {
            $trailCursor++;
        }

        if (
            $trailCursor < $trailCount
            && $trailSections[$trailCursor]['start_time'] <= $time
            && $time <= $trailSections[$trailCursor]['end_time']
            && $trailSections[$trailCursor]['difficulty_tier'] !== null
        ) {
            $point['trail_difficulty'] = $trailSections[$trailCursor]['difficulty_tier'];
        }

        if ($wPrimeBalPct !== null) {
            $point['w_prime_bal_pct'] = $wPrimeBalPct;
        }

        if ($isCycling && $point['power'] !== null && $point['cadence'] !== null) {
            $torque = CyclingAnalyticsCalculator::computeTorqueNm((float) $point['power'], (float) $point['cadence']);

            if ($torque !== null) {
                $point['torque_nm'] = round($torque, 1);
            }
        }

        if ($isRunning && $point['cadence'] !== null && isset($point['gct'])) {
            $flightTimeMs = RunningAnalyticsCalculator::computeFlightTimeMs((float) $point['cadence'], $point['gct']);
            $dutyFactorPct = RunningAnalyticsCalculator::computeDutyFactorPct((float) $point['cadence'], $point['gct']);

            if ($flightTimeMs !== null && $dutyFactorPct !== null) {
                $point['flight_time_ms'] = round($flightTimeMs, 1);
                $point['duty_factor_pct'] = round($dutyFactorPct, 1);
            }
        }

        return $point;
    }

    /**
     * Sum an optional numeric metric across a record index window [start..end].
     *
     * @param  list<FitRecord>  $records
     * @param  'grit'  $key
     */
    private function sumBinMetric(array $records, int $start, int $end, string $key): ?float
    {
        $sum = 0.0;
        $count = 0;

        for ($i = $start; $i <= $end; $i++) {
            if (! isset($records[$i][$key])) {
                continue;
            }

            $sum += $records[$i][$key];
            $count++;
        }

        return $count > 0 ? $sum : null;
    }

    /**
     * Average a numeric record field across a record index window [start..end].
     *
     * @param  list<FitRecord>  $records
     * @param  'power'|'speed'|'cadence'|'flow'|'gap_speed'|'stride_length'|'vertical_oscillation'|'vertical_ratio'|'gct'|'respiration'|'left_balance'|'left_te'|'right_te'|'left_ps'|'right_ps'  $key
     */
    private function averageBinMetric(
        array $records,
        int $start,
        int $end,
        string $key,
        ?float $minVal = null,
        ?float $maxVal = null,
        bool $positiveOnly = false,
        bool $requirePower = false,
    ): ?float {
        $sum = 0.0;
        $count = 0;

        for ($i = $start; $i <= $end; $i++) {
            $val = $records[$i][$key] ?? null;

            if ($val === null) {
                continue;
            }

            if ($requirePower && ($records[$i]['power'] === null || $records[$i]['power'] <= 0)) {
                continue;
            }

            if ($positiveOnly && $val <= 0) {
                continue;
            }

            if ($minVal !== null && $val < $minVal) {
                continue;
            }

            if ($maxVal !== null && $val > $maxVal) {
                continue;
            }

            $sum += $val;
            $count++;
        }

        return $count > 0 ? ($sum / $count) : null;
    }

    /**
     * @param  FitRecord  $record
     * @return FitSeriesPoint
     */
    private function buildSeriesPoint(array $record, ?float $grade, bool $includeWristHr = false): array
    {
        $point = [
            'time' => $record['time'],
            'distance' => $record['distance'],
            'altitude' => $record['altitude'],
            'speed' => $record['speed'],
            'hr' => $record['hr'],
            'cadence' => $record['cadence'],
            'power' => $record['power'],
            'grade' => $grade,
            'lat' => $record['lat'],
            'lng' => $record['lng'],
        ];

        foreach (['stamina', 'stamina_potential', 'performance_condition', 'body_battery'] as $key) {
            if (isset($record[$key])) {
                $point[$key] = $record[$key];
            }
        }

        foreach ([
            'gap_speed',
            'stride_length',
            'vertical_oscillation',
            'vertical_ratio',
            'gct',
            'respiration',
            'temperature',
            'left_balance',
            'left_te',
            'right_te',
            'left_ps',
            'right_ps',
            'grit',
            'flow',
            'gps_altitude',
        ] as $key) {
            if (isset($record[$key])) {
                $point[$key] = $record[$key];
            }
        }

        if ($includeWristHr && isset($record['wrist_hr'])) {
            $point['wrist_hr'] = $record['wrist_hr'];
        }

        return $point;
    }

    /**
     * Compute smoothed percentage grade for each record using a centered ~50m sliding distance window.
     *
     * @param  list<FitRecord>  $records
     * @return list<?float>
     */
    private function computeSmoothedGrades(array $records): array
    {
        $count = count($records);
        $grades = [];
        $halfWindowMeters = 25.0;
        $minSpanMeters = 10.0;

        $left = 0;
        $right = 0;

        for ($i = 0; $i < $count; $i++) {
            $dist = $records[$i]['distance'];
            $alt = $records[$i]['altitude'];

            if ($dist === null || $alt === null) {
                $grades[] = null;

                continue;
            }

            while ($left < $i) {
                $leftDist = $records[$left]['distance'];

                if ($leftDist === null || ($dist - $leftDist) > $halfWindowMeters) {
                    $left++;
                } else {
                    break;
                }
            }

            if ($right < $i) {
                $right = $i;
            }

            while ($right + 1 < $count) {
                $nextDist = $records[$right + 1]['distance'];

                if ($nextDist === null || ($nextDist - $dist) <= $halfWindowMeters) {
                    $right++;
                } else {
                    break;
                }
            }

            $leftIndex = $left;
            while ($leftIndex < $i && ($records[$leftIndex]['distance'] === null || $records[$leftIndex]['altitude'] === null)) {
                $leftIndex++;
            }

            $rightIndex = $right;
            while ($rightIndex > $i && ($records[$rightIndex]['distance'] === null || $records[$rightIndex]['altitude'] === null)) {
                $rightIndex--;
            }

            $leftDist = $records[$leftIndex]['distance'];
            $rightDist = $records[$rightIndex]['distance'];
            $leftAlt = $records[$leftIndex]['altitude'];
            $rightAlt = $records[$rightIndex]['altitude'];

            if ($leftDist === null || $rightDist === null || $leftAlt === null || $rightAlt === null) {
                $grades[] = null;

                continue;
            }

            $span = $rightDist - $leftDist;

            if ($span < $minSpanMeters) {
                $grades[] = null;

                continue;
            }

            $gradePct = (($rightAlt - $leftAlt) / $span) * 100.0;
            $gradePct = max(-40.0, min(40.0, $gradePct));
            $grades[] = round($gradePct, 1);
        }

        return $grades;
    }

    /**
     * Build a Douglas-Peucker simplified GNSS polyline capped at <= 400 points.
     *
     * @param  list<FitRecord>  $records
     * @return list<array{0: float, 1: float}>
     */
    private function buildSimplifiedPolyline(array $records): array
    {
        /** @var list<array{0: float, 1: float}> $points */
        $points = [];
        $prevLat = null;
        $prevLng = null;

        foreach ($records as $record) {
            $lat = $record['lat'];
            $lng = $record['lng'];

            if ($lat === null || $lng === null) {
                continue;
            }

            $roundedLat = round($lat, 6);
            $roundedLng = round($lng, 6);

            if ($prevLat === $roundedLat && $prevLng === $roundedLng) {
                continue;
            }

            $points[] = [$roundedLat, $roundedLng];
            $prevLat = $roundedLat;
            $prevLng = $roundedLng;
        }

        $count = count($points);

        if ($count <= 2) {
            return $points;
        }

        $epsilon = 0.00003;
        $simplified = $this->douglasPeucker($points, $epsilon);
        $iterations = 0;

        while (count($simplified) > self::MAX_POLYLINE_POINTS && $iterations < 24) {
            $epsilon *= 1.5;
            $simplified = $this->douglasPeucker($points, $epsilon);
            $iterations++;
        }

        if (count($simplified) <= self::MAX_POLYLINE_POINTS) {
            return $simplified;
        }

        $capped = [];
        $lastIndex = count($simplified) - 1;
        $maxSteps = self::MAX_POLYLINE_POINTS - 1;

        for ($step = 0; $step < self::MAX_POLYLINE_POINTS; $step++) {
            $index = (int) round(($step * $lastIndex) / $maxSteps);
            $capped[] = $simplified[$index];
        }

        return $capped;
    }

    /**
     * Iterative Douglas-Peucker line simplification.
     *
     * @param  list<array{0: float, 1: float}>  $points
     * @return list<array{0: float, 1: float}>
     */
    private function douglasPeucker(array $points, float $epsilon): array
    {
        $count = count($points);

        if ($count <= 2) {
            return $points;
        }

        $keep = array_fill(0, $count, false);
        $keep[0] = true;
        $keep[$count - 1] = true;

        /** @var list<array{0: int, 1: int}> $stack */
        $stack = [[0, $count - 1]];

        while ($stack !== []) {
            $segment = array_pop($stack);
            $start = $segment[0];
            $end = $segment[1];

            $maxDistance = 0.0;
            $furthestIndex = $start;

            for ($i = $start + 1; $i < $end; $i++) {
                $distance = $this->perpendicularDistance($points[$i], $points[$start], $points[$end]);

                if ($distance > $maxDistance) {
                    $maxDistance = $distance;
                    $furthestIndex = $i;
                }
            }

            if ($maxDistance > $epsilon) {
                $keep[$furthestIndex] = true;
                $stack[] = [$start, $furthestIndex];
                $stack[] = [$furthestIndex, $end];
            }
        }

        $result = [];

        for ($i = 0; $i < $count; $i++) {
            if ($keep[$i]) {
                $result[] = $points[$i];
            }
        }

        return $result;
    }

    /**
     * @param  array{0: float, 1: float}  $point
     * @param  array{0: float, 1: float}  $lineStart
     * @param  array{0: float, 1: float}  $lineEnd
     */
    private function perpendicularDistance(array $point, array $lineStart, array $lineEnd): float
    {
        $dx = $lineEnd[0] - $lineStart[0];
        $dy = $lineEnd[1] - $lineStart[1];
        $lineLengthSquared = ($dx * $dx) + ($dy * $dy);

        if ($lineLengthSquared === 0.0) {
            return hypot($point[0] - $lineStart[0], $point[1] - $lineStart[1]);
        }

        $t = (($point[0] - $lineStart[0]) * $dx + ($point[1] - $lineStart[1]) * $dy) / $lineLengthSquared;
        $t = max(0.0, min(1.0, $t));

        $projX = $lineStart[0] + ($t * $dx);
        $projY = $lineStart[1] + ($t * $dy);

        return hypot($point[0] - $projX, $point[1] - $projY);
    }

    /**
     * @param  list<array<int, mixed>>  $rawLaps
     * @param  list<array<int, mixed>>  $timeInZones
     * @return list<FitLap>
     */
    private function normalizeLaps(
        array $rawLaps,
        array $timeInZones,
        ?int $firstUnixTimestamp,
        bool $isDoubleCadenceSport = false,
    ): array {
        $zonesByLapIndex = [];

        foreach ($timeInZones as $zones) {
            if ($this->fieldInt($zones, 0) !== self::MSG_LAP) {
                continue;
            }

            $referenceIndex = $this->fieldInt($zones, 1);
            if ($referenceIndex !== null) {
                $zonesByLapIndex[$referenceIndex & self::MESSAGE_INDEX_MASK] = $zones;
            }
        }

        $laps = [];

        foreach ($rawLaps as $index => $raw) {
            $rawElapsed = $this->fieldNumber($raw, 7);
            $rawTimer = $this->fieldNumber($raw, 8);
            $rawDistance = $this->fieldNumber($raw, 9);
            $rawSpeed = $this->fieldNumber($raw, 110) ?? $this->fieldNumber($raw, 13);
            $rawMaxSpeed = $this->fieldNumber($raw, 111) ?? $this->fieldNumber($raw, 14);
            $rawGapSpeed = $this->fieldNumber($raw, 161);
            $rawAscent = $this->fieldNumber($raw, 21);
            $rawDescent = $this->fieldNumber($raw, 22);
            $avgCadence = $this->fieldInt($raw, 17);

            if ($isDoubleCadenceSport && $avgCadence !== null && $avgCadence > 0 && $avgCadence <= 127) {
                $fractional = $this->fieldInt($raw, 80);
                $avgCadence = (int) round(($avgCadence + (($fractional ?? 0) / 128.0)) * 2.0);
            }

            $maxCadence = $this->fieldInt($raw, 18);

            if ($isDoubleCadenceSport && $maxCadence !== null && $maxCadence > 0 && $maxCadence <= 127) {
                $maxFractional = $this->fieldInt($raw, 81);
                $maxCadence = (int) round(($maxCadence + (($maxFractional ?? 0) / 128.0)) * 2.0);
            }

            $gapSpeedMps = $rawGapSpeed !== null && $rawGapSpeed > 0.0 ? ($rawGapSpeed / 1000.0) : null;
            $gapSecondsPerKm = $gapSpeedMps !== null ? round(1000.0 / $gapSpeedMps, 2) : null;

            $lap = [
                'lap' => $index + 1,
                'distance_meters' => $rawDistance !== null ? round($rawDistance / 100.0, 2) : null,
                'duration_seconds' => $rawTimer !== null ? round($rawTimer / 1000.0, 2) : null,
                'elapsed_seconds' => $rawElapsed !== null ? round($rawElapsed / 1000.0, 2) : null,
                'avg_speed' => $rawSpeed !== null ? round($rawSpeed / 1000.0, 3) : null,
                'gap_seconds_per_km' => $gapSecondsPerKm,
                'avg_hr' => $this->fieldInt($raw, 15),
                'max_hr' => $this->fieldInt($raw, 16),
                'avg_cadence' => $avgCadence,
                'avg_power' => $this->fieldInt($raw, 19),
                'elevation_gain' => $rawAscent !== null ? round($rawAscent, 1) : null,
                'elevation_loss' => $rawDescent !== null ? round($rawDescent, 1) : null,
            ];

            $rawStartTs = $this->fieldInt($raw, 2);
            if ($rawStartTs !== null && $firstUnixTimestamp !== null) {
                $lap['start_time'] = (float) max(0, ($rawStartTs + self::FIT_EPOCH_OFFSET) - $firstUnixTimestamp);
            }

            $intensityCode = $this->fieldInt($raw, 23);
            if ($intensityCode !== null && isset(self::INTENSITY_MAP[$intensityCode])) {
                $lap['intensity'] = self::INTENSITY_MAP[$intensityCode];
            }

            $normalizedPower = $this->fieldInt($raw, 33);
            if ($normalizedPower !== null && $normalizedPower > 0) {
                $lap['normalized_power'] = $normalizedPower;
            }

            $maxPower = $this->fieldInt($raw, 20);
            if ($maxPower !== null && $maxPower > 0) {
                $lap['max_power'] = $maxPower;
            }

            if ($rawMaxSpeed !== null && $rawMaxSpeed > 0.0) {
                $lap['max_speed'] = round($rawMaxSpeed / 1000.0, 3);
            }

            $totalWork = $this->fieldNumber($raw, 41);
            if ($totalWork !== null && $totalWork >= 0.0) {
                $lap['total_work'] = round($totalWork, 1);
            }

            $calories = $this->fieldInt($raw, 11);
            if ($calories !== null && $calories >= 0) {
                $lap['calories'] = $calories;
            }

            if ($maxCadence !== null && $maxCadence > 0) {
                $lap['max_cadence'] = $maxCadence;
            }

            $vertOsc = $this->fieldNumber($raw, 77);
            if ($vertOsc !== null && $vertOsc > 0.0) {
                $lap['avg_vertical_oscillation'] = round($vertOsc / 100.0, 2);
            }

            $vertRatio = $this->fieldNumber($raw, 118);
            if ($vertRatio !== null && $vertRatio > 0.0) {
                $lap['avg_vertical_ratio'] = round($vertRatio / 100.0, 2);
            }

            $gct = $this->fieldNumber($raw, 79);
            if ($gct !== null && $gct > 0.0) {
                $lap['avg_ground_contact_time'] = round($gct / 10.0, 1);
            }

            $stride = $this->fieldNumber($raw, 120);
            if ($stride !== null && $stride > 0.0) {
                $lap['avg_stride_length'] = round($stride / 10000.0, 3);
            }

            $avgResp = $this->fieldNumber($raw, 136);
            if ($avgResp !== null && $avgResp > 0.0) {
                $lap['avg_respiration_rate'] = round($avgResp / 100.0, 2);
            }

            $maxResp = $this->fieldNumber($raw, 137);
            if ($maxResp !== null && $maxResp > 0.0) {
                $lap['max_respiration_rate'] = round($maxResp / 100.0, 2);
            }

            $avgTemp = $this->fieldNumber($raw, 50);
            if ($avgTemp !== null && $avgTemp >= -50.0 && $avgTemp <= 80.0) {
                $lap['avg_temperature'] = round($avgTemp, 1);
            }

            $leftBalance = $this->decodeUint16LeftBalance($this->fieldInt($raw, 34));
            if ($leftBalance !== null) {
                $lap['left_balance'] = $leftBalance;
            }

            $grit = $this->fieldNumber($raw, 149);
            if ($grit !== null && $grit >= 0.0 && $grit <= 10000.0) {
                $lap['grit'] = round($grit, 2);
            }

            $avgFlow = $this->fieldNumber($raw, 154);
            if ($avgFlow !== null && $avgFlow >= 0.0 && $avgFlow <= 100.0) {
                $lap['avg_flow'] = round($avgFlow, 2);
            }

            $jumpCount = $this->fieldInt($raw, 151);
            if ($jumpCount !== null && $jumpCount >= 0) {
                $lap['jump_count'] = $jumpCount;
            }

            $unpavedPct = $this->fieldNumber($raw, 163);
            if ($unpavedPct !== null && $unpavedPct >= 0.0 && $unpavedPct <= 100.0) {
                $lap['unpaved_pct'] = round($unpavedPct, 1);
            }

            $execScore = $this->fieldInt($raw, 152);
            if ($execScore !== null && $execScore <= 100) {
                $lap['execution_score'] = $execScore;
            }

            $wktStepIdx = $this->fieldInt($raw, 71);
            if ($wktStepIdx !== null && $wktStepIdx >= 0) {
                $lap['wkt_step_index'] = $wktStepIdx & self::MESSAGE_INDEX_MASK;
            }

            $messageIndex = $this->fieldInt($raw, 254);
            if ($messageIndex !== null && isset($zonesByLapIndex[$messageIndex & self::MESSAGE_INDEX_MASK])) {
                $zones = $zonesByLapIndex[$messageIndex & self::MESSAGE_INDEX_MASK];
                $hrZones = $this->normalizeLapZoneSeconds($zones[2] ?? null, $zones[6] ?? null);
                $powerZones = $this->normalizeLapZoneSeconds($zones[5] ?? null, $zones[9] ?? null);

                if ($hrZones !== []) {
                    $lap['hr_zones'] = $hrZones;
                }

                if ($powerZones !== []) {
                    $lap['power_zones'] = $powerZones;
                }
            }

            $laps[] = $lap;
        }

        return $laps;
    }

    /**
     * @return list<float|null>
     */
    private function normalizeLapZoneSeconds(mixed $durations, mixed $upperBounds): array
    {
        $milliseconds = is_array($durations) ? $durations : [$durations];
        $lastBoundary = is_array($upperBounds) ? array_key_last(array_filter($upperBounds, is_int(...))) : null;

        // Garmin can include a below-zone bucket at index 0 and overflow or padding after the numbered zones.
        if (is_int($lastBoundary) && $lastBoundary > 0 && count($milliseconds) > $lastBoundary + 1) {
            $milliseconds = array_slice($milliseconds, 1, $lastBoundary);
        }

        if (array_filter($milliseconds, is_int(...)) === []) {
            return [];
        }

        return array_values(array_map(
            static fn (mixed $value): ?float => is_int($value) ? round($value / 1000.0, 2) : null,
            $milliseconds,
        ));
    }

    /**
     * Compute 1 km splits with Grade Adjusted Pace (preferring native FIT GAP stream, falling back to Minetti polynomial).
     *
     * @param  list<FitRecord>  $records
     * @return list<FitKmSplit>
     */
    private function buildKmSplits(array $records): array
    {
        /** @var list<array{time: float, distance: float, altitude: ?float, gap_speed: ?float, hr: ?int, cadence: ?int, power: ?int}> $points */
        $points = [];

        foreach ($records as $record) {
            if ($record['distance'] === null) {
                continue;
            }

            $points[] = [
                'time' => $record['time'],
                'distance' => $record['distance'],
                'altitude' => $record['altitude'],
                'gap_speed' => $record['gap_speed'] ?? null,
                'hr' => $record['hr'],
                'cadence' => $record['cadence'],
                'power' => $record['power'],
            ];
        }

        $count = count($points);

        if ($count < 2) {
            return [];
        }

        $startDistance = $points[0]['distance'];
        $endDistance = $points[$count - 1]['distance'];

        if (($endDistance - $startDistance) < 50.0) {
            return [];
        }

        $splits = [];
        $kmNumber = 1;
        $splitStartDist = $startDistance;
        $splitStartTime = $points[0]['time'];
        $splitStartAlt = $points[0]['altitude'];
        $nextBoundary = $startDistance + 1000.0;

        $elevGain = 0.0;
        $elevLoss = 0.0;
        $hrSum = 0;
        $hrCount = 0;
        $cadSum = 0;
        $cadCount = 0;
        $powerSum = 0;
        $powerCount = 0;
        $gapSpeedSum = 0.0;
        $gapSpeedCount = 0;

        $prevDist = $points[0]['distance'];
        $prevTime = $points[0]['time'];
        $prevAlt = $points[0]['altitude'];

        for ($i = 1; $i < $count; $i++) {
            $curr = $points[$i];
            $currDist = $curr['distance'];
            $currTime = $curr['time'];
            $currAlt = $curr['altitude'];

            if ($currDist < $prevDist) {
                continue;
            }

            $segStartDist = $prevDist;
            $segStartTime = $prevTime;
            $segStartAlt = $prevAlt;

            while ($currDist >= $nextBoundary && $currDist > $segStartDist) {
                $fraction = ($nextBoundary - $segStartDist) / ($currDist - $segStartDist);
                $crossTime = $segStartTime + ($fraction * ($currTime - $segStartTime));
                $crossAlt = ($segStartAlt !== null && $currAlt !== null)
                    ? $segStartAlt + ($fraction * ($currAlt - $segStartAlt))
                    : ($currAlt ?? $segStartAlt);

                if ($segStartAlt !== null && $crossAlt !== null) {
                    $deltaAlt = $crossAlt - $segStartAlt;

                    if ($deltaAlt > 0.0) {
                        $elevGain += $deltaAlt;
                    } elseif ($deltaAlt < 0.0) {
                        $elevLoss += abs($deltaAlt);
                    }
                }

                if ($hrCount === 0 && $curr['hr'] !== null) {
                    $hrSum += $curr['hr'];
                    $hrCount++;
                }

                if ($cadCount === 0 && $curr['cadence'] !== null) {
                    $cadSum += $curr['cadence'];
                    $cadCount++;
                }

                if ($powerCount === 0 && $curr['power'] !== null) {
                    $powerSum += $curr['power'];
                    $powerCount++;
                }

                if ($gapSpeedCount === 0 && $curr['gap_speed'] !== null && $curr['gap_speed'] > 0.0) {
                    $gapSpeedSum += $curr['gap_speed'];
                    $gapSpeedCount++;
                }

                $splits[] = $this->finalizeKmSplit(
                    km: $kmNumber,
                    distanceMeters: $nextBoundary - $splitStartDist,
                    durationSeconds: $crossTime - $splitStartTime,
                    startAltitude: $splitStartAlt,
                    endAltitude: $crossAlt,
                    elevationGain: $elevGain,
                    elevationLoss: $elevLoss,
                    avgHr: $hrCount > 0 ? (int) round($hrSum / $hrCount) : null,
                    avgCadence: $cadCount > 0 ? (int) round($cadSum / $cadCount) : null,
                    avgPower: $powerCount > 0 ? (int) round($powerSum / $powerCount) : null,
                    nativeAvgGapSpeed: $gapSpeedCount > 0 ? ($gapSpeedSum / $gapSpeedCount) : null,
                );

                $kmNumber++;
                $splitStartDist = $nextBoundary;
                $splitStartTime = $crossTime;
                $splitStartAlt = $crossAlt;
                $nextBoundary += 1000.0;

                $segStartDist = $splitStartDist;
                $segStartTime = $crossTime;
                $segStartAlt = $crossAlt;

                $elevGain = 0.0;
                $elevLoss = 0.0;
                $hrSum = 0;
                $hrCount = 0;
                $cadSum = 0;
                $cadCount = 0;
                $powerSum = 0;
                $powerCount = 0;
                $gapSpeedSum = 0.0;
                $gapSpeedCount = 0;
            }

            if ($segStartAlt !== null && $currAlt !== null) {
                $deltaAlt = $currAlt - $segStartAlt;

                if ($deltaAlt > 0.0) {
                    $elevGain += $deltaAlt;
                } elseif ($deltaAlt < 0.0) {
                    $elevLoss += abs($deltaAlt);
                }
            }

            if ($splitStartAlt === null && $currAlt !== null) {
                $splitStartAlt = $currAlt;
            }

            if ($curr['hr'] !== null) {
                $hrSum += $curr['hr'];
                $hrCount++;
            }

            if ($curr['cadence'] !== null) {
                $cadSum += $curr['cadence'];
                $cadCount++;
            }

            if ($curr['power'] !== null) {
                $powerSum += $curr['power'];
                $powerCount++;
            }

            if ($curr['gap_speed'] !== null && $curr['gap_speed'] > 0.0) {
                $gapSpeedSum += $curr['gap_speed'];
                $gapSpeedCount++;
            }

            $prevDist = $currDist;
            $prevTime = $currTime;
            $prevAlt = $currAlt;
        }

        $remainingDistance = $prevDist - $splitStartDist;

        if ($remainingDistance >= 50.0) {
            $splits[] = $this->finalizeKmSplit(
                km: $kmNumber,
                distanceMeters: $remainingDistance,
                durationSeconds: $prevTime - $splitStartTime,
                startAltitude: $splitStartAlt,
                endAltitude: $prevAlt,
                elevationGain: $elevGain,
                elevationLoss: $elevLoss,
                avgHr: $hrCount > 0 ? (int) round($hrSum / $hrCount) : null,
                avgCadence: $cadCount > 0 ? (int) round($cadSum / $cadCount) : null,
                avgPower: $powerCount > 0 ? (int) round($powerSum / $powerCount) : null,
                nativeAvgGapSpeed: $gapSpeedCount > 0 ? ($gapSpeedSum / $gapSpeedCount) : null,
            );
        }

        return $splits;
    }

    /**
     * @return FitKmSplit
     */
    private function finalizeKmSplit(
        int $km,
        float $distanceMeters,
        float $durationSeconds,
        ?float $startAltitude,
        ?float $endAltitude,
        float $elevationGain,
        float $elevationLoss,
        ?int $avgHr,
        ?int $avgCadence,
        ?int $avgPower,
        ?float $nativeAvgGapSpeed = null,
    ): array {
        $safeDuration = max(0.0, $durationSeconds);
        $avgSpeed = $safeDuration > 0.0 ? ($distanceMeters / $safeDuration) : 0.0;
        $paceSecondsPerKm = $avgSpeed > 0.0 ? (1000.0 / $avgSpeed) : 0.0;

        $hasAltitude = $startAltitude !== null && $endAltitude !== null && $distanceMeters > 0.0;
        $gradeFraction = $hasAltitude ? (($endAltitude - $startAltitude) / $distanceMeters) : 0.0;
        $avgGradePct = $hasAltitude ? ($gradeFraction * 100.0) : 0.0;

        $gapSecondsPerKm = null;

        if ($nativeAvgGapSpeed !== null && $nativeAvgGapSpeed > 0.0) {
            $gapSecondsPerKm = round(1000.0 / $nativeAvgGapSpeed, 2);
        } elseif ($hasAltitude && $avgSpeed > 0.0) {
            $clampedGrade = max(-0.30, min(0.30, $gradeFraction));
            $energyCost = $this->minettiEnergyCost($clampedGrade);
            $gapSpeed = $avgSpeed * ($energyCost / self::MINETTI_FLAT_COST);

            if ($gapSpeed > 0.0) {
                $gapSecondsPerKm = round(1000.0 / $gapSpeed, 2);
            }
        }

        return [
            'km' => $km,
            'distance_meters' => round($distanceMeters, 2),
            'duration_seconds' => round($safeDuration, 2),
            'avg_speed' => round($avgSpeed, 3),
            'pace_seconds_per_km' => round($paceSecondsPerKm, 2),
            'gap_seconds_per_km' => $gapSecondsPerKm,
            'avg_hr' => $avgHr,
            'avg_cadence' => $avgCadence,
            'avg_power' => $avgPower,
            'elevation_gain' => round($elevationGain, 1),
            'elevation_loss' => round($elevationLoss, 1),
            'avg_grade' => round($avgGradePct, 2),
        ];
    }

    /**
     * Normalize Garmin Run/Walk/Idle split messages (MSG 312).
     *
     * @param  list<array<int, mixed>>  $rawSplits
     * @return list<FitRunWalkSegment>
     */
    private function normalizeRunWalkSegments(array $rawSplits, ?int $firstUnixTimestamp): array
    {
        if ($rawSplits === [] || $firstUnixTimestamp === null) {
            return [];
        }

        $typeMap = [
            17 => 'run',
            18 => 'walk',
            22 => 'idle', // FIT SDK rwd_stand (28 is ski_lift_split)
        ];

        $segments = [];

        foreach ($rawSplits as $raw) {
            $splitType = $this->fieldInt($raw, 0);

            if ($splitType === null || ! isset($typeMap[$splitType])) {
                continue;
            }

            $rawStartTs = $this->fieldInt($raw, 9);
            $rawEndTs = $this->fieldInt($raw, 27);
            $rawTimer = $this->fieldNumber($raw, 2);
            $rawElapsed = $this->fieldNumber($raw, 1);
            $rawDistance = $this->fieldNumber($raw, 3);

            $startTime = $rawStartTs !== null
                ? (float) max(0, ($rawStartTs + self::FIT_EPOCH_OFFSET) - $firstUnixTimestamp)
                : 0.0;

            $duration = $rawTimer !== null
                ? round($rawTimer / 1000.0, 2)
                : ($rawElapsed !== null ? round($rawElapsed / 1000.0, 2) : 0.0);

            $endTime = $rawEndTs !== null
                ? (float) max($startTime, ($rawEndTs + self::FIT_EPOCH_OFFSET) - $firstUnixTimestamp)
                : round($startTime + $duration, 2);

            if ($duration <= 0.0 && $endTime <= $startTime) {
                continue;
            }

            $segments[] = [
                'type' => $typeMap[$splitType],
                'start_time' => $startTime,
                'end_time' => $endTime,
                'duration_seconds' => $duration > 0.0 ? $duration : round($endTime - $startTime, 2),
                'distance_meters' => $rawDistance !== null ? round($rawDistance / 100.0, 2) : 0.0,
            ];
        }

        usort(
            $segments,
            static fn (array $a, array $b): int => $a['start_time'] <=> $b['start_time'],
        );

        return $segments;
    }

    /**
     * Normalize MTB jump events (MSG 285).
     *
     * @param  list<array<int, mixed>>  $rawJumps
     * @return list<FitJumpEvent>
     */
    private function normalizeJumps(array $rawJumps, ?int $firstUnixTimestamp): array
    {
        if ($rawJumps === []) {
            return [];
        }

        $jumps = [];

        foreach ($rawJumps as $raw) {
            $fitTs = $this->fieldInt($raw, 253);
            $time = ($fitTs !== null && $firstUnixTimestamp !== null)
                ? (float) max(0, ($fitTs + self::FIT_EPOCH_OFFSET) - $firstUnixTimestamp)
                : 0.0;

            $distance = $this->fieldNumber($raw, 0);
            $hangTime = $this->fieldNumber($raw, 3);
            $score = $this->fieldNumber($raw, 4);

            if ($distance === null && $hangTime === null) {
                continue;
            }

            $rawLat = $this->fieldInt($raw, 5);
            $rawLng = $this->fieldInt($raw, 6);
            $lat = $rawLat !== null ? round($rawLat * self::SEMICIRCLE_TO_DEGREES, 7) : null;
            $lng = $rawLng !== null ? round($rawLng * self::SEMICIRCLE_TO_DEGREES, 7) : null;

            if ($lat !== null && ($lat < -90.0 || $lat > 90.0)) {
                $lat = null;
            }

            if ($lng !== null && ($lng < -180.0 || $lng > 180.0)) {
                $lng = null;
            }

            $rawSpeed = $this->fieldNumber($raw, 8) ?? $this->fieldNumber($raw, 7);

            $jump = [
                'time' => $time,
                'distance_meters' => round($distance ?? 0.0, 2),
                'hang_time_seconds' => round($hangTime ?? 0.0, 2),
                'score' => round($score ?? 0.0, 1),
                'speed' => $rawSpeed !== null && $rawSpeed > 0.0 ? round($rawSpeed / 1000.0, 2) : null,
                'lat' => $lat,
                'lng' => $lng,
            ];

            $sdkHeight = $this->fieldNumber($raw, 1);

            if ($sdkHeight !== null && $sdkHeight > 0.0 && $sdkHeight <= 50.0) {
                $jump['peak_height_meters'] = round($sdkHeight, 2);
                $jump['peak_height_estimated'] = false;
            } elseif ($hangTime !== null && $hangTime > 0.0) {
                $jump['peak_height_meters'] = TerrainAndMtbAnalyticsCalculator::estimateJumpPeakHeightMeters($hangTime);
                $jump['peak_height_estimated'] = true;
            }

            $jumps[] = $jump;
        }

        return $jumps;
    }

    /**
     * Normalize structured workout intervals from MSG 312 (types 3..7).
     *
     * @param  list<array<int, mixed>>  $rawSplits
     * @param  list<FitRecord>  $records
     * @return list<FitWorkoutInterval>
     */
    private function normalizeWorkoutIntervals(
        array $rawSplits,
        array $records,
        ?int $firstUnixTimestamp,
        bool $isDoubleCadenceSport,
    ): array {
        if ($rawSplits === [] || $firstUnixTimestamp === null) {
            return [];
        }

        $typeMap = [
            3 => 'active',
            4 => 'rest',
            5 => 'warmup',
            6 => 'cooldown',
            7 => 'recovery',
        ];

        /** @var list<FitWorkoutInterval> $intervals */
        $intervals = [];

        foreach ($rawSplits as $raw) {
            $splitType = $this->fieldInt($raw, 0);

            if ($splitType === null || ! isset($typeMap[$splitType])) {
                continue;
            }

            $type = $typeMap[$splitType];
            [$startTime, $endTime, $duration, $elapsed] = $this->extractSplitTiming($raw, $firstUnixTimestamp);

            if ($duration <= 0.0 && $endTime <= $startTime) {
                continue;
            }

            $rawDistance = $this->fieldNumber($raw, 3);
            $rawAvgSpeed = $this->fieldNumber($raw, 4);
            $rawMaxSpeed = $this->fieldNumber($raw, 25);
            $rawGapSpeed = $this->fieldNumber($raw, 93);
            $gapMps = $rawGapSpeed !== null && $rawGapSpeed > 0.0 ? ($rawGapSpeed / 1000.0) : null;

            $rawCadence = $this->fieldNumber($raw, 29);
            $avgCadence = null;

            if ($rawCadence !== null && $rawCadence > 0.0) {
                $avgCadence = $isDoubleCadenceSport
                    ? (int) round($rawCadence / 64.0)
                    : (int) round($rawCadence / 128.0);
            }

            $rawVertOsc = $this->fieldNumber($raw, 35);
            $rawVertRatio = $this->fieldNumber($raw, 36);
            $rawGct = $this->fieldNumber($raw, 37);
            $rawStride = $this->fieldNumber($raw, 39);
            $rawGain = $this->fieldNumber($raw, 13);
            $rawLoss = $this->fieldNumber($raw, 14);
            $startStamina = $this->fieldInt($raw, 107);
            $endStamina = $this->fieldInt($raw, 108);
            $minStamina = $this->fieldInt($raw, 109);

            $interval = [
                'index' => 0,
                'type' => $type,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'duration_seconds' => $duration > 0.0 ? $duration : round($endTime - $startTime, 2),
                'elapsed_seconds' => $elapsed > 0.0 ? $elapsed : round($endTime - $startTime, 2),
                'distance_meters' => $rawDistance !== null ? round($rawDistance / 100.0, 2) : 0.0,
                'avg_speed' => $rawAvgSpeed !== null && $rawAvgSpeed >= 0.0 ? round($rawAvgSpeed / 1000.0, 3) : null,
                'max_speed' => $rawMaxSpeed !== null && $rawMaxSpeed >= 0.0 ? round($rawMaxSpeed / 1000.0, 3) : null,
                'gap_seconds_per_km' => $gapMps !== null ? round(1000.0 / $gapMps, 2) : null,
                'avg_hr' => $this->fieldInt($raw, 15),
                'max_hr' => $this->fieldInt($raw, 16),
                'avg_power' => $this->fieldInt($raw, 40),
                'max_power' => $this->fieldInt($raw, 41),
                'normalized_power' => $this->fieldInt($raw, 42),
                'avg_cadence' => $avgCadence,
                'avg_vertical_oscillation' => $rawVertOsc !== null && $rawVertOsc > 0.0 ? round($rawVertOsc / 100.0, 2) : null,
                'avg_vertical_ratio' => $rawVertRatio !== null && $rawVertRatio > 0.0 ? round($rawVertRatio / 100.0, 2) : null,
                'avg_ground_contact_time' => $rawGct !== null && $rawGct > 0.0 ? round($rawGct / 10.0, 1) : null,
                'avg_stride_length' => $rawStride !== null && $rawStride > 0.0 ? round($rawStride / 10000.0, 3) : null,
                'elevation_gain' => $rawGain !== null ? round($rawGain, 1) : null,
                'elevation_loss' => $rawLoss !== null ? round($rawLoss, 1) : null,
                'start_stamina' => ($startStamina !== null && $startStamina <= 100) ? $startStamina : null,
                'end_stamina' => ($endStamina !== null && $endStamina <= 100) ? $endStamina : null,
                'min_stamina' => ($minStamina !== null && $minStamina <= 100) ? $minStamina : null,
            ];

            if ($type === 'active' && $records !== []) {
                $hrAtEnd = FitSensorAnalyticsCalculator::findClosestHr($records, $endTime, maxDeltaSeconds: 5.0);

                if ($hrAtEnd !== null) {
                    $hrAt30 = FitSensorAnalyticsCalculator::findClosestHr($records, $endTime + 30.0, maxDeltaSeconds: 5.0);
                    if ($hrAt30 !== null) {
                        $interval['hr_recovery_30s'] = $hrAtEnd - $hrAt30;
                    }

                    $hrAt60 = FitSensorAnalyticsCalculator::findClosestHr($records, $endTime + 60.0, maxDeltaSeconds: 5.0);
                    if ($hrAt60 !== null) {
                        $interval['hr_recovery_60s'] = $hrAtEnd - $hrAt60;
                    }
                }
            }

            $intervals[] = $interval;
        }

        usort(
            $intervals,
            static fn (array $a, array $b): int => $a['start_time'] <=> $b['start_time'],
        );

        foreach ($intervals as $idx => $interval) {
            $intervals[$idx]['index'] = $idx + 1;
        }

        return $intervals;
    }

    /**
     * Normalize paved/unpaved surface segments from MSG 312 (types 42 & 34).
     *
     * @param  list<array<int, mixed>>  $rawSplits
     * @return list<FitSurfaceSegment>
     */
    private function normalizeSurfaceSegments(array $rawSplits, ?int $firstUnixTimestamp): array
    {
        if ($rawSplits === [] || $firstUnixTimestamp === null) {
            return [];
        }

        $surfaceMap = [
            42 => 'paved',
            34 => 'unpaved',
        ];

        $segments = [];

        foreach ($rawSplits as $raw) {
            $splitType = $this->fieldInt($raw, 0);

            if ($splitType === null || ! isset($surfaceMap[$splitType])) {
                continue;
            }

            [$startTime, $endTime, $duration] = $this->extractSplitTiming($raw, $firstUnixTimestamp);

            if ($duration <= 0.0 && $endTime <= $startTime) {
                continue;
            }

            $rawDistance = $this->fieldNumber($raw, 3);
            $rawAvgSpeed = $this->fieldNumber($raw, 4);
            $rawMaxSpeed = $this->fieldNumber($raw, 25);
            $rawFlow = $this->fieldNumber($raw, 58);
            $rawGain = $this->fieldNumber($raw, 13);
            $rawLoss = $this->fieldNumber($raw, 14);
            [$startLat, $startLng] = $this->decodeCoordinates($raw, 21, 22);
            [$endLat, $endLng] = $this->decodeCoordinates($raw, 23, 24);

            $segments[] = [
                'surface' => $surfaceMap[$splitType],
                'start_time' => $startTime,
                'end_time' => $endTime,
                'duration_seconds' => $duration > 0.0 ? $duration : round($endTime - $startTime, 2),
                'distance_meters' => $rawDistance !== null ? round($rawDistance / 100.0, 2) : 0.0,
                'avg_speed' => $rawAvgSpeed !== null && $rawAvgSpeed >= 0.0 ? round($rawAvgSpeed / 1000.0, 3) : null,
                'max_speed' => $rawMaxSpeed !== null && $rawMaxSpeed >= 0.0 ? round($rawMaxSpeed / 1000.0, 3) : null,
                'avg_hr' => $this->fieldInt($raw, 15),
                'max_hr' => $this->fieldInt($raw, 16),
                'avg_power' => $this->fieldInt($raw, 40),
                'avg_flow' => ($rawFlow !== null && $rawFlow >= 0.0 && $rawFlow <= 100.0) ? round($rawFlow, 2) : null,
                'elevation_gain' => $rawGain !== null ? round($rawGain, 1) : null,
                'elevation_loss' => $rawLoss !== null ? round($rawLoss, 1) : null,
                'start_lat' => $startLat,
                'start_lng' => $startLng,
                'end_lat' => $endLat,
                'end_lng' => $endLng,
            ];
        }

        usort(
            $segments,
            static fn (array $a, array $b): int => $a['start_time'] <=> $b['start_time'],
        );

        return $segments;
    }

    /**
     * Normalize MTB trail difficulty sections from MSG 312 (type 50).
     *
     * @param  list<array<int, mixed>>  $rawSplits
     * @param  list<FitJumpEvent>  $jumps
     * @return list<FitTrailSection>
     */
    private function normalizeTrailSections(array $rawSplits, array $jumps, ?int $firstUnixTimestamp): array
    {
        if ($rawSplits === [] || $firstUnixTimestamp === null) {
            return [];
        }

        $sections = [];

        foreach ($rawSplits as $raw) {
            if ($this->fieldInt($raw, 0) !== 50) {
                continue;
            }

            [$startTime, $endTime, $duration] = $this->extractSplitTiming($raw, $firstUnixTimestamp);

            if ($duration <= 0.0 && $endTime <= $startTime) {
                continue;
            }

            $rawDistance = $this->fieldNumber($raw, 3);
            $rawAvgSpeed = $this->fieldNumber($raw, 4);
            $rawMaxSpeed = $this->fieldNumber($raw, 25);
            $rawVertSpeed = $this->fieldNumber($raw, 26);
            $rawFlow = $this->fieldNumber($raw, 58);
            $rawGain = $this->fieldNumber($raw, 13);
            $rawLoss = $this->fieldNumber($raw, 14);
            $difficultyTier = $this->fieldInt($raw, 133);
            [$startLat, $startLng] = $this->decodeCoordinates($raw, 21, 22);
            [$endLat, $endLng] = $this->decodeCoordinates($raw, 23, 24);

            $jumpCount = 0;
            foreach ($jumps as $jump) {
                if ($jump['time'] >= $startTime && $jump['time'] <= $endTime) {
                    $jumpCount++;
                }
            }

            $sections[] = [
                'index' => 0,
                'difficulty_tier' => ($difficultyTier !== null && $difficultyTier >= 0 && $difficultyTier <= 10) ? $difficultyTier : null,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'duration_seconds' => $duration > 0.0 ? $duration : round($endTime - $startTime, 2),
                'distance_meters' => $rawDistance !== null ? round($rawDistance / 100.0, 2) : 0.0,
                'avg_speed' => $rawAvgSpeed !== null && $rawAvgSpeed >= 0.0 ? round($rawAvgSpeed / 1000.0, 3) : null,
                'max_speed' => $rawMaxSpeed !== null && $rawMaxSpeed >= 0.0 ? round($rawMaxSpeed / 1000.0, 3) : null,
                'vertical_speed_mps' => $rawVertSpeed !== null ? round($rawVertSpeed / 1000.0, 3) : null,
                'avg_hr' => $this->fieldInt($raw, 15),
                'max_hr' => $this->fieldInt($raw, 16),
                'avg_flow' => ($rawFlow !== null && $rawFlow >= 0.0 && $rawFlow <= 100.0) ? round($rawFlow, 2) : null,
                'elevation_gain' => $rawGain !== null ? round($rawGain, 1) : null,
                'elevation_loss' => $rawLoss !== null ? round($rawLoss, 1) : null,
                'start_lat' => $startLat,
                'start_lng' => $startLng,
                'end_lat' => $endLat,
                'end_lng' => $endLng,
                'jump_count' => $jumpCount,
            ];
        }

        usort(
            $sections,
            static fn (array $a, array $b): int => $a['start_time'] <=> $b['start_time'],
        );

        foreach ($sections as $idx => $section) {
            $sections[$idx]['index'] = $idx + 1;
        }

        return $sections;
    }

    /**
     * Normalize FIT activity events (MSG 21) and return [events, timerStopTimes].
     *
     * @param  list<array<int, mixed>>  $rawEvents
     * @return array{0: list<FitEvent>, 1: list<float>}
     */
    private function normalizeEvents(array $rawEvents, ?int $firstUnixTimestamp): array
    {
        if ($rawEvents === []) {
            return [[], []];
        }

        /** @var list<FitEvent> $events */
        $events = [];

        /** @var list<array{time: float, is_stop: bool}> $timerEvents */
        $timerEvents = [];

        /** @var list<float> $timerStopTimes */
        $timerStopTimes = [];

        foreach ($rawEvents as $raw) {
            $eventCode = $this->fieldInt($raw, 0);

            if ($eventCode === null) {
                continue;
            }

            $fitTs = $this->fieldInt($raw, 253);
            $time = ($fitTs !== null && $firstUnixTimestamp !== null)
                ? (float) max(0, ($fitTs + self::FIT_EPOCH_OFFSET) - $firstUnixTimestamp)
                : 0.0;

            $eventType = $this->fieldInt($raw, 1);
            $data = $this->fieldInt($raw, 3);

            if ($eventCode === 21 && $data !== null && $data >= 30 && $data <= 250) {
                $events[] = [
                    'time' => $time,
                    'type' => 'recovery_hr',
                    'hr' => $data,
                ];
            } elseif (($eventCode === 15 || $eventCode === 16) && $data !== null && $data > 0 && ($eventType === 0 || $eventType === 1)) {
                $events[] = [
                    'time' => $time,
                    'type' => 'speed_alert',
                    'direction' => $eventCode === 15 ? 'high' : 'low',
                    'event_type' => $eventType === 0 ? 'start' : 'stop',
                    'threshold_speed_mps' => round($data / 1000.0, 3),
                ];
            } elseif ($eventCode === 39 && $data !== null && $data >= 80 && $data <= 120) {
                $events[] = [
                    'time' => $time,
                    'type' => 'performance_condition',
                    'value' => $data - 100,
                ];
            } elseif ($eventCode === 0 && ($eventType === 0 || $eventType === 1 || $eventType === 4)) {
                $isStop = $eventType === 1 || $eventType === 4;
                $timerEvents[] = ['time' => $time, 'is_stop' => $isStop];

                if ($isStop) {
                    $timerStopTimes[] = $time;
                }
            }
        }

        // Skip initial timer start (at index 0 if start) and final timer stop (at last index if stop)
        $timerCount = count($timerEvents);
        $firstIdx = ($timerCount > 0 && ! $timerEvents[0]['is_stop'] && $timerEvents[0]['time'] <= 2.0) ? 1 : 0;
        $lastIdx = ($timerCount > 0 && $timerEvents[$timerCount - 1]['is_stop']) ? ($timerCount - 2) : ($timerCount - 1);

        for ($i = $firstIdx; $i <= $lastIdx; $i++) {
            $events[] = [
                'time' => $timerEvents[$i]['time'],
                'type' => $timerEvents[$i]['is_stop'] ? 'pause' : 'resume',
            ];
        }

        usort(
            $events,
            static fn (array $a, array $b): int => $a['time'] <=> $b['time'],
        );

        sort($timerStopTimes);

        return [$events, $timerStopTimes];
    }

    /**
     * Deduplicate and enrich connected devices from MSG 23 (device_info), MSG 147 (sensor), and MSG 104 (battery).
     *
     * @param  list<array<int, mixed>>  $rawDeviceInfos
     * @param  list<array<int, mixed>>  $rawSensors
     * @param  list<array<int, mixed>>  $rawBatteries
     * @return list<FitDeviceInfo>
     */
    private function normalizeDevices(
        array $rawDeviceInfos,
        array $rawSensors,
        array $rawBatteries,
    ): array {
        if ($rawDeviceInfos === []) {
            return [];
        }

        /** @var array<string, FitDeviceInfo> $byKey */
        $byKey = [];

        /** @var array<string, array{manufacturer_id?: int, product_id?: int, ant_device_id?: int, rx_packets?: int, dropped_packets?: int}> $internalMeta */
        $internalMeta = [];

        foreach ($rawDeviceInfos as $raw) {
            $deviceIndex = $this->fieldInt($raw, 0);

            if ($deviceIndex === null) {
                continue;
            }

            $deviceType = $this->fieldInt($raw, 1);
            $manufacturerId = $this->fieldInt($raw, 2);
            $serialNumber = $this->fieldInt($raw, 3);
            $productId = $this->fieldInt($raw, 4);
            $softwareVersion = $this->fieldInt($raw, 5);
            $sdkBatteryPct = $this->fieldInt($raw, 32);
            $garminBatteryPct = $this->fieldInt($raw, 9);
            $batteryPct = ($sdkBatteryPct !== null && $sdkBatteryPct <= 100) ? $sdkBatteryPct : $garminBatteryPct;
            $rawBatteryVoltage = $this->fieldNumber($raw, 10);
            $batteryStatusCode = $this->fieldInt($raw, 11);
            $rxPackets = $this->fieldInt($raw, 15);
            $droppedPackets = $this->fieldInt($raw, 16);
            $sdkAntDeviceId = $this->fieldInt($raw, 21);
            $garminAntDeviceId = $this->fieldInt($raw, 24);
            $antDeviceId = ($sdkAntDeviceId !== null && $sdkAntDeviceId > 0) ? $sdkAntDeviceId : $garminAntDeviceId;
            $sourceType = $this->fieldInt($raw, 25);
            $rawProductName = isset($raw[27]) && is_string($raw[27]) && trim($raw[27]) !== ''
                ? trim($raw[27])
                : null;

            if ($antDeviceId !== null && $antDeviceId > 0) {
                $key = "ant:{$antDeviceId}";
            } elseif ($serialNumber !== null && $serialNumber > 0) {
                $key = "sn:{$serialNumber}";
            } else {
                $key = 'idx:'.$deviceIndex.':type:'.($deviceType ?? -1).':src:'.($sourceType ?? -1);
            }

            if (! isset($byKey[$key])) {
                $byKey[$key] = [
                    'device_index' => $deviceIndex,
                    'device_role' => $this->resolveDeviceRole($deviceIndex, $deviceType, $sourceType),
                ];
                $internalMeta[$key] = [];
            }

            $device = $byKey[$key];
            $meta = $internalMeta[$key];

            if ($manufacturerId !== null && $manufacturerId > 0) {
                $meta['manufacturer_id'] = $manufacturerId;
                $manufacturerName = FitHardwareCatalog::manufacturerName($manufacturerId);

                if ($manufacturerName !== null) {
                    $device['manufacturer_name'] = $manufacturerName;
                }
            }

            if ($productId !== null && $productId > 0) {
                $meta['product_id'] = $productId;
                $device['product_id'] = $productId;
            }

            if ($rawProductName !== null) {
                $device['product_name'] = $rawProductName;
            }

            if ($serialNumber !== null && $serialNumber > 0) {
                $device['serial_number'] = $serialNumber;
            }

            if ($antDeviceId !== null && $antDeviceId > 0) {
                $meta['ant_device_id'] = $antDeviceId;
            }

            if ($softwareVersion !== null && $softwareVersion > 0) {
                $device['software_version'] = round($softwareVersion / 100.0, 2);
            }

            if ($batteryPct !== null && $batteryPct <= 100) {
                $device['battery_pct'] = $batteryPct;
            }

            if ($rawBatteryVoltage !== null) {
                $batteryVoltage = round($rawBatteryVoltage / 256.0, 2);

                if ($batteryVoltage > 0.0 && $batteryVoltage < 15.0) {
                    $device['battery_voltage'] = $batteryVoltage;
                }
            }

            if ($batteryStatusCode !== null && isset(self::BATTERY_STATUS_MAP[$batteryStatusCode])) {
                $device['battery_status'] = self::BATTERY_STATUS_MAP[$batteryStatusCode];
            }

            if ($sourceType !== null && isset(self::SOURCE_TYPE_MAP[$sourceType])) {
                $device['source_type'] = self::SOURCE_TYPE_MAP[$sourceType];
            }

            if ($rxPackets !== null) {
                $meta['rx_packets'] = isset($meta['rx_packets'])
                    ? max($meta['rx_packets'], $rxPackets)
                    : $rxPackets;
            }

            if ($droppedPackets !== null) {
                $meta['dropped_packets'] = isset($meta['dropped_packets'])
                    ? max($meta['dropped_packets'], $droppedPackets)
                    : $droppedPackets;
            }

            $byKey[$key] = $device;
            $internalMeta[$key] = $meta;
        }

        // Resolve catalog product names, compute packet dropout rate, and merge MSG 147 sensor config
        foreach ($byKey as $key => $device) {
            $meta = $internalMeta[$key] ?? [];

            if (! isset($device['product_name']) && isset($meta['manufacturer_id'], $meta['product_id'])) {
                $catalogProduct = FitHardwareCatalog::productName($meta['manufacturer_id'], $meta['product_id']);

                if ($catalogProduct !== null) {
                    $device['product_name'] = $catalogProduct;
                }
            }

            if (isset($meta['rx_packets']) && $meta['rx_packets'] > 0 && isset($meta['dropped_packets'])) {
                $total = $meta['rx_packets'] + $meta['dropped_packets'];
                $device['dropout_rate_pct'] = round(($meta['dropped_packets'] / $total) * 100.0, 2);
            }

            foreach ($rawSensors as $sensor) {
                $sensorAntId = $this->fieldInt($sensor, 0);
                $sensorProd = $this->fieldInt($sensor, 32);
                $sensorMfr = $this->fieldInt($sensor, 33);

                $matchesAnt = $sensorAntId !== null && isset($meta['ant_device_id']) && $sensorAntId === $meta['ant_device_id'];
                $matchesProd = ! $matchesAnt
                    && $sensorProd !== null && $sensorMfr !== null
                    && isset($meta['product_id'], $meta['manufacturer_id'])
                    && $sensorProd === $meta['product_id']
                    && $sensorMfr === $meta['manufacturer_id'];

                if (! $matchesAnt && ! $matchesProd) {
                    continue;
                }

                $rawCrank = $this->fieldInt($sensor, 9);
                if ($rawCrank !== null && $rawCrank >= 80 && $rawCrank <= 200) {
                    $device['crank_length_mm'] = round(($rawCrank * 0.5) + 110.0, 1);
                }

                $rawWheel = $this->fieldInt($sensor, 10);
                if ($rawWheel !== null && $rawWheel >= 1000 && $rawWheel <= 3000) {
                    $device['wheel_size_mm'] = $rawWheel;
                }

                break;
            }

            $byKey[$key] = $device;
        }

        // Merge MSG 104 battery telemetry onto primary recording device (device_index === 0)
        if ($rawBatteries !== []) {
            $startPct = null;
            $endPct = null;

            foreach ($rawBatteries as $bat) {
                $pct = $this->fieldInt($bat, 2);

                if ($pct !== null && $pct >= 0 && $pct <= 100) {
                    if ($startPct === null) {
                        $startPct = $pct;
                    }

                    $endPct = $pct;
                }
            }

            foreach ($byKey as $key => $device) {
                if ($device['device_index'] !== 0) {
                    continue;
                }

                if ($startPct !== null && $endPct !== null) {
                    $device['battery_start_pct'] = $startPct;
                    $device['battery_end_pct'] = $endPct;
                    $device['battery_drain_pct'] = max(0, $startPct - $endPct);
                }

                $byKey[$key] = $device;

                break;
            }
        }

        $devices = array_values($byKey);
        usort(
            $devices,
            static fn (array $a, array $b): int => $a['device_index'] <=> $b['device_index'],
        );

        return $devices;
    }

    /**
     * Resolve a device role from device_info device_type (f1), whose meaning depends on source_type (f25):
     * local_device_type for local sensors, ble_device_type for Bluetooth, antplus_device_type otherwise.
     */
    private function resolveDeviceRole(int $deviceIndex, ?int $deviceType, ?int $sourceType): string
    {
        if ($deviceIndex === 0) {
            return 'recorder';
        }

        return match ($sourceType) {
            5 => match ($deviceType) {
                0, 1, 2 => 'gps',
                3 => 'accelerometer',
                4 => 'barometer',
                5 => 'temperature',
                10 => 'optical_hr',
                12 => 'sensor_hub',
                default => 'local_sensor',
            },
            2, 3 => match ($deviceType) {
                0 => 'gps',
                1 => 'heart_rate',
                2 => 'power_meter',
                3 => 'speed_cadence',
                4 => 'speed',
                5 => 'cadence',
                6 => 'foot_pod',
                7 => 'fitness_equipment',
                default => 'sensor',
            },
            default => match ($deviceType) {
                11 => 'power_meter',
                12, 25 => 'temperature',
                17 => 'fitness_equipment',
                34 => 'shifting',
                35, 36 => 'light',
                40 => 'radar',
                120 => 'heart_rate',
                121 => 'speed_cadence',
                122 => 'cadence',
                123 => 'speed',
                124 => 'foot_pod',
                default => 'sensor',
            },
        };
    }

    /**
     * Normalize on-device weather snapshots (MSG 288), filtering sentinel readings.
     *
     * @param  list<array<int, mixed>>  $rawWeatherSnapshots
     * @return list<FitWeatherSnapshot>
     */
    private function normalizeWeatherSnapshots(array $rawWeatherSnapshots, ?int $firstUnixTimestamp): array
    {
        if ($rawWeatherSnapshots === []) {
            return [];
        }

        $snapshots = [];

        foreach ($rawWeatherSnapshots as $raw) {
            $temp = $this->fieldNumber($raw, 0);
            $humidity = $this->fieldInt($raw, 1);

            if (
                $temp === null
                || $temp <= -50.0
                || $temp > 80.0
                || $humidity === null
                || $humidity < 0
                || $humidity > 100
            ) {
                continue;
            }

            $fitTs = $this->fieldInt($raw, 253);
            $time = ($fitTs !== null && $firstUnixTimestamp !== null)
                ? (float) max(0, ($fitTs + self::FIT_EPOCH_OFFSET) - $firstUnixTimestamp)
                : 0.0;

            $snapshots[] = [
                'time' => $time,
                'temperature_c' => round($temp, 1),
                'humidity_pct' => $humidity,
            ];
        }

        usort(
            $snapshots,
            static fn (array $a, array $b): int => $a['time'] <=> $b['time'],
        );

        return $snapshots;
    }

    /**
     * Normalize structured workout step definitions (MSG 27).
     *
     * @param  list<array<int, mixed>>  $workoutSteps
     * @return list<array<string, mixed>>
     */
    private function normalizeWorkoutSteps(
        array $workoutSteps,
        ?float $ftp = null,
        ?int $maxHr = null,
        bool $isDoubleCadenceSport = false,
        ?string $workoutDescription = null,
    ): array {
        $steps = [];

        foreach ($workoutSteps as $idx => $raw) {
            $stepIndex = $this->fieldInt($raw, 254) ?? $idx;
            $intensityCode = $this->fieldInt($raw, 7);
            $durationCode = $this->fieldInt($raw, 1);
            $rawDurationVal = $this->fieldNumber($raw, 2);
            $targetCode = $this->fieldInt($raw, 3);
            $rawTargetVal = $this->fieldNumber($raw, 4);
            $rawTargetLow = $this->fieldNumber($raw, 5);
            $rawTargetHigh = $this->fieldNumber($raw, 6);

            $durationType = $durationCode !== null ? (self::WORKOUT_DURATION_TYPES[$durationCode] ?? null) : null;
            $targetType = $targetCode !== null ? (self::WORKOUT_TARGET_TYPES[$targetCode] ?? null) : null;

            $isRepeatStep = $durationType !== null && str_starts_with($durationType, 'repeat_until_');
            $repeatFromStep = null;
            $repeatCount = null;
            $durationValue = null;

            if ($isRepeatStep) {
                if ($rawDurationVal !== null) {
                    $repeatFromStep = (int) round($rawDurationVal);
                }

                if ($rawTargetVal !== null) {
                    if ($durationType === 'repeat_until_steps_cmplt') {
                        $parsedCount = (int) round($rawTargetVal);
                        if ($parsedCount > 0) {
                            $repeatCount = $parsedCount;
                        }
                    } else {
                        $durationValue = match ($durationType) {
                            'repeat_until_time' => round($rawTargetVal / 1000.0, 1),
                            'repeat_until_distance' => round($rawTargetVal / 100.0, 1),
                            'repeat_until_calories' => round($rawTargetVal, 1),
                            'repeat_until_hr_less_than',
                            'repeat_until_hr_greater_than' => $this->decodeHeartRateThreshold($rawTargetVal, $maxHr),
                            'repeat_until_power_less_than',
                            'repeat_until_power_greater_than',
                            'repeat_until_power_last_lap_less_than',
                            'repeat_until_max_power_last_lap_less_than' => $this->decodePowerThreshold($rawTargetVal, $ftp),
                            default => null,
                        };
                    }
                }
            } elseif ($rawDurationVal !== null && $durationType !== null) {
                $durationValue = match (true) {
                    in_array($durationType, ['time', 'repetition_time', 'time_only'], true) => round($rawDurationVal / 1000.0, 1),
                    $durationType === 'distance' => round($rawDurationVal / 100.0, 2),
                    $durationType === 'hr_less_than', $durationType === 'hr_greater_than' => $this->decodeHeartRateThreshold($rawDurationVal, $maxHr),
                    str_starts_with($durationType, 'power_') => $this->decodePowerThreshold($rawDurationVal, $ftp),
                    $durationType === 'calories', $durationType === 'reps' => (int) round($rawDurationVal),
                    default => null,
                };
            }

            $targetLow = null;
            $targetHigh = null;

            // Zone-based targets leave custom low/high at 0 and store the zone number in target_value.
            if (
                $rawTargetLow !== null
                && $rawTargetHigh !== null
                && ($rawTargetLow > 0.0 || $rawTargetHigh > 0.0)
                && $targetType !== null
                && $targetType !== 'open'
            ) {
                if ($targetType === 'speed') {
                    $targetLow = round($rawTargetLow / 1000.0, 3);
                    $targetHigh = round($rawTargetHigh / 1000.0, 3);
                } elseif ($targetType === 'heart_rate') {
                    $hrRange = $this->decodeHeartRateTargetRange($rawTargetLow, $rawTargetHigh, $maxHr, $workoutDescription);
                    if ($hrRange !== null) {
                        [$targetLow, $targetHigh] = $hrRange;
                    }
                } elseif ($targetType === 'power') {
                    $powerRange = $this->decodePowerTargetRange($rawTargetLow, $rawTargetHigh, $ftp);
                    if ($powerRange !== null) {
                        [$targetLow, $targetHigh] = $powerRange;
                    }
                } elseif ($targetType === 'cadence') {
                    $targetLow = (int) round($rawTargetLow);
                    $targetHigh = (int) round($rawTargetHigh);

                    if ($isDoubleCadenceSport && $targetHigh < 130) {
                        $targetLow *= 2;
                        $targetHigh *= 2;
                    }
                }
            }

            $step = [
                'step_index' => $stepIndex,
                'intensity' => ($intensityCode !== null && isset(self::INTENSITY_MAP[$intensityCode]))
                    ? self::INTENSITY_MAP[$intensityCode]
                    : null,
                'duration_type' => $durationType,
                'duration_value' => $durationValue,
                'target_type' => $targetType,
            ];

            if ($repeatFromStep !== null) {
                $step['repeat_from_step'] = $repeatFromStep;
            }

            if ($repeatCount !== null) {
                $step['repeat_count'] = $repeatCount;
            }

            if ($targetLow !== null && $targetHigh !== null) {
                $step['target_low'] = $targetLow;
                $step['target_high'] = $targetHigh;
            }

            $steps[] = $step;
        }

        return $steps;
    }

    /**
     * Decode a single FIT HR duration threshold: 0..100 = % max HR, >220 = BPM+100,
     * 190..220 above maxHr (or unknown maxHr) = BPM+100, else raw BPM.
     */
    private function decodeHeartRateThreshold(float $raw, ?int $maxHr): ?int
    {
        if ($raw <= 100.0) {
            return ($maxHr !== null && $maxHr > 0) ? (int) round(($raw / 100.0) * $maxHr) : null;
        }

        $hasOffset = $raw > 220.0 || ($raw >= 190.0 && ($maxHr === null || $raw > $maxHr));
        $bpm = (int) round($hasOffset ? ($raw - 100.0) : $raw);

        return ($bpm >= 40 && $bpm <= 230) ? $bpm : null;
    }

    /**
     * Decode a single FIT power threshold: 0..1000 = % FTP, >1000 = Watts + 1000.
     */
    private function decodePowerThreshold(float $raw, ?float $ftp): ?int
    {
        if ($raw > 1000.0) {
            return (int) round($raw - 1000.0);
        }

        if ($raw > 0.0 && $ftp !== null && $ftp > 0.0) {
            return (int) round(($raw / 100.0) * $ftp);
        }

        return null;
    }

    /**
     * Decode a FIT workout_step heart rate target range (low/high).
     *
     * FIT SDK encodes 0..100 as % of max HR and >100 as BPM+100 (e.g. 233..259 -> 133..159),
     * however real Garmin watches (verified in file #1396, description "146bpm") write raw BPM
     * directly into f5/f6 (133..159) instead of adding the SDK +100 offset.
     *
     * @return array{0: int, 1: int}|null
     */
    private function decodeHeartRateTargetRange(
        float $rawLow,
        float $rawHigh,
        ?int $maxHr = null,
        ?string $workoutDescription = null,
    ): ?array {
        if ($rawHigh <= 100.0) {
            if ($maxHr === null || $maxHr <= 0) {
                return null;
            }

            $low = (int) round(($rawLow / 100.0) * $maxHr);
            $high = (int) round(($rawHigh / 100.0) * $maxHr);
        } elseif ($rawHigh > 220.0) {
            $low = (int) round($rawLow - 100.0);
            $high = (int) round($rawHigh - 100.0);
        } else {
            $matchesRawBpmHint = false;

            if ($workoutDescription !== null && preg_match('/\b(\d{2,3})\s*bpm\b/i', $workoutDescription, $matches) === 1) {
                $hintBpm = (float) $matches[1];
                $matchesRawBpmHint = $hintBpm >= $rawLow && $hintBpm <= $rawHigh;
            }

            $hasOffset = ! $matchesRawBpmHint
                && $rawLow >= 190.0
                && ($maxHr === null || $rawHigh > $maxHr);

            $low = (int) round($hasOffset ? ($rawLow - 100.0) : $rawLow);
            $high = (int) round($hasOffset ? ($rawHigh - 100.0) : $rawHigh);
        }

        if ($low < 40 || $high > 230 || $high < $low) {
            return null;
        }

        return [$low, $high];
    }

    /**
     * Decode a FIT workout_step power target range: 0..1000 = % FTP, >1000 = Watts + 1000.
     *
     * @return array{0: int, 1: int}|null
     */
    private function decodePowerTargetRange(float $rawLow, float $rawHigh, ?float $ftp = null): ?array
    {
        if ($rawLow > 1000.0 && $rawHigh > 1000.0) {
            $low = (int) round($rawLow - 1000.0);
            $high = (int) round($rawHigh - 1000.0);
        } elseif ($rawLow <= 1000.0 && $rawHigh <= 1000.0 && $ftp !== null && $ftp > 0.0) {
            $low = (int) round(($rawLow / 100.0) * $ftp);
            $high = (int) round(($rawHigh / 100.0) * $ftp);
        } else {
            return null;
        }

        if ($low < 0 || $high < $low) {
            return null;
        }

        return [$low, $high];
    }

    /**
     * @param  array<int, mixed>  $raw
     * @return array{0: float, 1: float, 2: float, 3: float} [startTime, endTime, duration, elapsed]
     */
    private function extractSplitTiming(array $raw, int $firstUnixTimestamp): array
    {
        $rawStartTs = $this->fieldInt($raw, 9);
        $rawEndTs = $this->fieldInt($raw, 27);
        $rawTimer = $this->fieldNumber($raw, 2);
        $rawElapsed = $this->fieldNumber($raw, 1);

        $startTime = $rawStartTs !== null
            ? (float) max(0, ($rawStartTs + self::FIT_EPOCH_OFFSET) - $firstUnixTimestamp)
            : 0.0;

        $duration = $rawTimer !== null
            ? round($rawTimer / 1000.0, 2)
            : ($rawElapsed !== null ? round($rawElapsed / 1000.0, 2) : 0.0);

        $elapsed = $rawElapsed !== null ? round($rawElapsed / 1000.0, 2) : $duration;

        $endTime = $rawEndTs !== null
            ? (float) max($startTime, ($rawEndTs + self::FIT_EPOCH_OFFSET) - $firstUnixTimestamp)
            : round($startTime + $duration, 2);

        return [$startTime, $endTime, $duration, $elapsed];
    }

    /**
     * @param  array<int, mixed>  $raw
     * @return array{0: ?float, 1: ?float}
     */
    private function decodeCoordinates(array $raw, int $latField, int $lngField): array
    {
        $rawLat = $this->fieldInt($raw, $latField);
        $rawLng = $this->fieldInt($raw, $lngField);

        $lat = $rawLat !== null ? round($rawLat * self::SEMICIRCLE_TO_DEGREES, 7) : null;
        $lng = $rawLng !== null ? round($rawLng * self::SEMICIRCLE_TO_DEGREES, 7) : null;

        if ($lat !== null && ($lat < -90.0 || $lat > 90.0)) {
            $lat = null;
        }

        if ($lng !== null && ($lng < -180.0 || $lng > 180.0)) {
            $lng = null;
        }

        return [$lat, $lng];
    }

    /**
     * Extract extended session-level summary telemetry from FIT session, time-in-zone, workout, and split messages.
     *
     * @param  array<int, mixed>|null  $session
     * @param  list<FitRecord>  $records
     * @param  list<array<int, mixed>>  $timeInZones
     * @param  array<int, mixed>|null  $workout
     * @param  list<array<int, mixed>>  $workoutSteps
     * @param  list<array<int, mixed>>  $rawSplitSummaries
     * @param  list<FitRunWalkSegment>  $runWalkSegments
     * @param  array<int, mixed>|null  $physioMetrics
     * @param  array<int, mixed>|null  $zonesTarget
     * @param  array<string, mixed>  $sessionMetadata
     * @return array<string, mixed>
     */
    private function buildSessionSummary(
        ?array $session,
        array $records,
        array $timeInZones,
        ?array $workout,
        array $workoutSteps,
        array $rawSplitSummaries,
        array $runWalkSegments,
        ?array $physioMetrics = null,
        ?array $zonesTarget = null,
        array $sessionMetadata = [],
        bool $isDoubleCadenceSport = false,
    ): array {
        $summary = [];

        if ($session !== null) {
            $beginStamina = $this->fieldInt($session, 205);
            if ($beginStamina !== null && $beginStamina <= 100) {
                $summary['begin_stamina'] = $beginStamina;
            }

            $endStamina = $this->fieldInt($session, 206);
            if ($endStamina !== null && $endStamina <= 100) {
                $summary['end_stamina'] = $endStamina;
            }

            $minStamina = $this->fieldInt($session, 207);
            if ($minStamina !== null && $minStamina <= 100) {
                $summary['min_stamina'] = $minStamina;
            }

            $feel = $this->fieldInt($session, 192);
            if ($feel !== null && $feel <= 100) {
                $summary['workout_feel'] = $feel;
            }

            $rpe = $this->fieldInt($session, 193);
            if ($rpe !== null && $rpe <= 100) {
                $summary['workout_rpe'] = $rpe;
            }

            $execScore = $this->fieldInt($session, 185);
            if ($execScore !== null && $execScore <= 100) {
                $summary['execution_score'] = $execScore;
            }

            $beginBb = $this->fieldInt($session, 215);
            if ($beginBb !== null && $beginBb <= 100) {
                $summary['begin_body_battery'] = $beginBb;
            }

            $endBb = $this->fieldInt($session, 216);
            if ($endBb !== null && $endBb <= 100) {
                $summary['end_body_battery'] = $endBb;
            }

            $rawGap = $this->fieldNumber($session, 211);
            if ($rawGap !== null && $rawGap > 0.0) {
                $summary['avg_grade_adjusted_speed'] = round($rawGap / 1000.0, 3);
            }

            $rawVertOsc = $this->fieldNumber($session, 89);
            if ($rawVertOsc !== null && $rawVertOsc > 0.0) {
                $summary['avg_vertical_oscillation'] = round($rawVertOsc / 100.0, 2);
            }

            $rawVertRatio = $this->fieldNumber($session, 132);
            if ($rawVertRatio !== null && $rawVertRatio > 0.0) {
                $summary['avg_vertical_ratio'] = round($rawVertRatio / 100.0, 2);
            }

            $rawGct = $this->fieldNumber($session, 91);
            if ($rawGct !== null && $rawGct > 0.0) {
                $summary['avg_ground_contact_time'] = round($rawGct / 10.0, 1);
            }

            // FIT SDK calls session f196 `metabolic_calories`; kept as `bmr_calories` for schema compatibility.
            $bmr = $this->fieldInt($session, 196);
            if ($bmr !== null) {
                $summary['bmr_calories'] = $bmr;
            }

            $sweat = $this->fieldInt($session, 178);
            if ($sweat !== null && $sweat > 0) {
                $summary['sweat_loss_ml'] = $sweat;
            }

            $waterConsumed = $this->fieldInt($session, 179);
            if ($waterConsumed !== null && $waterConsumed > 0) {
                $summary['water_consumed_ml'] = $waterConsumed;
            }

            $caloriesConsumed = $this->fieldInt($session, 177);
            if ($caloriesConsumed !== null && $caloriesConsumed > 0) {
                $summary['calories_consumed'] = $caloriesConsumed;
            }

            $unpavedPct = $this->fieldNumber($session, 219);
            if ($unpavedPct !== null && $unpavedPct >= 0.0 && $unpavedPct <= 100.0) {
                $summary['unpaved_pct'] = round($unpavedPct, 1);
            }

            $grit = $this->fieldNumber($session, 181);
            if ($grit !== null && $grit >= 0.0 && $grit <= 10000.0) {
                $summary['grit'] = round($grit, 2);
            }

            $avgFlow = $this->fieldNumber($session, 187);
            if ($avgFlow !== null && $avgFlow >= 0.0 && $avgFlow <= 100.0) {
                $summary['avg_flow'] = round($avgFlow, 2);
            }

            $jumpCount = $this->fieldInt($session, 183);
            if ($jumpCount !== null && $jumpCount >= 0) {
                $summary['jump_count'] = $jumpCount;
            }

            $leftBalance = $this->decodeUint16LeftBalance($this->fieldInt($session, 37));
            if ($leftBalance !== null) {
                $summary['left_balance'] = $leftBalance;
            }

            $normalizedPower = $this->fieldNumber($session, 34);
            if ($normalizedPower !== null && $normalizedPower > 0.0) {
                $summary['normalized_power'] = round($normalizedPower, 1);
            }

            $tss = $this->fieldNumber($session, 35);
            if ($tss !== null && $tss > 0.0) {
                $summary['tss'] = round($tss / 10.0, 1);
            }

            $intensityFactor = $this->fieldNumber($session, 36);
            if ($intensityFactor !== null && $intensityFactor > 0.0) {
                $summary['intensity_factor'] = round($intensityFactor / 1000.0, 3);
            }

            $thresholdPower = $this->fieldNumber($session, 45);
            if ($thresholdPower !== null && $thresholdPower > 0.0 && $thresholdPower < 2000.0) {
                $summary['threshold_power'] = round($thresholdPower, 1);
            }

            $avgResp = $this->fieldNumber($session, 169);
            if ($avgResp !== null && $avgResp > 0.0) {
                $summary['avg_respiration_rate'] = round($avgResp / 100.0, 2);
            }

            $maxResp = $this->fieldNumber($session, 170);
            if ($maxResp !== null && $maxResp > 0.0) {
                $summary['max_respiration_rate'] = round($maxResp / 100.0, 2);
            }

            $minResp = $this->fieldNumber($session, 180);
            if ($minResp !== null && $minResp > 0.0) {
                $summary['min_respiration_rate'] = round($minResp / 100.0, 2);
            }

            $avgTemp = $this->fieldNumber($session, 57);
            if ($avgTemp !== null && $avgTemp >= -50.0 && $avgTemp <= 80.0) {
                $summary['avg_temperature'] = round($avgTemp, 1);
            }

            $maxTemp = $this->fieldNumber($session, 58);
            if ($maxTemp !== null && $maxTemp >= -50.0 && $maxTemp <= 80.0) {
                $summary['max_temperature'] = round($maxTemp, 1);
            }

            $minTemp = $this->fieldNumber($session, 150);
            if ($minTemp !== null && $minTemp >= -50.0 && $minTemp <= 80.0) {
                $summary['min_temperature'] = round($minTemp, 1);
            }

            $wind = $this->fieldInt($session, 212);
            if ($wind !== null && ($wind === 0 || $wind === 1)) {
                $summary['wind_enabled'] = $wind === 1;
            }

            $totalWork = $this->fieldNumber($session, 48);
            if ($totalWork !== null && $totalWork > 0.0) {
                $summary['total_work'] = round($totalWork, 1);
            }

            $leftTe = $this->fieldNumber($session, 101);
            if ($leftTe !== null && $leftTe <= 200.0) {
                $summary['avg_left_torque_effectiveness'] = round($leftTe / 2.0, 1);
            }

            $rightTe = $this->fieldNumber($session, 102);
            if ($rightTe !== null && $rightTe <= 200.0) {
                $summary['avg_right_torque_effectiveness'] = round($rightTe / 2.0, 1);
            }

            $leftPs = $this->fieldNumber($session, 103);
            if ($leftPs !== null && $leftPs <= 200.0) {
                $summary['avg_left_pedal_smoothness'] = round($leftPs / 2.0, 1);
            }

            $rightPs = $this->fieldNumber($session, 104);
            if ($rightPs !== null && $rightPs <= 200.0) {
                $summary['avg_right_pedal_smoothness'] = round($rightPs / 2.0, 1);
            }
        }

        if ($physioMetrics !== null) {
            $rawRecovery = $this->fieldNumber($physioMetrics, 9);
            if ($rawRecovery !== null && $rawRecovery > 0.0) {
                $summary['recovery_time_hours'] = round($rawRecovery / 60.0, 1);
            }
        }

        // Compute decimal avg temperature from records when available (session f57 is truncated int °C)
        $tempSum = 0.0;
        $tempCount = 0;

        foreach ($records as $record) {
            if (isset($record['temperature'])) {
                $tempSum += $record['temperature'];
                $tempCount++;
            }
        }

        if ($tempCount > 0) {
            $summary['avg_temperature'] = round($tempSum / $tempCount, 1);
        }

        // Time in Zone (MSG 216) for session (reference_mesg = 18): functional threshold power, power zone & HR zone boundaries
        foreach ($timeInZones as $tiz) {
            if ($this->fieldInt($tiz, 0) !== self::MSG_SESSION) {
                continue;
            }

            $functionalThresholdPower = $this->fieldNumber($tiz, 15);
            if ($functionalThresholdPower !== null && $functionalThresholdPower > 0.0 && $functionalThresholdPower < 2000.0) {
                $summary['ftp'] = round($functionalThresholdPower, 1);
            }

            if (isset($tiz[9]) && is_array($tiz[9])) {
                $bounds = [];

                foreach ($tiz[9] as $val) {
                    if (is_int($val) && $val > 0 && $val < 3500) {
                        $bounds[] = $val;
                    }
                }

                if ($bounds !== []) {
                    $summary['power_zone_bounds'] = $bounds;
                }
            }

            if (isset($tiz[6]) && is_array($tiz[6])) {
                $hrBounds = [];

                foreach ($tiz[6] as $val) {
                    if (is_int($val) && $val > 0 && $val < 250) {
                        $hrBounds[] = $val;
                    }
                }

                if ($hrBounds !== []) {
                    $summary['hr_zone_bounds'] = $hrBounds;
                }
            }

            break;
        }

        if (! isset($summary['ftp']) && $zonesTarget !== null) {
            $ztFtp = $this->fieldNumber($zonesTarget, 3);
            if ($ztFtp !== null && $ztFtp > 0.0 && $ztFtp < 2000.0) {
                $summary['ftp'] = round($ztFtp, 1);
            }
        }

        // Structured workout metadata (MSG 26 & 27)
        if ($workout !== null || $workoutSteps !== []) {
            $meta = [];
            $workoutDescription = null;

            if ($workout !== null) {
                if (isset($workout[8]) && is_string($workout[8]) && trim($workout[8]) !== '') {
                    $meta['name'] = trim($workout[8]);
                }

                if (isset($workout[17]) && is_string($workout[17]) && trim($workout[17]) !== '') {
                    $workoutDescription = trim($workout[17]);
                    $meta['description'] = $workoutDescription;
                }
            }

            if ($workoutSteps !== []) {
                $resolvedFtp = $this->resolveFtp($summary);
                $resolvedMaxHr = $this->resolveMaxHrForTargets($records, $sessionMetadata, $timeInZones, $zonesTarget);
                $firstStep = $workoutSteps[0];
                $firstTargetType = $this->fieldInt($firstStep, 3);
                $low = $this->fieldInt($firstStep, 5);
                $high = $this->fieldInt($firstStep, 6);

                if (
                    ($firstTargetType === null || $firstTargetType === 1)
                    && $low !== null
                    && $high !== null
                    && $low > 0
                    && $high > $low
                ) {
                    $hrRange = $this->decodeHeartRateTargetRange((float) $low, (float) $high, $resolvedMaxHr, $workoutDescription);

                    if ($hrRange !== null) {
                        $meta['target_hr_low'] = $hrRange[0];
                        $meta['target_hr_high'] = $hrRange[1];
                    }
                }

                $meta['steps'] = $this->normalizeWorkoutSteps(
                    $workoutSteps,
                    $resolvedFtp,
                    $resolvedMaxHr,
                    $isDoubleCadenceSport,
                    $workoutDescription,
                );
            }

            if ($meta !== []) {
                $summary['workout_meta'] = $meta;
            }
        }

        // Run/Walk/Idle durations from MSG 313 split summaries (or fallback sum of MSG 312 segments)
        foreach ($rawSplitSummaries as $splitSummary) {
            $splitType = $this->fieldInt($splitSummary, 0);
            $rawDuration = $this->fieldNumber($splitSummary, 4);

            if ($rawDuration === null || $rawDuration < 0.0) {
                continue;
            }

            $durationSec = round($rawDuration / 1000.0, 2);

            if ($splitType === 17) {
                $summary['run_duration_seconds'] = $durationSec;
            } elseif ($splitType === 18) {
                $summary['walk_duration_seconds'] = $durationSec;
            } elseif ($splitType === 22) {
                $summary['idle_duration_seconds'] = $durationSec;
            }
        }

        if (! isset($summary['run_duration_seconds']) && $runWalkSegments !== []) {
            $totals = ['run' => 0.0, 'walk' => 0.0, 'idle' => 0.0];

            foreach ($runWalkSegments as $segment) {
                if (isset($totals[$segment['type']])) {
                    $totals[$segment['type']] += $segment['duration_seconds'];
                }
            }

            if ($totals['run'] > 0.0) {
                $summary['run_duration_seconds'] = round($totals['run'], 2);
            }

            if ($totals['walk'] > 0.0) {
                $summary['walk_duration_seconds'] = round($totals['walk'], 2);
            }

            if ($totals['idle'] > 0.0) {
                $summary['idle_duration_seconds'] = round($totals['idle'], 2);
            }
        }

        return $summary;
    }

    /**
     * Extract standalone FIT session and file_id metadata in SI units.
     *
     * Kept separate from sessionSummary so stream sync never collides with provider summary columns.
     *
     * @param  array<int, mixed>|null  $session
     * @param  array<int, mixed>|null  $fileId
     * @return array<string, mixed>
     */
    private function buildSessionMetadata(?array $session, ?array $fileId): array
    {
        $metadata = [];

        if ($session !== null) {
            $isDoubleCadenceSport = $this->isDoubleCadenceSport($session);

            $sportId = $this->fieldInt($session, 5);
            if ($sportId !== null) {
                $metadata['sport_id'] = $sportId;
            }

            $subSportId = $this->fieldInt($session, 6);
            if ($subSportId !== null) {
                $metadata['sub_sport_id'] = $subSportId;
            }

            $startTime = $this->fieldInt($session, 2);
            if ($startTime !== null) {
                $metadata['start_timestamp_utc'] = gmdate('Y-m-d\TH:i:s\Z', $startTime + self::FIT_EPOCH_OFFSET);
            }

            $rawElapsed = $this->fieldNumber($session, 7);
            if ($rawElapsed !== null) {
                $metadata['total_elapsed_time'] = round($rawElapsed / 1000.0, 3);
            }

            $rawTimer = $this->fieldNumber($session, 8);
            if ($rawTimer !== null) {
                $metadata['total_timer_time'] = round($rawTimer / 1000.0, 3);
            }

            $rawDistance = $this->fieldNumber($session, 9);
            if ($rawDistance !== null) {
                $metadata['total_distance'] = round($rawDistance / 100.0, 2);
            }

            $totalCalories = $this->fieldInt($session, 11);
            if ($totalCalories !== null) {
                $metadata['total_calories'] = $totalCalories;
            }

            $avgHr = $this->fieldInt($session, 16);
            if ($avgHr !== null) {
                $metadata['avg_hr'] = $avgHr;
            }

            $maxHr = $this->fieldInt($session, 17);
            if ($maxHr !== null) {
                $metadata['max_hr'] = $maxHr;
            }

            $rawAvgSpeed = $this->fieldNumber($session, 124)
                ?? $this->fieldNumber($session, 14);
            if ($rawAvgSpeed !== null) {
                $metadata['avg_speed'] = round($rawAvgSpeed / 1000.0, 3);
            }

            $rawMaxSpeed = $this->fieldNumber($session, 125)
                ?? $this->fieldNumber($session, 15);
            if ($rawMaxSpeed !== null) {
                $metadata['max_speed'] = round($rawMaxSpeed / 1000.0, 3);
            }

            $rawAscent = $this->fieldNumber($session, 22);
            if ($rawAscent !== null) {
                $metadata['total_ascent'] = round($rawAscent, 1);
            }

            $rawDescent = $this->fieldNumber($session, 23);
            if ($rawDescent !== null) {
                $metadata['total_descent'] = round($rawDescent, 1);
            }

            $rawAvgPower = $this->fieldNumber($session, 20);
            if ($rawAvgPower !== null) {
                $metadata['avg_power'] = round($rawAvgPower, 1);
            }

            $rawMaxPower = $this->fieldNumber($session, 21);
            if ($rawMaxPower !== null) {
                $metadata['max_power'] = round($rawMaxPower, 1);
            }

            $rawAvgCadence = $this->fieldInt($session, 18);
            if ($rawAvgCadence !== null) {
                $fractional = $this->fieldInt($session, 92);
                $cadence = $rawAvgCadence + (($fractional ?? 0) / 128.0);

                if ($isDoubleCadenceSport && $rawAvgCadence <= 127) {
                    $cadence *= 2.0;
                }

                $metadata['avg_cadence'] = round($cadence, 2);
            }

            $rawMaxCadence = $this->fieldInt($session, 19);
            if ($rawMaxCadence !== null) {
                $fractional = $this->fieldInt($session, 93);
                $cadence = $rawMaxCadence + (($fractional ?? 0) / 128.0);

                if ($isDoubleCadenceSport && $rawMaxCadence <= 127) {
                    $cadence *= 2.0;
                }

                $metadata['max_cadence'] = round($cadence, 2);
            }
        }

        if ($fileId !== null) {
            $manufacturerId = $this->fieldInt($fileId, 1);
            if ($manufacturerId !== null) {
                $metadata['manufacturer_id'] = $manufacturerId;
            }

            $productId = $this->fieldInt($fileId, 2);
            if ($productId !== null) {
                $metadata['product_id'] = $productId;
            }
        }

        return $metadata;
    }

    /**
     * Minetti's energy cost of running polynomial C(i) in J/(kg*m).
     */
    private function minettiEnergyCost(float $grade): float
    {
        $g2 = $grade * $grade;
        $g3 = $g2 * $grade;
        $g4 = $g3 * $grade;
        $g5 = $g4 * $grade;

        return (155.4 * $g5)
            - (30.4 * $g4)
            - (43.3 * $g3)
            + (46.3 * $g2)
            + (19.5 * $grade)
            + self::MINETTI_FLAT_COST;
    }

    private function haversineMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $phi1 = deg2rad($lat1);
        $phi2 = deg2rad($lat2);
        $deltaPhi = deg2rad($lat2 - $lat1);
        $deltaLambda = deg2rad($lng2 - $lng1);

        $a = (sin($deltaPhi / 2.0) ** 2)
            + (cos($phi1) * cos($phi2) * (sin($deltaLambda / 2.0) ** 2));

        $c = 2.0 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));

        return self::EARTH_RADIUS_METERS * $c;
    }

    /**
     * @param  array<int, mixed>  $fields
     */
    private function fieldInt(array $fields, int $fieldNum): ?int
    {
        if (! isset($fields[$fieldNum])) {
            return null;
        }

        $value = $fields[$fieldNum];

        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return (int) round($value);
        }

        return null;
    }

    /**
     * @param  array<int, mixed>  $fields
     */
    private function fieldNumber(array $fields, int $fieldNum): ?float
    {
        if (! isset($fields[$fieldNum])) {
            return null;
        }

        $value = $fields[$fieldNum];

        if (is_float($value) || is_int($value)) {
            return (float) $value;
        }

        return null;
    }
}
