<?php
/**
 * SATUSEHAT Cron Job Runner
 *
 * This script is intended to be run by a cron job. It manages a persistent state
 * to progressively advance the date for data submission, ensuring that each run
 * processes a new time period.
 *
 * Logic:
 * 1. Reads a state file (`cron-state.json`) to get the last successfully processed date for each facility.
 * 2. If a facility has no state, it uses the initial `DateCreated` from `Config.json`.
 * 3. Calculates the next target date by adding a fixed interval (`+14 days`) to the last known date.
 * 4. Instantiates `SATUSEHATPusher` with this new target date.
 * 5. Executes the push for all relevant resources.
 * 6. If ALL pushes for a facility are successful, it updates the state file with the new target date for that facility.
 */

require_once __DIR__ . '/pusher-workflow.php';

// --- Configuration ---
$stateFile = __DIR__ . '/cron-state.json';
$dateInterval = '+14 days'; // The interval to advance the date for the next run.
// --- End Configuration ---

echo "=============================================\n";
echo "CRON RUNNER STARTED: " . date('c') . "\n";
echo "=============================================\n";

// Load main config to get facility list and initial dates
$mainConfigPath = __DIR__ . '/Config.json';
if (!file_exists($mainConfigPath)) {
    die("FATAL: Config.json not found.\n");
}
$mainConfig = json_decode(file_get_contents($mainConfigPath), true);
if (json_last_error() !== JSON_ERROR_NONE) {
    die("FATAL: Invalid JSON in Config.json.\n");
}

// Load state file, or initialize if it doesn't exist
$stateData = [];
if (file_exists($stateFile)) {
    $stateData = json_decode(file_get_contents($stateFile), true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        echo "WARNING: cron-state.json is corrupted. Starting from initial config dates.\n";
        $stateData = [];
    }
}

$facilities = array_keys($mainConfig);
// Filter out non-facility keys like 'satusehat_config'
$facilities = array_filter($facilities, function($key) {
    return is_array($GLOBALS['mainConfig'][$key]) && isset($GLOBALS['mainConfig'][$key]['ClientId']);
});

$newStateData = $stateData; // Copy current state to update progressively

// Loop through each facility defined in the main config
foreach ($facilities as $facility) {
    echo "\n--- Processing Facility: {$facility} ---\n";

    // 1. Determine the baseline date
    $baselineDateStr = $stateData[$facility] ?? $mainConfig[$facility]['DateCreated'] ?? null;
    if (!$baselineDateStr) {
        echo "SKIPPED: No `DateCreated` found in config or state for facility {$facility}.\n";
        continue;
    }

    // 2. Calculate the new target date
    try {
        $baselineDate = new DateTime($baselineDateStr);
        $targetDate = clone $baselineDate;
        $targetDate->modify($dateInterval);
        $targetDateStr = $targetDate->format('c'); // ISO 8601 format
    } catch (Exception $e) {
        echo "SKIPPED: Invalid date format for facility {$facility}. Error: " . $e->getMessage() . "\n";
        continue;
    }

    echo "Baseline date: {$baselineDateStr}\n";
    echo "Target date for this run: {$targetDateStr}\n";

    // 3. Get list of resources to send from the template directory
    $templates = glob(__DIR__ . '/template/*.json');
    $resourcesToSend = array_map(function($path) {
        return basename($path, '.json');
    }, $templates);

    if (empty($resourcesToSend)) {
        echo "SKIPPED: No resource templates found in /template directory.\n";
        continue;
    }
    
    echo "Resources to send: " . implode(', ', $resourcesToSend) . "\n";

    // 4. Instantiate pusher and execute sends
    $allFacilityPushesSuccessful = true;
    foreach ($resourcesToSend as $resourceType) {
        try {
            // Instantiate the pusher WITH the new target date
            $pusher = new SATUSEHATPusher($facility, $targetDateStr);
            
            echo "Sending {$resourceType}...\n";
            $result = $pusher->sendResourceFromTemplate($resourceType);
            
            // Check for success (200 OK or 201 Created)
            if (!isset($result['http_code']) || ($result['http_code'] < 200 || $result['http_code'] >= 300)) {
                echo "✗ FAILED to send {$resourceType}. HTTP Code: " . ($result['http_code'] ?? 'N/A') . "\n";
                echo "   Response: " . ($result['raw_response'] ?? 'No response') . "\n";
                $allFacilityPushesSuccessful = false;
                break; // Stop processing this facility on first failure
            }

            echo "✓ Successfully sent {$resourceType} (HTTP {$result['http_code']})\n";

            // Handle the automatic PATCH for EpisodeOfCare
            if(isset($result['patch_result'])) {
                 if (!isset($result['patch_result']['http_code']) || $result['patch_result']['http_code'] !== 200) {
                     echo "✗ FAILED to PATCH EpisodeOfCare. HTTP Code: " . ($result['patch_result']['http_code'] ?? 'N/A') . "\n";
                     $allFacilityPushesSuccessful = false;
                     break;
                 }
                 echo "✓ Successfully PATCHed EpisodeOfCare.\n";
            }

        } catch (Exception $e) {
            echo "✗ FAILED to send {$resourceType} with exception: " . $e->getMessage() . "\n";
            $allFacilityPushesSuccessful = false;
            break; // Stop processing this facility
        }
    }

    // 5. Update state data if all pushes for this facility were successful
    if ($allFacilityPushesSuccessful) {
        $newStateData[$facility] = $targetDateStr;
        echo "SUCCESS: All resources for {$facility} processed successfully. State updated to {$targetDateStr}.\n";
    } else {
        echo "FAILURE: Not all resources for {$facility} were processed. State will not be updated for this facility.\n";
    }
}

// 6. Write the updated state back to the file
file_put_contents($stateFile, json_encode($newStateData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

echo "\n=============================================\n";
echo "CRON RUNNER FINISHED: " . date('c') . "\n";
echo "=============================================\n";

?>
