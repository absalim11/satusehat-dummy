<?php
/**
 * SATUSEHAT Dummy Data Pusher
 * This script automates the process of sending dummy FHIR resources to SATUSEHAT
 */

class SATUSEHATPusher {

    private $config;
    private $accessToken;
    private $tokenExpiry;
    private $baseUrl;
    private $facility;
    private $logger;

    public function __construct($facilityName = null, $overrideDate = null) {
        $this->loadConfig();

        // Set default facility if none specified
        $this->facility = $facilityName ? $facilityName : array_key_first($this->config);

        // Use the first available facility if specified facility not found
        if (!isset($this->config[$this->facility])) {
            $this->facility = array_key_first($this->config);
        }

        // If an override date is provided, update the in-memory config for the current facility.
        // All subsequent operations in this instance will use this new date.
        if ($overrideDate !== null && isset($this->config[$this->facility])) {
            $this->config[$this->facility]['DateCreated'] = $overrideDate;
        }

        // Get base URL from config (or default to staging)
        $this->baseUrl = $this->config['satusehat_config']['base_url'] ?? 'https://api-satusehat-stg.dto.kemkes.go.id';

        // Initialize logger
        $this->logger = new Logger();
    }
    
    /**
     * Load configuration from Config.json file
     */
    private function loadConfig() {
        $configPath = __DIR__ . '/Config.json';
        if (!file_exists($configPath)) {
            throw new Exception('Config.json file not found!');
        }

        $configContent = file_get_contents($configPath);
        $config = json_decode($configContent, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception('Invalid JSON in Config.json: ' . json_last_error_msg());
        }

        // The config structure appears to be different from what was expected
        // Check if it's the original format (not using 'facilities' key)
        if (isset($config[0]) || array_key_exists(0, $config)) {
            // This looks like an invalid JSON structure, let's handle the actual format
            $this->config = $config;
        } else {
            $this->config = $config;
        }

        // Set up SATUSEHAT config defaults
        $this->config['satusehat_config'] = $this->config['satusehat_config'] ?? [
            'base_url' => 'https://api-satusehat.kemkes.go.id/fhir-r4/v1',
            'token_url' => 'https://api-satusehat.kemkes.go.id/oauth2/v1/accesstoken?grant_type=client_credentials',
            'is_production' => true,
            'sleep_time' => 1
        ];
    }
    
    /**
     * Get OAuth2 Access Token from SATUSEHAT
     */
    public function getAccessToken() {
        $clientId = $this->config[$this->facility]['ClientId'] ?? '';
        $clientSecret = $this->config[$this->facility]['ClientSecreet'] ?? '';  // Note: typo is from original config

        if (empty($clientId) || empty($clientSecret)) {
            throw new Exception("Client ID and Client Secret are required for facility: {$this->facility}");
        }

        // Use proper token URL for client credentials grant
        $tokenUrl = $this->config['satusehat_config']['token_url'] ?? 'https://api-satusehat.kemkes.go.id/oauth2/v1/accesstoken?grant_type=client_credentials';

        // Initialize cURL
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $tokenUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'client_id' => $clientId,
                'client_secret' => $clientSecret
            ]),
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/x-www-form-urlencoded'
            ]
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($error) {
            throw new Exception("CURL Error: {$error}");
        }

        if ($httpCode !== 200) {
            throw new Exception("HTTP Error {$httpCode}: {$response}");
        }

        // Check if response is empty
        if (empty($response)) {
            throw new Exception("Empty response received from SATUSEHAT token endpoint");
        }

        $this->logger->log("Full response from SATUSEHAT token endpoint: {$response}");

        $responseData = json_decode($response, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            // Log the actual response for debugging
            $this->logger->log("Non-JSON response from SATUSEHAT token endpoint: {$response}");
            throw new Exception("Invalid JSON response from SATUSEHAT token endpoint: " . json_last_error_msg() . " - Raw response: {$response}");
        }

        if (!isset($responseData['access_token'])) {
            throw new Exception("Access token not found in response: " . json_encode($responseData));
        }

        $this->accessToken = $responseData['access_token'];

        // Store token expiry if provided (default to 1 hour if not specified)
        $expiresIn = $responseData['expires_in'] ?? 3600; // Default to 1 hour
        $this->tokenExpiry = time() + $expiresIn - 60; // Refresh 1 minute before expiry

        $this->logger->log("Access token acquired for facility {$this->facility}. Expires at: " . date('c', $this->tokenExpiry));

        // Display the token (first 20 characters for security reasons)
        $this->logger->log("Access token (first 20 chars): " . substr($this->accessToken, 0, 20) . "...");

        return $this->accessToken;
    }

    /**
     * Check if token needs to be refreshed
     */
    private function isTokenExpired() {
        // If no expiry set or we're past the expiry time, token is expired
        return $this->tokenExpiry && time() >= $this->tokenExpiry;
    }

    /**
     * Refresh access token if needed
     */
    private function ensureValidToken() {
        if (!$this->accessToken || $this->isTokenExpired()) {
            $this->logger->log("Refreshing access token...");
            $this->getAccessToken();
        }
    }

    /**
     * Send FHIR resource to SATUSEHAT with retry logic and logging
     */
    public function sendResource($resourceType, $resourceData, $maxRetries = 3) {
        $this->logger->log("About to send {$resourceType} resource, ensuring token is valid...");
        $this->ensureValidToken();

        // Confirm we have a valid access token before proceeding
        if (empty($this->accessToken)) {
            throw new Exception("No access token available after attempting to refresh");
        }

        $url = $this->baseUrl . '/' . $resourceType;
        $this->logger->log("Sending {$resourceType} resource to SATUSEHAT endpoint: {$url}");
        $this->logger->log("Base URL being used: {$this->baseUrl}");
        $this->logger->log("Is production mode: " . ($this->config['satusehat_config']['is_production'] ? 'YES' : 'NO'));

        // Log the request to a JSON file
        $this->logTransaction($resourceType, $url, $resourceData, null);

        $attempt = 0;
        $lastError = null;

        while ($attempt < $maxRetries) {
            $attempt++;

            // Ensure we have a valid token before making the request
            $this->ensureValidToken();

            $this->logger->log("Sending {$resourceType} resource to: {$url}");
            $this->logger->log("Using access token (first 20 chars): " . substr($this->accessToken, 0, 20) . "...");

            // Log exactly what JSON is being sent
            $jsonPayload = json_encode($resourceData, JSON_UNESCAPED_SLASHES);
            $this->logger->log("Sending JSON payload: {$jsonPayload}");

            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => '',
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_TIMEOUT => 0,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_POSTFIELDS => $jsonPayload,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_USERAGENT => 'PostmanRuntime/7.29.2',
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $this->accessToken,
                    'Content-Type: application/json'
                ]
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);

            if ($error) {
                $this->logger->log("CURL Error on attempt {$attempt}: {$error}");
                $lastError = $error;

                if ($attempt < $maxRetries) {
                    $sleepTime = $this->config['satusehat_config']['sleep_time'] ?? 1;
                    sleep($sleepTime * $attempt); // Exponential backoff
                    continue;
                } else {
                    $this->logTransaction($resourceType, $url, $resourceData, $response, $error);
                    throw new Exception("CURL Error sending {$resourceType} after {$maxRetries} attempts: {$lastError}");
                }
            }

            // Safely decode JSON response
            $responseData = null;  // Initialize to null to avoid undefined variable errors
            if (!empty($response)) {
                $responseData = json_decode($response, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    // Log the actual response for debugging
                    $this->logger->log("Non-JSON response received when sending {$resourceType}: {$response}");
                    // Don't immediately fail - let the HTTP status code handling decide
                    $responseData = null;
                }
            }

            // If we get a 401, it might mean the token expired unexpectedly
            if ($httpCode === 401) {
                $this->logger->log("Received 401 error on attempt {$attempt}, refreshing token...");
                $this->getAccessToken();

                if ($attempt < $maxRetries) {
                    continue; // Retry with new token
                }
            }
            // Handle server errors that might be temporary
            else if ($httpCode >= 500) {
                $this->logger->log("Received {$httpCode} error on attempt {$attempt}, retrying...");

                if ($attempt < $maxRetries) {
                    $sleepTime = $this->config['satusehat_config']['sleep_time'] ?? 1;
                    sleep($sleepTime * $attempt); // Exponential backoff
                    continue;
                }
            }
            // Handle rate limiting
            else if ($httpCode === 429) {
                $this->logger->log("Rate limited on attempt {$attempt}, waiting before retry...");
                sleep(5); // Wait 5 seconds for rate limiting

                if ($attempt < $maxRetries) {
                    continue;
                }
            }
            // Success or other error codes
            else {
                break;
            }
        }

        // Update the log with the response
        $this->logTransaction($resourceType, $url, $resourceData, $response);

        return [
            'http_code' => $httpCode,
            'response' => $responseData,
            'raw_response' => $response,
            'attempts' => $attempt
        ];
    }

    /**
     * Send FHIR PATCH resource to SATUSEHAT to update a resource
     */
    public function patchResource($resourceType, $resourceId, $patchData, $maxRetries = 3) {
        $this->logger->log("About to PATCH {$resourceType}/{$resourceId}, ensuring token is valid...");
        $this->ensureValidToken();

        if (empty($this->accessToken)) {
            throw new Exception("No access token available for PATCH operation");
        }

        $url = $this->baseUrl . '/' . $resourceType . '/' . $resourceId;
        $this->logger->log("PATCHing resource at SATUSEHAT endpoint: {$url}");

        $attempt = 0;
        $lastError = null;

        while ($attempt < $maxRetries) {
            $attempt++;
            $this->ensureValidToken();

            $jsonPayload = json_encode($patchData, JSON_UNESCAPED_SLASHES);
            $this->logger->log("Sending PATCH payload: {$jsonPayload}");

            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => 'PATCH',
                CURLOPT_POSTFIELDS => $jsonPayload,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $this->accessToken,
                    'Content-Type: application/json-patch+json'
                ]
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);

            if ($error) {
                $this->logger->log("CURL Error on PATCH attempt {$attempt}: {$error}");
                $lastError = $error;
                if ($attempt < $maxRetries) {
                    sleep(1 * $attempt);
                    continue;
                }
                throw new Exception("CURL Error PATCHing {$resourceType} after {$maxRetries} attempts: {$lastError}");
            }

            if ($httpCode === 401) {
                $this->logger->log("Received 401 on PATCH attempt {$attempt}, refreshing token...");
                $this->getAccessToken();
                if ($attempt < $maxRetries) continue;
            } else if ($httpCode >= 500 || $httpCode === 429) {
                $this->logger->log("Received {$httpCode} on PATCH attempt {$attempt}, retrying...");
                if ($attempt < $maxRetries) {
                    sleep(1 * $attempt);
                    continue;
                }
            } else {
                break;
            }
        }
        
        $responseData = json_decode($response, true);
        $this->logger->log("PATCH response for {$resourceType}/{$resourceId} (HTTP {$httpCode}): " . $response);

        return [
            'http_code' => $httpCode,
            'response' => $responseData,
            'raw_response' => $response,
            'attempts' => $attempt
        ];
    }

    /**
     * Log transaction request and response to a JSON file
     */
    private function logTransaction($resourceType, $url, $requestJson, $responseJson = null, $error = null) {
        // Create logs/transactions directory if it doesn't exist
        $logDir = __DIR__ . '/logs/transactions';
        if (!file_exists($logDir)) {
            mkdir($logDir, 0755, true);
        }

        // Create filename: FACILITY_ResourceType_REQUEST_DATE.json (only one per day)
        $fileName = $this->facility . '_' . $resourceType . '_REQUEST_' . date('Y-m-d') . '.json';
        $filePath = $logDir . '/' . $fileName;

        $logData = [
            'timestamp' => date('c'),
            'date' => date('Y-m-d'),
            'url_target' => $url,
            'facility' => $this->facility,
            'resource_type' => $resourceType,
            'json_request' => $requestJson,
            'json_response' => $responseJson !== null ? json_decode($responseJson, true) : null,
            'raw_response' => $responseJson,  // Keep raw response for debugging
            'error' => $error
        ];

        // Write the log data to file - this will overwrite for the same date
        file_put_contents($filePath, json_encode($logData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
    
    /**
     * Validate FHIR resource against basic requirements
     */
    public function validateResource($resourceData) {
        if (!isset($resourceData['resourceType'])) {
            throw new Exception('Missing resourceType in FHIR resource');
        }

        // Note: Not all FHIR resources require an 'id' or 'identifier' field
        // The 'id' is often assigned by the server upon creation
        // The 'identifier' is optional for many resource types

        // Basic structure validation would happen here
        return true;
    }
    
    /**
     * Load template from template directory
     */
    public function loadTemplate($resourceType) {
        $templatePath = __DIR__ . '/template/' . ucfirst($resourceType) . '.json';
        
        if (!file_exists($templatePath)) {
            throw new Exception("Template not found: {$templatePath}");
        }
        
        $templateContent = file_get_contents($templatePath);
        $template = json_decode($templateContent, true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception("Invalid JSON in template {$resourceType}: " . json_last_error_msg());
        }
        
        return $template;
    }
    
    /**
     * Replace template placeholders with configured values from Config.json
     */
    private function replacePlaceholdersWithConfigValues($resourceData) {
        $facilityConfig = $this->config[$this->facility] ?? [];

        // Replace placeholders with configured values
        $resourceData = $this->processPlaceholders($resourceData, $facilityConfig);

        return $resourceData;
    }

    /**
     * Recursively process all placeholders in the resource and replace with configured values
     */
    private function processPlaceholders($data, $facilityConfig) {
        if (is_string($data)) {
            // Replace placeholders like {patientID}, {encounterID}, etc.
            $data = $this->replacePlaceholder($data, $facilityConfig);
        } elseif (is_array($data)) {
            foreach ($data as $key => $value) {
                $data[$key] = $this->processPlaceholders($value, $facilityConfig);
            }
        }

        return $data;
    }

    /**
     * Replace individual placeholders in a string
     */
    private function replacePlaceholder($str, $facilityConfig) {
        // Define mapping between placeholder names and config keys
        $placeholderMap = [
            'patientID' => 'PatientId',
            'patientName' => 'PatientName',
            'encounterID' => 'EncounterId',
            'practitionerID' => 'PractitionerId',
            'practitionerName' => 'PractitionerName',
            'organizationID' => 'OrganizationId',
            'locationID' => 'LocationId',
            'observationID' => 'ObservationId',
            'conditionID' => 'ConditionId',
            'specimenID' => 'SpecimenId',
            'serviceRequestID' => 'ServiceRequestId',
            'dateCreated' => 'DateCreated',
            'dateCreateText' => 'DateCreateText',
            'facilityName' => null // Special case - use facility name directly
        ];

        foreach ($placeholderMap as $placeholder => $configKey) {
            $search = '{' . $placeholder . '}';

            if ($configKey === null) {
                // Special case for facility name
                if ($placeholder === 'facilityName') {
                    $str = str_replace($search, $this->facility, $str);
                }
            } else {
                $value = $facilityConfig[$configKey] ?? $search; // Keep placeholder if config value doesn't exist

                // Special handling for PatientId to ensure it starts with 'P'
                if ($configKey === 'PatientId' && $value && substr($value, 0, 1) !== 'P') {
                    $value = 'P' . $value;
                }

                // Process the value for nested placeholders (like date formatting)
                if ($configKey === 'DateCreateText') {
                    $value = $this->processNestedPlaceholders($value, $facilityConfig);
                }

                $str = str_replace($search, $value, $str);
            }
        }

        // Handle special date formatting placeholders that may not be in config
        $dateCreated = $facilityConfig['DateCreated'] ?? date('c');
        $dateCreatedIndo = $this->formatDateIndonesia($dateCreated);
        $str = str_replace('{dateCreatedIndo}', $dateCreatedIndo, $str);

        return $str;
    }

    /**
     * Format a date in Indonesian format (e.g., "Senin, 17 Desember 2024")
     */
    private function formatDateIndonesia($dateString) {
        $timestamp = strtotime($dateString);
        if (!$timestamp) {
            return $dateString; // Return original if parsing fails
        }

        $dayNames = [
            'Sunday' => 'Minggu',
            'Monday' => 'Senin',
            'Tuesday' => 'Selasa',
            'Wednesday' => 'Rabu',
            'Thursday' => 'Kamis',
            'Friday' => 'Jumat',
            'Saturday' => 'Sabtu'
        ];

        $monthNames = [
            'January' => 'Januari',
            'February' => 'Februari',
            'March' => 'Maret',
            'April' => 'April',
            'May' => 'Mei',
            'June' => 'Juni',
            'July' => 'Juli',
            'August' => 'Agustus',
            'September' => 'September',
            'October' => 'Oktober',
            'November' => 'November',
            'December' => 'Desember'
        ];

        $englishDay = date('l', $timestamp);
        $englishMonth = date('F', $timestamp);
        $day = date('j', $timestamp);
        $year = date('Y', $timestamp);

        $indonesianDay = $dayNames[$englishDay] ?? $englishDay;
        $indonesianMonth = $monthNames[$englishMonth] ?? $englishMonth;

        return "$indonesianDay, $day $indonesianMonth $year";
    }

    /**
     * Process nested placeholders in a string (like {dateCreatedIndo} inside DateCreateText)
     */
    private function processNestedPlaceholders($str, $facilityConfig) {
        // First replace basic placeholders inside the string
        $placeholderMap = [
            'patientName' => 'PatientName',
            'dateCreated' => 'DateCreated'
        ];

        foreach ($placeholderMap as $placeholder => $configKey) {
            $search = '{' . $placeholder . '}';
            $value = $facilityConfig[$configKey] ?? $search;
            $str = str_replace($search, $value, $str);
        }

        // Then handle special date formatting placeholders
        $dateCreated = $facilityConfig['DateCreated'] ?? date('c');
        $dateCreatedIndo = $this->formatDateIndonesia($dateCreated);
        $str = str_replace('{dateCreatedIndo}', $dateCreatedIndo, $str);

        return $str;
    }

    /**
     * Send a single resource with template loading and processing
     */
    public function sendResourceFromTemplate($resourceType, $customData = []) {
        $template = $this->loadTemplate($resourceType);
        
        // Merge custom data with template
        $resourceData = array_merge_recursive($template, $customData);
        
        // Validate resource
        $this->validateResource($resourceData);
        
        // Log original template before placeholder replacement
        $this->logger->log("Original template for {$resourceType} before placeholder replacement");

        // Replace template placeholders with configured values from Config.json
        $resourceData = $this->replacePlaceholdersWithConfigValues($resourceData);

        // Log resource data after placeholder replacement for debugging
        $this->logger->log("Resource data after placeholder replacement for {$resourceType}: " . json_encode($resourceData, JSON_UNESCAPED_SLASHES));

        // Update timestamp based on config (should be done after placeholder replacement)
        $facilityConfig = $this->config[$this->facility] ?? [];
        $dateCreated = $facilityConfig['DateCreated'] ?? date('c');

        if (isset($resourceData['meta'])) {
            $resourceData['meta']['lastUpdated'] = $dateCreated;
        } else {
            $resourceData['meta'] = ['lastUpdated' => $dateCreated];
        }

        // Log final resource data before sending
        $this->logger->log("Final resource data before sending {$resourceType}: " . json_encode($resourceData, JSON_UNESCAPED_SLASHES));

        // Send the resource
        $result = $this->sendResource($resourceType, $resourceData, 3);

        // If EpisodeOfCare was created successfully, PATCH status to finished
        if ($resourceType === 'EpisodeOfCare' 
            && isset($result['http_code']) 
            && $result['http_code'] === 201 
            && isset($result['response']['id'])) 
        {
            $resourceId = $result['response']['id'];
            $this->logger->log("Successfully created EpisodeOfCare with ID {$resourceId}. Now attempting to PATCH status to 'finished'.");

            $patchPayload = [
                [
                    'op' => 'replace',
                    'path' => '/status',
                    'value' => 'finished'
                ]
            ];

            $patchResult = $this->patchResource('EpisodeOfCare', $resourceId, $patchPayload);

            if (isset($patchResult['http_code']) && $patchResult['http_code'] === 200) {
                $this->logger->log("Successfully PATCHed EpisodeOfCare/{$resourceId} to finished.");
                // Optionally, we can merge the patch result into the main result if needed
                $result['patch_result'] = $patchResult;
            } else {
                $this->logger->log("Failed to PATCH EpisodeOfCare/{$resourceId}.");
                $result['patch_result'] = $patchResult;
            }
        }

        return $result;
    }
    
    /**
     * Get current access token
     */
    public function getStoredToken() {
        return $this->accessToken;
    }
    
    /**
     * Set access token manually (for cases where token is retrieved separately)
     */
    public function setAccessToken($token) {
        $this->accessToken = $token;
    }
}

// Function to send resources based on command-line arguments
function processCommandLine() {
    global $argv;
    
    if (php_sapi_name() !== 'cli') {
        die("This script must be run from command line\n");
    }
    
    if (count($argv) < 2) {
        echo "Usage: php pusher-workflow.php <resource_type> [facility_name]\n";
        echo "Example: php pusher-workflow.php Patient RAM\n";
        echo "\nSupported resource types: ";
        $templates = glob(__DIR__ . '/template/*.json');
        foreach ($templates as $template) {
            $basename = basename($template, '.json');
            echo $basename . " ";
        }
        echo "\n";
        exit(1);
    }
    
    $resourceType = $argv[1];
    $facilityName = $argv[2] ?? null;
    
    try {
        $pusher = new SATUSEHATPusher($facilityName);
        
        echo "Sending {$resourceType} resource...\n";
        $result = $pusher->sendResourceFromTemplate($resourceType);
        
        echo "HTTP Status: " . $result['http_code'] . "\n";
        echo "Response: " . json_encode($result['response'], JSON_PRETTY_PRINT) . "\n";
        
        if ($result['http_code'] >= 200 && $result['http_code'] < 300) {
            echo "✓ Successfully sent {$resourceType} resource!\n";
        } else {
            echo "✗ Failed to send {$resourceType} resource.\n";
        }
    } catch (Exception $e) {
        echo "Error: " . $e->getMessage() . "\n";
        exit(1);
    }
}

// Simple logging class
class Logger {
    private $logFile;

    public function __construct($logFile = null) {
        $this->logFile = $logFile ?: __DIR__ . '/logs/satusehat_pusher.log';

        // Create logs directory if it doesn't exist
        $logDir = dirname($this->logFile);
        if (!file_exists($logDir)) {
            mkdir($logDir, 0755, true);
        }
    }

    public function log($message) {
        $timestamp = date('Y-m-d H:i:s');
        $logEntry = "[{$timestamp}] {$message}" . PHP_EOL;

        // Output to console if running from CLI
        if (php_sapi_name() === 'cli') {
            echo $logEntry;
        }

        // Write to log file
        file_put_contents($this->logFile, $logEntry, FILE_APPEND | LOCK_EX);
    }
}

// Run command line processor if script is run directly
if (basename(__FILE__) === basename($_SERVER['SCRIPT_NAME'])) {
    processCommandLine();
}
?>