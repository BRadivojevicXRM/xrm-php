<?php
/**
 * GPS Events API Receiver
 * Receives GPS events via POST requests from external clients
 * Includes API key authentication for security
 */

require_once '../security.php';
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Key");

// Handle preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require '../incConn/createconnection2.php'; // provides $con (sqlsrv)

class GPSEventAPIReceiver {
    private $con;
    private $eventTypeMappings = [
        'speed' => 1,
        'fuel' => 22,
        'service_due' => 50,
        'service_warning' => 51,
        'coolant_temp' => 98,
        'rpm' => 99,
        'dtc' => 100
    ];

    // API Keys - Define your clients here
    // Format: 'api_key' => 'client_name'
    private $validApiKeys = [
        'astracking_62f8d7c4a3e1b9f5c2d8e7a9b1c4d6f8' => 'ASTracking',
        'test_xrm_1234567890abcdef1234567890abcdef' => 'XRM Test Client'
    ];

    public function __construct($connection) {
        $this->con = $connection;
    }

    /**
     * Validate API key from request headers
     */
    public function validateApiKey() {
        // Check X-API-Key header first, then Authorization header
        $apiKey = isset($_SERVER['HTTP_X_API_KEY']) ? $_SERVER['HTTP_X_API_KEY'] : null;
        
        if (!$apiKey && isset($_SERVER['HTTP_AUTHORIZATION'])) {
            // Extract from Bearer token format: "Bearer api_key_here"
            $authHeader = $_SERVER['HTTP_AUTHORIZATION'];
            if (strpos($authHeader, 'Bearer ') === 0) {
                $apiKey = substr($authHeader, 7);
            }
        }

        // Check POST parameter as fallback
        if (!$apiKey && isset($_POST['api_key'])) {
            $apiKey = $_POST['api_key'];
        }

        if (!$apiKey) {
            return [
                'valid' => false,
                'message' => 'Missing API key. Provide via X-API-Key header or api_key parameter'
            ];
        }

        if (!isset($this->validApiKeys[$apiKey])) {
            return [
                'valid' => false,
                'message' => 'Invalid API key'
            ];
        }

        return [
            'valid' => true,
            'client' => $this->validApiKeys[$apiKey]
        ];
    }

    /**
     * Receive and process a single GPS event
     */
    public function receiveEvent($postData) {
        $result = [
            'success' => false,
            'message' => '',
            'event_id' => null,
            'errors' => []
        ];

        // Validate required fields
        if (empty($postData['vehicle_id'])) {
            $result['message'] = 'Missing required field: vehicle_id';
            error_log("[GPS_EVENT_API] Error - Missing vehicle_id. Data: " . json_encode($postData));
            return $result;
        }

        if (empty($postData['event_type'])) {
            $allowedTypes = implode(', ', array_values($this->eventTypeMappings));
            $result['message'] = "Missing required field: event_type. This field is mandatory. Allowed values: {$allowedTypes}";
            error_log("[GPS_EVENT_API] Error - Missing event_type. Vehicle ID: " . ($postData['vehicle_id'] ?? 'unknown') . ". Data: " . json_encode($postData));
            return $result;
        }

        if (empty($postData['message'])) {
            $result['message'] = 'Missing required field: message';
            error_log("[GPS_EVENT_API] Error - Missing message. Vehicle ID: " . ($postData['vehicle_id'] ?? 'unknown') . ". Data: " . json_encode($postData));
            return $result;
        }

        try {
            // Extract and validate event type
            $eventTypeInput = $postData['event_type'];
            $eventType = is_numeric($eventTypeInput) ? intval($eventTypeInput) : ($this->eventTypeMappings[$eventTypeInput] ?? null);

            if (!$eventType) {
                $allowedTypes = implode(', ', array_values($this->eventTypeMappings));
                $result['message'] = "Invalid event_type '{$eventTypeInput}'. Allowed: {$allowedTypes}";
                error_log("[GPS_EVENT_API] Error - Invalid event_type: '{$eventTypeInput}'. Vehicle ID: {$vehicleId}");
                return $result;
            }

            // Extract basic event data - SAME AS collect_gps_events.php
            $eventId = isset($postData['_id']['$oid']) ? $postData['_id']['$oid'] : null;
            $message = isset($postData['message']) ? $postData['message'] : '';
            $vehicleId = $postData['vehicle_id'];
            $vehicleGroupId = null;
            
            if (isset($postData['vehicle_group'])) {
                if (is_array($postData['vehicle_group']) && isset($postData['vehicle_group']['group_id'])) {
                    $vehicleGroupId = $postData['vehicle_group']['group_id'];
                } elseif (is_numeric($postData['vehicle_group'])) {
                    $vehicleGroupId = $postData['vehicle_group'];
                }
            }

            // Extract vehicle info - SAME AS collect_gps_events.php
            $vehicleManufacturer = $postData['vehicle']['manufacturer'] ?? null;
            $vehicleModel = $postData['vehicle']['model'] ?? null;
            $vehiclePlates = $postData['vehicle']['plates'] ?? null;
            $vehicleChassis = $postData['vehicle']['chassis_number'] ?? null;
            $vehicleYear = $postData['vehicle']['production_year'] ?? null;

            // Extract event specific values - SAME AS collect_gps_events.php
            $eventValue = $postData['event_value'] ?? null;
            $eventDiff = $postData['event_diff'] ?? null;
            $gpsSpeed = $postData['gps_speed'] ?? null;
            $angle = $postData['angle'] ?? null;

            // Extract location data - SAME AS collect_gps_events.php
            $latitude = $postData['geo_data']['lat'] ?? null;
            $longitude = $postData['geo_data']['lon'] ?? null;
            $placeName = $postData['geo_data']['name'] ?? null;
            $placeFullAddress = $postData['geo_data']['display_name'] ?? null;
            $locationJson = $postData['vehicle']['location_json'] ?? null;

            // Timestamps - SAME AS collect_gps_events.php
            $eventTimestamp = $postData['timestamp'] ?? null;
            $updatedAtMongo = null;
            if (isset($postData['updated_at']['$date'])) {
                $updatedAtMongo = date('Y-m-d H:i:s', strtotime($postData['updated_at']['$date']));
            }

            // Event specific fields - SAME AS collect_gps_events.php
            $numberOfDtc = $postData['number_of_dtc'] ?? null;
            $faultCodes = isset($postData['fault_codes']) ? json_encode($postData['fault_codes']) : null;
            $serviceInterval = $postData['service_interval'] ?? null;
            $totalMileage = $postData['total_mileage'] ?? null;
            $nextServiceAt = $postData['next_service_at'] ?? null;
            $mileageSource = $postData['mileage_source'] ?? null;
            $prevFuelGapMinutes = $postData['prev_fuel_gap_minutes'] ?? null;
            $prevFuelTs = $postData['prev_fuel_ts'] ?? null;
            $expectedTimeGap = $postData['expected_time_gap'] ?? null;
            $eventRpmThresholdMin = $postData['event_rpm_threshold_min'] ?? null;
            $eventRpmThresholdMax = $postData['event_rpm_threshold_max'] ?? null;
            $eventTimeElapsedThreshold = $postData['event_time_elapsed_threshold'] ?? null;

            // Prepare parameters
            $params = [
                [$eventId, SQLSRV_PARAM_IN],
                [$eventType, SQLSRV_PARAM_IN],
                [$message, SQLSRV_PARAM_IN],
                [$vehicleId, SQLSRV_PARAM_IN],
                [$vehicleGroupId, SQLSRV_PARAM_IN],
                [$vehicleManufacturer, SQLSRV_PARAM_IN],
                [$vehicleModel, SQLSRV_PARAM_IN],
                [$vehiclePlates, SQLSRV_PARAM_IN],
                [$vehicleChassis, SQLSRV_PARAM_IN],
                [$vehicleYear, SQLSRV_PARAM_IN],
                [$eventValue, SQLSRV_PARAM_IN],
                [$eventDiff, SQLSRV_PARAM_IN],
                [$gpsSpeed, SQLSRV_PARAM_IN],
                [$angle, SQLSRV_PARAM_IN],
                [$numberOfDtc, SQLSRV_PARAM_IN],
                [$faultCodes, SQLSRV_PARAM_IN],
                [$serviceInterval, SQLSRV_PARAM_IN],
                [$totalMileage, SQLSRV_PARAM_IN],
                [$nextServiceAt, SQLSRV_PARAM_IN],
                [$mileageSource, SQLSRV_PARAM_IN],
                [$prevFuelGapMinutes, SQLSRV_PARAM_IN],
                [$prevFuelTs, SQLSRV_PARAM_IN],
                [$expectedTimeGap, SQLSRV_PARAM_IN],
                [$eventRpmThresholdMin, SQLSRV_PARAM_IN],
                [$eventRpmThresholdMax, SQLSRV_PARAM_IN],
                [$eventTimeElapsedThreshold, SQLSRV_PARAM_IN],
                [$latitude, SQLSRV_PARAM_IN],
                [$longitude, SQLSRV_PARAM_IN],
                [$placeName, SQLSRV_PARAM_IN],
                [$placeFullAddress, SQLSRV_PARAM_IN],
                [$locationJson, SQLSRV_PARAM_IN],
                [$eventTimestamp, SQLSRV_PARAM_IN],
                [$updatedAtMongo, SQLSRV_PARAM_IN]
            ];

            $sql = "EXEC _xrm_insert_gps_event 
                    @event_id = ?, 
                    @event_type = ?,
                    @message = ?,
                    @vehicle_id = ?,
                    @vehicle_group_id = ?,
                    @vehicle_manufacturer = ?,
                    @vehicle_model = ?,
                    @vehicle_plates = ?,
                    @vehicle_chassis = ?,
                    @vehicle_year = ?,
                    @event_value = ?,
                    @event_diff = ?,
                    @gps_speed = ?,
                    @angle = ?,
                    @number_of_dtc = ?,
                    @fault_codes = ?,
                    @service_interval = ?,
                    @total_mileage = ?,
                    @next_service_at = ?,
                    @mileage_source = ?,
                    @prev_fuel_gap_minutes = ?,
                    @prev_fuel_ts = ?,
                    @expected_time_gap = ?,
                    @event_rpm_threshold_min = ?,
                    @event_rpm_threshold_max = ?,
                    @event_time_elapsed_threshold = ?,
                    @latitude = ?,
                    @longitude = ?,
                    @place_name = ?,
                    @place_full_address = ?,
                    @location_json = ?,
                    @event_timestamp = ?,
                    @updated_at_mongo = ?";

            $stmt = sqlsrv_query($this->con, $sql, $params);

            if ($stmt === false) {
                $errors = sqlsrv_errors();
                throw new Exception("Database error: " . json_encode($errors));
            }

            $result['success'] = true;
            $result['message'] = "Event inserted successfully";
            $result['event_id'] = $eventId;
            $result['event_type'] = $eventType;
            $result['vehicle_id'] = $vehicleId;

            sqlsrv_free_stmt($stmt);
            error_log("[GPS_EVENT_API] Success - Event inserted. Type: {$eventType}, Vehicle: {$vehicleId}, Event ID: {$eventId}");

        } catch (Exception $e) {
            $result['message'] = "Error: " . $e->getMessage();
            $result['errors'][] = $e->getMessage();
        }

        return $result;
    }
}

// Main handler
$response = [
    'success' => false,
    'message' => '',
    'data' => null
];

// Handle preflight
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// Only accept POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    $response['message'] = 'Only POST requests are allowed';
    echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

// Validate API key
$receiver = new GPSEventAPIReceiver($con);
$authValidation = $receiver->validateApiKey();

if (!$authValidation['valid']) {
    http_response_code(401);
    $response['message'] = $authValidation['message'];
    echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

// Parse POST data
$postData = $_POST;

// Also check for JSON payload
if (empty($postData) && isset($GLOBALS['HTTP_RAW_POST_DATA'])) {
    $jsonData = json_decode($GLOBALS['HTTP_RAW_POST_DATA'], true);
    if (is_array($jsonData)) {
        $postData = $jsonData;
    }
}

// Alternative: check php://input for JSON
if (empty($postData)) {
    $rawInput = file_get_contents('php://input');
    if ($rawInput) {
        $jsonData = json_decode($rawInput, true);
        if (is_array($jsonData)) {
            $postData = $jsonData;
        }
    }
}

if (empty($postData)) {
    http_response_code(400);
    $response['message'] = 'No event data provided';
    echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

// Receive the event
$result = $receiver->receiveEvent($postData);

if ($result['success']) {
    http_response_code(201);
} else {
    http_response_code(400);
}

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
?>
