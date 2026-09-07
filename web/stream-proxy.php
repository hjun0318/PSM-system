<?php
// 1. Forcefully disable ALL PHP buffering
@ini_set('output_buffering', 'off');
@ini_set('zlib.output_compression', false);
@ini_set('implicit_flush', true);
@ob_implicit_flush(true);
while (ob_get_level() > 0) { @ob_end_clean(); }
session_write_close();

$pythonPort = getenv('FLASK_PORT') ?: '5001';

$cam_id = isset($_GET['cam']) ? intval($_GET['cam']) : 0;
$url = "http://python:" . $pythonPort . "/video_feed/" . $cam_id;

// 2. Disable Nginx/Apache buffering with special headers
header("Content-Type: multipart/x-mixed-replace; boundary=frame");
header("Cache-Control: no-cache, no-store, must-revalidate");
header("X-Accel-Buffering: no"); // CRITICAL for Nginx

$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $url);
curl_setopt($ch, CURLOPT_HEADER, false);
curl_setopt($ch, CURLOPT_TIMEOUT, 0); 
curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5); 
curl_setopt($ch, CURLOPT_BUFFERSIZE, 128);

// 3. Immediately flush bytes directly to the browser
curl_setopt($ch, CURLOPT_WRITEFUNCTION, function($curl, $data) {
    echo $data;
    @flush();
    return strlen($data);
});

curl_exec($ch);
curl_close($ch);
?>