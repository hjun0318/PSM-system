<?php
// 1. Setup response headers for JSON and allow development access
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST");

// 2. Ensure it's a POST request
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode([
        "status" => "error",
        "message" => "Invalid request method. Only POST is allowed."
    ]);
    exit;
}

$target_directory = '/app/shared/temp/';

if (!is_dir($target_directory)) {
    if (mkdir($target_directory, 0755, true)) {
        echo "Directory created successfuly at: " . $target_directory;
    } else {
        echo 'Failed to create directory.';
    }
} else {
    echo "Directory already exists";
}

// 3. Define your target upload directory
$uploadDir = '/app/shared/temp/';

// Automatically create the folder if it does not exist yet
if (!is_dir($uploadDir)) {
    if (!mkdir($uploadDir, 0755, true)) {
        echo json_encode([
            "status" => "error",
            "message" => "Failed to create upload directory. Check server permissions."
        ]);
        exit;
    }
}

// 4. Verify if 'pictures' key exists in the $_FILES array without issues
if (isset($_FILES['pictures']) && $_FILES['pictures']['error'] === UPLOAD_ERR_OK) {
    
    $fileTmpPath = $_FILES['pictures']['tmp_name'];
    $originalName = $_FILES['pictures']['name']; // e.g., "face_0.jpg"
    
    // Extract file extension cleanly
    $fileExtension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    
    // Formulate a uniquely secure filename to avoid files overwriting each other
    // e.g., upload_1716200000_a3f9b2c4.jpg
    $uniqueId = bin2hex(random_bytes(4)); 
    $newFileName = 'upload_' . time() . '_' . $uniqueId . '.' . $fileExtension;
    
    $destinationPath = $uploadDir . $newFileName;

    // 5. Move the temporary binary file to your permanent uploads folder
    if (move_uploaded_file($fileTmpPath, $destinationPath)) {
        echo json_encode([
            "status" => "success",
            "message" => "Image uploaded and saved successfully!",
            "original_name" => $originalName,
            "saved_as" => $newFileName,
            "file_path" => $destinationPath
        ]);
    } else {
        echo json_encode([
            "status" => "error",
            "message" => "Failed to move the file from temporary directory."
        ]);
    }

} else {
    // Provide explicit error tracking if the file didn't upload correctly
    $errorCode = isset($_FILES['pictures']) ? $_FILES['pictures']['error'] : 'No file sent';
    echo json_encode([
        "status" => "error",
        "message" => "File processing failed or file not found.",
        "error_code" => $errorCode
    ]);
}
?>