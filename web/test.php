<?php
// 1. Define the absolute path to your Python script
// Wrapping it tightly or handling spaces carefully is vital for Windows paths
$pythonScript = 'C:\Users\User\Downloads\UTHM\university programme\face detection\face register.py';

// 2. Define your Python executable path. 
// If 'python' is not in your system environment PATH, change this to the absolute path 
// like: 'C:\Users\User\AppData\Local\Programs\Python\Python310\python.exe'
$pythonExec = 'python';

// 3. Construct the command
// escapeshellarg() wraps the path in quotes, automatically handling the spaces in "university programme"
$command = $pythonExec . " " . escapeshellarg($pythonScript) . " 2>&1";

// 4. Run the command and capture the output
$output = shell_exec($command);

// 5. Display the result in a clean readable format
echo "<h1>InsightFace Execution Result</h1>";
echo "<hr>";

if ($output === null) {
    echo "<p style='color: red;'><strong>Error:</strong> Failed to execute the command. Check your PHP server privileges or Python path.</p>";
} else {
    echo "<h3>Console Output:</h3>";
    echo "<pre style='background-color: #f4f4f4; padding: 15px; border: 1px solid #ccc; font-family: monospace;'>";
    echo htmlspecialchars($output);
    echo "</pre>";
}
?>