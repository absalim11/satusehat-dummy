<?php
/**
 * Manual runner for SATUSEHAT Dummy Data Pusher
 * Allows user to select which template to send
 */

require_once 'pusher-workflow.php';

function getAvailableTemplates() {
    $templateDir = __DIR__ . '/template/';
    $templates = [];

    if (is_dir($templateDir)) {
        $files = scandir($templateDir);
        foreach ($files as $file) {
            if (pathinfo($file, PATHINFO_EXTENSION) === 'json') {
                $templateName = pathinfo($file, PATHINFO_FILENAME);
                $templates[] = $templateName;
            }
        }
    }

    return $templates;
}

function displayMenu($templates) {
    echo "\nSATUSEHAT Manual Runner\n";
    echo "========================\n\n";

    echo "Available templates:\n";
    foreach ($templates as $index => $template) {
        echo ($index + 1) . ". $template\n";
    }
    echo (count($templates) + 1) . ". Send all templates\n";
    echo (count($templates) + 2) . ". Exit\n\n";

    echo "Select an option (1-" . (count($templates) + 2) . "): ";
}

function getFacility() {
    echo "Enter facility name (default: RAM): ";
    $facility = trim(fgets(STDIN));
    return !empty($facility) ? $facility : 'RAM';
}

function sendSingleResource($pusher, $resourceType) {
    echo "\nSending $resourceType resource...\n";
    $result = $pusher->sendResourceFromTemplate($resourceType);
    echo "   HTTP Status: " . $result['http_code'] . "\n";
    if ($result['http_code'] >= 200 && $result['http_code'] < 300) {
        echo "   ✓ $resourceType sent successfully in {$result['attempts']} attempt(s)\n";
    } else {
        echo "   ✗ Failed to send $resourceType\n";
        echo "   Response: " . json_encode($result['response']) . "\n";
    }
    return $result;
}

function sendAllResources($pusher, $templates) {
    echo "\nSending all resources...\n\n";

    $successCount = 0;
    $totalCount = count($templates);

    foreach ($templates as $template) {
        $result = sendSingleResource($pusher, $template);
        if ($result['http_code'] >= 200 && $result['http_code'] < 300) {
            $successCount++;
        }
        // Add a small delay between requests
        sleep(1);
        echo "\n";
    }

    echo "\nSummary: $successCount/$totalCount resources sent successfully.\n";
}

try {
    $templates = getAvailableTemplates();

    if (empty($templates)) {
        echo "No templates found in the template directory.\n";
        exit(1);
    }

    $facility = getFacility();

    // Check if facility exists in config
    $tempPusher = new SATUSEHATPusher($facility);
    echo "Using facility: $facility\n\n";

    while (true) {
        displayMenu($templates);
        $choice = trim(fgets(STDIN));

        if (!is_numeric($choice)) {
            echo "Invalid choice. Please enter a number.\n\n";
            continue;
        }

        $choice = (int)$choice;

        if ($choice >= 1 && $choice <= count($templates)) {
            // Send specific template
            $resourceType = $templates[$choice - 1];
            $pusher = new SATUSEHATPusher($facility);
            sendSingleResource($pusher, $resourceType);
            echo "\nPress Enter to continue...";
            fgets(STDIN);
        }
        elseif ($choice == count($templates) + 1) {
            // Send all templates
            $pusher = new SATUSEHATPusher($facility);
            sendAllResources($pusher, $templates);
            echo "\nPress Enter to continue...";
            fgets(STDIN);
        }
        elseif ($choice == count($templates) + 2) {
            // Exit
            echo "Exiting manual runner.\n";
            break;
        }
        else {
            echo "Invalid choice. Please select a number between 1 and " . (count($templates) + 2) . ".\n\n";
        }
    }

} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}