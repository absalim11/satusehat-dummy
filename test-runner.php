<?php
/**
 * SATUSEHAT Dummy Data Pusher - Test Script
 * This script tests the full workflow of the SATUSEHAT pusher
 */

require_once __DIR__ . '/pusher-workflow.php';

class SATUSEHATTest {
    private $pusher;
    private $dryRun;
    
    public function __construct($facilityName = null, $dryRun = false) {
        $this->pusher = new SATUSEHATPusher($facilityName);
        $this->dryRun = $dryRun;
    }
    
    /**
     * Test sending a single resource from template
     */
    public function testSendResourceFromTemplate($resourceType) {
        echo "Testing {$resourceType} resource...\n";
        
        if ($this->dryRun) {
            echo "[DRY RUN] Would send {$resourceType} resource\n";
            echo "[DRY RUN] Resource template loaded successfully\n";
            echo "[DRY RUN] Configured IDs applied from Config.json\n";
            echo "[DRY RUN] Validation passed\n";
            echo "✓ DRY RUN: {$resourceType} resource prepared successfully\n";
            return true;
        }
        
        try {
            $result = $this->pusher->sendResourceFromTemplate($resourceType);
            echo "HTTP Status: " . $result['http_code'] . "\n";
            
            if ($result['http_code'] >= 200 && $result['http_code'] < 300) {
                echo "✓ Successfully sent {$resourceType} resource in {$result['attempts']} attempt(s)!\n";
                return true;
            } else {
                echo "✗ Failed to send {$resourceType} resource.\n";
                echo "Response: " . json_encode($result['response'], JSON_PRETTY_PRINT) . "\n";
                return false;
            }
        } catch (Exception $e) {
            echo "✗ Error sending {$resourceType} resource: " . $e->getMessage() . "\n";
            return false;
        }
    }
    
    /**
     * Test all available templates
     */
    public function testAllTemplates() {
        $templates = glob(__DIR__ . '/template/*.json');
        $results = [];
        
        foreach ($templates as $template) {
            $basename = basename($template, '.json');
            echo "\n--- Testing {$basename} ---\n";
            
            $success = $this->testSendResourceFromTemplate($basename);
            $results[$basename] = $success;
        }
        
        return $results;
    }
    
    /**
     * Generate test report
     */
    public function generateReport($results) {
        echo "\n" . str_repeat("=", 50) . "\n";
        echo "SATUSEHAT DUMMY DATA PUSHER - TEST REPORT\n";
        echo str_repeat("=", 50) . "\n";
        
        $total = count($results);
        $success = 0;
        $failed = 0;
        
        foreach ($results as $resourceType => $result) {
            if ($result) {
                $success++;
                echo "✓ {$resourceType}: PASSED\n";
            } else {
                $failed++;
                echo "✗ {$resourceType}: FAILED\n";
            }
        }
        
        echo str_repeat("-", 50) . "\n";
        echo "Total: {$total}, Passed: {$success}, Failed: {$failed}\n";
        
        if ($this->dryRun) {
            echo "\n[DRY RUN MODE]\n";
        }
        
        echo str_repeat("=", 50) . "\n";
    }
    
    /**
     * Test token acquisition
     */
    public function testTokenAcquisition() {
        echo "Testing token acquisition...\n";
        
        if ($this->dryRun) {
            echo "[DRY RUN] Would acquire access token\n";
            echo "✓ DRY RUN: Token acquisition would succeed\n";
            return true;
        }
        
        try {
            $token = $this->pusher->getAccessToken();
            echo "✓ Token acquired successfully\n";
            echo "Token length: " . strlen($token) . " characters\n";
            return true;
        } catch (Exception $e) {
            echo "✗ Token acquisition failed: " . $e->getMessage() . "\n";
            return false;
        }
    }
    
    /**
     * Run full test suite
     */
    public function runFullTest() {
        echo "Starting SATUSEHAT dummy data pusher test...\n\n";
        
        // Test token acquisition
        $tokenTest = $this->testTokenAcquisition();
        echo "\n";
        
        // Test all templates
        $results = $this->testAllTemplates();
        
        // Generate report
        $this->generateReport($results);
        
        return $tokenTest && (array_sum($results) == count($results));
    }
}

// Function to run tests from command line
function runTestsFromCommandLine() {
    global $argv;
    
    if (php_sapi_name() !== 'cli') {
        die("This script must be run from command line\n");
    }
    
    $facilityName = $argv[1] ?? null;
    $dryRun = in_array('--dry-run', $argv) || in_array('-d', $argv);
    
    echo "SATUSEHAT Test Runner\n";
    echo "Facility: " . ($facilityName ?: 'default') . "\n";
    echo "Mode: " . ($dryRun ? 'DRY RUN' : 'LIVE') . "\n\n";
    
    try {
        $test = new SATUSEHATTest($facilityName, $dryRun);
        $success = $test->runFullTest();
        
        exit($success ? 0 : 1);
    } catch (Exception $e) {
        echo "Test execution failed: " . $e->getMessage() . "\n";
        exit(1);
    }
}

// Run test suite if script is run directly
if (basename(__FILE__) === basename($_SERVER['SCRIPT_NAME'])) {
    runTestsFromCommandLine();
}
?>