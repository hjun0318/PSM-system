<?php
ignore_user_abort(false);
@ini_set('output_buffering', 'off');
@ini_set('zlib.output_compression', false);
@ini_set('implicit_flush', true);
@ob_implicit_flush(true);
while (ob_get_level() > 0) { @ob_end_clean(); }
session_write_close();

$cam_id = isset($_GET['cam']) ? intval($_GET['cam']) : 0;
$stream_type = isset($_GET['type']) ? strtolower(trim($_GET['type'])) : 'ai';
$mode = isset($_GET['mode']) ? strtolower(trim($_GET['mode'])) : 'mjpeg';

// Single-frame JPEG snapshot mode: eliminates Cloudflare Tunnel MJPEG buffering lag
// and immediately frees Apache/PHP workers after each frame (~5-15ms).
if ($mode === 'snapshot') {
    if ($stream_type === 'hardware') {
        $snap_url = "http://central_ai_engine:5005/hardware_snapshot/" . $cam_id;
    } else {
        $snap_url = "http://central_ai_engine:5005/snapshot/" . $cam_id;
    }
    $ch = curl_init($snap_url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
    curl_setopt($ch, CURLOPT_TIMEOUT, 3);
    $img = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($img !== false && $http_code === 200 && strlen($img) > 0) {
        header("Content-Type: image/jpeg");
        header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
        header("Pragma: no-cache");
        header("Content-Length: " . strlen($img));
        echo $img;
    } else {
        http_response_code(503);
    }
    exit();
}

if ($stream_type === 'preview') {
    $url = "http://camera_preview:5002/preview/" . $cam_id;
} elseif ($stream_type === 'hardware') {
    $url = "http://central_ai_engine:5005/hardware_preview/" . $cam_id;
} else {
    $pythonPort = '5005';
    $url = "http://central_ai_engine:" . $pythonPort . "/video_feed/" . $cam_id;
}

header("Content-Type: multipart/x-mixed-replace; boundary=frame");
header("Cache-Control: no-cache, no-store, must-revalidate");
header("X-Accel-Buffering: no");

$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $url);
curl_setopt($ch, CURLOPT_HEADER, false);
curl_setopt($ch, CURLOPT_TIMEOUT, 0); 
curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5); 
// Use 64KB buffer instead of 128 bytes so each JPEG frame flushes in 1 chunk instead of ~280 tiny syscalls
curl_setopt($ch, CURLOPT_BUFFERSIZE, 65536);
curl_setopt($ch, CURLOPT_TCP_NODELAY, true);

curl_setopt($ch, CURLOPT_WRITEFUNCTION, function($curl, $data) {
    echo $data;
    @ob_flush();
    @flush();
    
    // Aggressively check if the connection to the browser has broken
    if (connection_aborted() || connection_status() != CONNECTION_NORMAL) {
        return 0; // Kills the cURL download instantly
    }
    
    return strlen($data);
});

curl_exec($ch);
curl_close($ch);
exit();
?>