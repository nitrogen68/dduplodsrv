<?php
// dduplodSrvr.php ddupload 
// =================================================================
// KONFIGURASI MADLINEPROTO VIA ENVIRONMENT VARIABLE
// =================================================================
putenv('MADELINE_IPC_MODE=slow');

// =================================================================
// KONFIGURASI ERROR & LOGGING
// =================================================================
ini_set('memory_limit', '1024M');
set_time_limit(0);
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__.'/error_debug.log');

// =================================================================
// LOGIKA TRACKING ONLINE USER (WEBSITE & BOT)
// =================================================================
session_save_path(sys_get_temp_dir());

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$timeout_seconds = 300; 
$current_time = time();

// --- A. TRACKING WEBSITE (BERDASARKAN IP) ---
$web_online_file = __DIR__ . '/online_web.json';
$web_users = file_exists($web_online_file) ? json_decode(file_get_contents($web_online_file), true) : [];
if (!is_array($web_users)) $web_users = [];

$user_ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? 'unknown';

if ($user_ip !== 'unknown' && !isset($_GET['worker_job']) && !isset($_GET['progress_id'])) {
    $web_users[$user_ip] = $current_time;
}

foreach ($web_users as $ip => $time) {
    if ($current_time - $time > $timeout_seconds) {
        unset($web_users[$ip]);
    }
}
file_put_contents($web_online_file, json_encode($web_users), LOCK_EX);
$web_online_count = count($web_users);


// --- B. TRACKING BOT (BERDASARKAN TRIGGER /START) ---
$bot_online_file = __DIR__ . '/online_bot.json';

if (isset($_GET['bot_user_id'])) {
    $uid = preg_replace('/[^0-9]/', '', $_GET['bot_user_id']);
    $bot_users = file_exists($bot_online_file) ? json_decode(file_get_contents($bot_online_file), true) : [];
    if (!is_array($bot_users)) $bot_users = [];
    
    $bot_users[$uid] = $current_time;
    file_put_contents($bot_online_file, json_encode($bot_users), LOCK_EX);
    exit(json_encode(['status' => 'logged_online']));
}

$bot_users = file_exists($bot_online_file) ? json_decode(file_get_contents($bot_online_file), true) : [];
if (!is_array($bot_users)) $bot_users = [];

foreach ($bot_users as $uid => $time) {
    if ($current_time - $time > $timeout_seconds) {
        unset($bot_users[$uid]);
    }
}
file_put_contents($bot_online_file, json_encode($bot_users), LOCK_EX);
$bot_online_count = count($bot_users);

// 🔥 FIX: BEBASKAN SESSION AGAR TIDAK BLOCKING AJAX & FALLBACK PLAY_RAW
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}


// =================================================================
// FUNGSI HELPER GLOBAL
// =================================================================

function generate_safe_id($length = 10) {
    return substr(str_shuffle("0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ"), 0, $length);
}

function resolve_hls_url($base, $rel) {
    $rel = trim($rel);
    if (empty($rel)) return '';
    if (preg_match('/^https?:\/\//i', $rel)) return rtrim($rel, '?&');
    
    $parsed_base = parse_url($base);
    if (!$parsed_base) return $rel; 
    
    $scheme = $parsed_base['scheme'] ?? 'https';
    $host = $parsed_base['host'] ?? '';
    $port = isset($parsed_base['port']) ? ':' . $parsed_base['port'] : '';
    $base_path = $parsed_base['path'] ?? '/';
    
    if (strpos($rel, '/') === 0) {
        $url = "{$scheme}://{$host}{$port}{$rel}";
    } else {
        $dir = rtrim(dirname($base_path), '/');
        $url = "{$scheme}://{$host}{$port}{$dir}/{$rel}";    
    }
    
    if (strpos($rel, '?') === false && !empty($parsed_base['query'])) {
        $url .= '?' . $parsed_base['query'];
    }
    
    $url = preg_replace('/([?&])jstoken=[^&]+(&|$)/', '$1', $url);
    return rtrim($url, '?&');
}

function formatBytes($bytes, $precision = 2) {
    if (empty($bytes) || !is_numeric($bytes)) return '0B'; 
    
    $units = array('B', 'KB', 'MB', 'GB', 'TB');
    $bytes = max(0, floatval($bytes));
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= pow(1024, $pow);
    
    return round($bytes, $precision) . $units[$pow]; 
}


function calculateSpeed($bytesTransferred, $startTime, $currentTime = null) {
    $currentTime = $currentTime ?? microtime(true);
    $elapsed = max($currentTime - $startTime, 0.01);
    $speed = $bytesTransferred / $elapsed;
    return formatBytes($speed) . '/s';
}

function cleanup_temp_files($server_upload_dir, $short_id = null, $force_all = false) {
    if (!is_dir($server_upload_dir)) return;
    
    $patterns = ['queue_*.json', '*-info.txt', '*.tmp', '*.part', 'error_*.txt', 'dim_*.txt', 'dur_*.txt'];
    foreach ($patterns as $pattern) {
        $files = glob($server_upload_dir . '/' . $pattern);
        foreach ($files as $file) {
            if (!is_file($file)) continue;
            if (!$force_all && $short_id && strpos(basename($file), $short_id) === false) continue; 
            @unlink($file);        
        }
    }    
    
        $all_temp = glob($server_upload_dir . '/*.{mp4,ts,mkv,webm,json,txt,zip,tar,rar,gz,7z,pdf,jpg}', GLOB_BRACE);

 foreach ($all_temp as $file) {
        if (!is_file($file)) continue;
        $fname = basename($file);
        if (in_array($fname, ['bot_file_map.json', 'result.json'])) continue;
        if (filemtime($file) < (time() - 3600)) @unlink($file);
    }
}

function sanitize_curl_url($url) {
    if (empty($url)) return null;
    $url = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', trim($url));
    if (!preg_match('/^https?:\/\/[^\s]+$/i', $url)) return null;
    $parsed = parse_url($url);
    if (!$parsed || !isset($parsed['scheme'], $parsed['host'])) return null;
    
    if (isset($parsed['path'])) {
        $parsed['path'] = preg_replace_callback(
            '/[^\/\w\-\.\~\:\@\!\$\&\'\(\)\*\+\,\;\=]/',
            fn($m) => rawurlencode($m[0]),
            $parsed['path']
        );
    }
    
    $result = $parsed['scheme'] . '://' . $parsed['host'];
    if (isset($parsed['port'])) $result .= ':' . $parsed['port'];
    if (isset($parsed['path'])) $result .= $parsed['path'];
    if (isset($parsed['query'])) $result .= '?' . $parsed['query'];
    if (isset($parsed['fragment'])) $result .= '#' . $parsed['fragment'];
    
    return $result;
}

// =================================================================
// FUNGSI MTPROTO UPLOAD
// =================================================================
function push_to_telegram_via_mtproto($filepath, $caption, $progress_callback = null, $local_thumb = null, $real_filename = null, $job_id = null) {
    $phar_file = __DIR__ . '/madeline81.phar';
    $config_file = __DIR__ . '/config.php';
    
    if (!file_exists($phar_file) || !file_exists($config_file)) {
        return ['status' => false, 'error' => "Core Madeline atau Config tidak ditemukan."];
    }

    $short_id = pathinfo($filepath, PATHINFO_FILENAME);
    if (preg_match('/^([a-zA-Z0-9]{10,})_/', basename($filepath), $m)) {
        $short_id = $m[1];
    }

    $upload_dir = dirname($filepath);

    $width = 1280; 
    $height = 720;
    $duration = 0;

    $target_id = $job_id ?: $short_id;

    $dim_file = $upload_dir . "/dim_" . $target_id . ".txt";
    if (file_exists($dim_file)) {
        $dim_raw = file_get_contents($dim_file);
        $parts = explode('|', $dim_raw);
        if (count($parts) >= 2) { $width = (int)$parts[0]; $height = (int)$parts[1]; }
        if (count($parts) >= 3) { $duration = (int)$parts[2]; }
        @unlink($dim_file);
    }

    $dur_file = $upload_dir . "/dur_" . $target_id . ".txt";
    if (file_exists($dur_file)) {
        $d = (int)file_get_contents($dur_file);
        if ($d > 0) $duration = $d;
        @unlink($dur_file);
    }

    $formatted_duration = "";
    if ($duration > 0) {
        $mins = floor($duration / 60);
        $secs = $duration % 60;
        if ($mins >= 60) {
            $hrs = floor($mins / 60);
            $mins = $mins % 60;
            $formatted_duration = sprintf("%d:%02d:%02d", $hrs, $mins, $secs);
        } else {
            $formatted_duration = sprintf("%d:%02d", $mins, $secs);
        }
    }

    $apiId = $apiHash = $botToken = $adminChatId = '';
    require $config_file; 
    $adminChatId = $adminChatId ?? "5245932891";
    require_once $phar_file;

    try {
        $settings = new \danog\MadelineProto\Settings;
        $settings->getAppInfo()->setApiId((int)$apiId);
        $settings->getAppInfo()->setApiHash($apiHash);
        $settings->getLogger()->setType(\danog\MadelineProto\Logger::FILE_LOGGER);
        $settings->getLogger()->setLevel(0); 
        $session_path = __DIR__ . '/session_uploader.madeline';
        
        $MadelineProto = new \danog\MadelineProto\API($session_path, $settings);
        $MadelineProto->botLogin($botToken);

        $me = $MadelineProto->getSelf();
        $uploader_identity = isset($me['username']) ? "@" . $me['username'] : "Session ID: " . $me['id'];
        $file_size_bytes = filesize($filepath);
        $file_size = formatBytes($file_size_bytes);
        date_default_timezone_set('Asia/Jakarta'); 
        $upload_date = date('Y-m-d H:i');
        
        $filename_display = $real_filename ? htmlspecialchars($real_filename) : htmlspecialchars(basename($filepath));
        $bot_username_clean = "GetVid0_bot";
        
        $text_message = "📥 <b>Your files:</b>\n\n"
                      . "📁 <b>File:</b> <code>{$filename_display}</code>\n"
                      . "💾 <b>Size:</b> {$file_size}\n"
                      . ($duration > 0 ? "⏳ <b>Duration:</b> <code>{$formatted_duration}</code>\n" : "")
                      . "📅 <b>Date:</b> {$upload_date}\n"
                      . "👤 <b>Upload by:</b> {$uploader_identity}\n"
                      . "🔗 <b>Link share:</b> t.me/{$bot_username_clean}?start={$short_id}";

        $tg_upload_start = microtime(true);
        $tg_progress_callback = function($p) use ($progress_callback, &$tg_upload_start, $file_size_bytes) {
            $now = microtime(true);
            $sent = ($p / 100) * $file_size_bytes;
            $speed = calculateSpeed($sent, $tg_upload_start, $now);
            
            if ($progress_callback) {
                $progress_callback('uploading', round($p), formatBytes($sent), formatBytes($file_size_bytes), [
                    'phase' => 'telegram_upload',
                    'speed' => $speed
                ]);
            }
        };

        $uploaded_file = $MadelineProto->upload($filepath, basename($filepath), $tg_progress_callback);

        $uploaded_thumb = null;
        if ($local_thumb && file_exists($local_thumb)) {
            $uploaded_thumb = $MadelineProto->upload($local_thumb);
        }

               $ext = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));        
        $mime_map = [
            'mp4' => 'video/mp4', 
            'mkv' => 'video/x-matroska', 
            'webm' => 'video/webm', 
            'ts' => 'video/mp4',
            'mov' => 'video/quicktime',
            'zip' => 'application/zip',
            'tar' => 'application/x-tar',
            'gz'  => 'application/gzip',
            'rar' => 'application/vnd.rar',
            '7z'  => 'application/x-7z-compressed',
            'pdf' => 'application/pdf'
        ];
        
        $actual_mime_type = $mime_map[$ext] ?? 'application/octet-stream';
        $is_video = in_array($ext, ['mp4', 'ts', 'mkv', 'webm', 'mov']);
        
        if ($ext === 'ts' && $real_filename) {
            $real_filename = preg_replace('/\.ts$/i', '.mp4', $real_filename);
        }

        // Atribut dasar (Nama file)
        $attributes = [
            [
                '_' => 'documentAttributeFilename', 
                'file_name' => $real_filename ?: basename($filepath)
            ]
        ];

        // Jika file adalah video, tambahkan atribut video
        if ($is_video) {
            $attributes[] = [
                '_' => 'documentAttributeVideo', 
                'supports_streaming' => true,
                'w' => (int)$width, 
                'h' => (int)$height,
                'duration' => (int)$duration 
            ];
        }

        $media_data = [
            '_' => 'inputMediaUploadedDocument', 
            'file' => $uploaded_file,
            'mime_type' => $actual_mime_type, 
            'attributes' => $attributes
        ];


        if ($uploaded_thumb) {
            $media_data['thumb'] = $uploaded_thumb;
        }

        $result = $MadelineProto->messages->sendMedia([
            'peer' => $adminChatId, 
            'media' => $media_data,
            'message' => $text_message, 
            'parse_mode' => 'HTML'
        ]);
        
        $message_id = null;
        if (isset($result['updates'])) {
            foreach ($result['updates'] as $upd) {
                if (isset($upd['message']['id'])) { $message_id = $upd['message']['id']; break; }
            }
        } elseif (isset($result['id'])) { $message_id = $result['id']; }
        
        if (file_exists($filepath)) @unlink($filepath);
        if ($local_thumb && file_exists($local_thumb)) @unlink($local_thumb);
        
        return ['status' => true, 'message_id' => $message_id, 'admin_chat' => $adminChatId, 'duration' => $duration];       
        
    } catch (\Throwable $e) {
        $error_msg = $e->getMessage();
        return ['status' => false, 'error' => $error_msg]; 
    }
}


// =================================================================
// INISIALISASI GLOBAL
// =================================================================
$upload_dir = 'temp_download';
$server_upload_dir = __DIR__ . '/' . $upload_dir;
$job_id = $_REQUEST['job_id'] ?? generate_safe_id(12);
$progress_file = $server_upload_dir . "/progress_{$job_id}.json";
$domain = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? "https" : "http") . "://" . ($_SERVER['HTTP_HOST'] ?? 'localhost');

if (!is_dir($server_upload_dir)) mkdir($server_upload_dir, 0777, true);


// =================================================================
// ENGINE WORKER (BACKGROUND JOB) - FULL SERVER SIDE
// =================================================================
function run_background_job($job_id, $server_upload_dir, $upload_dir, $domain) {
    $config_file = __DIR__ . '/config.php';
    $botUsername = "GetVid0_bot";
    if (file_exists($config_file)) include $config_file;

    $queue_file = $server_upload_dir . "/queue_" . $job_id . ".json";
    $progress_file = $server_upload_dir . "/progress_" . $job_id . ".json";
    if (!file_exists($queue_file)) exit;

    $current_short_id = null;
    
    $update_progress = function($status, $percent, $downloaded, $total, $extra = []) use ($progress_file, &$current_short_id) {
        $clean = fn($val) => (is_string($val) && strtolower($val) === 'undefined') ? '...' : $val;
        if (isset($extra['short_id'])) $current_short_id = $extra['short_id'];
        
        $data = [
            'status' => $status, 'percentage' => $percent,
            'downloaded' => $clean($downloaded), 'total' => $clean($total),
            'phase' => $extra['phase'] ?? 'unknown',
            'speed' => $extra['speed'] ?? '0 B/s',
            'timestamp' => time(), 'pid' => getmypid()
        ];
        if (isset($extra['result'])) {
            if (isset($extra['result']['size'])) $extra['result']['size'] = $clean($extra['result']['size']);
            $data['result'] = $extra['result'];
        }
        if ($current_short_id) $data['short_id'] = $current_short_id;
        
        file_put_contents($progress_file, json_encode($data), LOCK_EX);
    };

    $q_data = json_decode(file_get_contents($queue_file), true);
    @unlink($queue_file); 
    
    $original_url = str_replace("\0", "", $q_data['url']);
    $original_url = preg_replace('/([?&])jstoken=[^&]+(&|$)/', '$1', $original_url);
    $original_url = rtrim($original_url, '?&');

    $base_headers = [];    
    $curl_ua = 'Mozilla/5.0';
    
    $is_cloudata = stripos($original_url, 'cloudatacdn.com') !== false;
    $is_r66 = stripos($original_url, 'r66nv9ed.com') !== false;
    $is_xvideos = stripos($original_url, 'xvideos.com') !== false;
    $is_kes002m6dp2g = stripos($original_url, 'kes002m6dp2g.tnmr.org') !== false;
    $is_vid4me = (stripos($original_url, 'vid4me.com') !== false || stripos($original_url, 'slineedrive.mom') !== false);

    if ($is_cloudata) {
        $base_headers = [
            "Connection: keep-alive", "sec-ch-ua-platform: \"Android\"",
            "Accept-Encoding: identity;q=1, *;q=0", "sec-ch-ua: \"Google Chrome\";v=\"147\", \"Not.A/Brand\";v=\"8\", \"Chromium\";v=\"147\"",
            "DNT: 1", "sec-ch-ua-mobile: ?1", "Accept: */*", "Sec-Fetch-Site: cross-site", "Sec-Fetch-Mode: no-cors",
            "Sec-Fetch-Dest: video", "Sec-Fetch-Storage-Access: active", "Referer: https://playmogo.com/",
            "Accept-Language: id-ID,id;q=0.9,en-US;q=0.8,en;q=0.7", "Range: bytes=0-"
        ];
        $curl_ua = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/147.0.0.0 Mobile Safari/537.36';
    } elseif ($is_r66) {
        $base_headers = [
            "Connection: keep-alive", "sec-ch-ua-platform: \"Android\"",
            "sec-ch-ua: \"Google Chrome\";v=\"147\", \"Not.A/Brand\";v=\"8\", \"Chromium\";v=\"147\"",
            "DNT: 1", "sec-ch-ua-mobile: ?1", "Accept: */*", "Origin: https://bysedikamoum.com",
            "Sec-Fetch-Site: cross-site", "Sec-Fetch-Mode: cors", "Sec-Fetch-Dest: empty",
            "Referer: https://bysedikamoum.com/", "Accept-Language: id-ID,id;q=0.9,en-US;q=0.8,en;q=0.7"
        ];
        $curl_ua = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/147.0.0.0 Mobile Safari/537.36';
    } elseif ($is_vid4me) {
        $base_headers = [
            "Accept: */*", "Accept-Encoding: identity", "Cache-Control: no-cache, no-store, must-revalidate",
            "Origin: https://assets.vid4me.com", "Pragma: no-cache", "Range: bytes=0-",
            "Referer: $original_url", "Host: assets.vid4me.com", "Connection: Keep-Alive"
        ];
        $curl_ua = 'Mozilla/5.0 (Linux; Android 13; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/147.0.7727.112 Mobile Safari/537.36';
    } elseif ($is_kes002m6dp2g) {
        $base_headers = [
            "Connection: keep-alive", "sec-ch-ua-platform: \"Android\"",
            "sec-ch-ua: \"Google Chrome\";v=\"147\", \"Not.A/Brand\";v=\"8\", \"Chromium\";v=\"147\"",
            "DNT: 1", "sec-ch-ua-mobile: ?1", "Accept: */*", "Origin: https://vigey.de",
            "Sec-Fetch-Site: cross-site", "Sec-Fetch-Mode: cors", "Sec-Fetch-Dest: empty",
            "Referer: https://vigey.de/", "Accept-Language: id-ID,id;q=0.9,en-US;q=0.8,en;q=0.7"
        ];
        $curl_ua = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/147.0.0.0 Mobile Safari/537.36';
    } elseif ($is_xvideos) {
        $base_headers = [
            "Connection: keep-alive", "sec-ch-ua-platform: \"Android\"",
            "sec-ch-ua: \"Google Chrome\";v=\"147\", \"Not.A/Brand\";v=\"8\", \"Chromium\";v=\"147\"",
            "DNT: 1", "sec-ch-ua-mobile: ?1", "Accept: */*", "Origin: https://www.xvideos.com",
            "Sec-Fetch-Site: cross-site", "Sec-Fetch-Mode: cors", "Sec-Fetch-Dest: empty",
            "Referer: https://www.xvideos.com/", "Accept-Encoding: identity", "Accept-Language: id-ID,id;q=0.9,en-US;q=0.8,en;q=0.7"
        ];
        $curl_ua = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/147.0.0.0 Mobile Safari/537.36';
    }

    $filter_host_header = fn($headers) => array_values(array_filter($headers, fn($h) => stripos($h, 'Host:') !== 0));

    // ==========================================
    // PERSIAPAN NAMA FILE & ID (SMART SAFE MODE)
    // ==========================================
    $parsed_url = parse_url($original_url, PHP_URL_PATH);
    $raw_filename = $parsed_url ? basename($parsed_url) : '';
    $raw_filename = str_replace("\0", "", urldecode($raw_filename)); 
    
    $short_id = generate_safe_id();
    $is_hls = (stripos($original_url, '.m3u8') !== false || stripos($original_url, 'm3u8_stream') !== false);
     $valid_exts = ['mp4', 'ts', 'mkv', 'webm', 'mov', 'zip', 'tar', 'gz', 'rar', 'pdf', '7z'];

    
    if (strpos($original_url, 'temp_download') !== false && !empty($raw_filename) && preg_match('/\.(mp4|ts|mkv|webm)$/i', $raw_filename)) {
        $local_filename = $raw_filename; 
        $short_id = pathinfo($local_filename, PATHINFO_FILENAME);
        $real_filename = $local_filename; 
        
        $map_file = __DIR__ . '/bot_file_map.json';
        if (file_exists($map_file)) {
            $map = json_decode(file_get_contents($map_file), true);
            if (isset($map[$short_id]['real_filename'])) {
                $real_filename = $map[$short_id]['real_filename'];
            }
        }
    } else {
        $ext = $is_hls ? 'ts' : 'mp4';
        
        if (!$is_hls && preg_match('/\.([a-zA-Z0-9]{2,5})(?:[?&#]|$)/', $original_url, $m)) {
            $url_ext = strtolower($m[1]);
            if (in_array($url_ext, $valid_exts)) $ext = $url_ext;
        }

        $raw_ext = strtolower(pathinfo($raw_filename, PATHINFO_EXTENSION));

        if (empty($raw_filename) || stripos($raw_filename, '.php') !== false) {
            $real_filename = $short_id . '.' . $ext;
        } else {
            if (in_array($raw_ext, $valid_exts)) {
                $real_filename = $raw_filename;
            } elseif ($raw_ext === 'm3u8') {
                $real_filename = preg_replace('/\.m3u8?$/i', '.' . $ext, $raw_filename);
            } else {
                $real_filename = $raw_filename . '.' . $ext;
            }
        }
        $real_filename = preg_replace('/[\/\\:\*\?"<>\|]/', '_', $real_filename);
        $local_filename = $short_id . '.' . $ext;
    }

    $thumb_path = $server_upload_dir . "/thumb_" . $job_id . ".jpg";

    try {
        $update_progress('processing', 5, '0 B', 'Menganalisis URL...', ['phase' => 'init', 'speed' => '0 B/s', 'short_id' => $short_id]);

        $is_already_local = false;
        $filepath = null;
        
        if (strpos($original_url, 'temp_download') !== false) {
            $check_path = $server_upload_dir . "/" . $local_filename;
            if (file_exists($check_path) && is_file($check_path)) {
                $is_already_local = true;
                $filepath = $check_path;
                $update_progress('processing', 50, 'Selesai', 'File lokal ditemukan, skip download...', ['phase' => 'init', 'speed' => 'Skip', 'short_id' => $short_id]);
            }
        }

        if (!$is_already_local) {
            $filepath = $server_upload_dir . "/" . $local_filename;

            if ($is_hls) {
                // ========== DOWNLOAD HLS ==========
                $update_progress('processing', 10, '0 B', 'Fetching M3U8 playlist...', ['phase' => 'init', 'speed' => '0 B/s']);
                
                $headers_no_host = $filter_host_header($base_headers);
                $cookie_jar = tempnam(sys_get_temp_dir(), 'curl_cookie_');
                
                $ch = curl_init();
                curl_setopt_array($ch, [
                    CURLOPT_URL => $original_url, CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5,
                    CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false,
                    CURLOPT_USERAGENT => $curl_ua, CURLOPT_HTTPHEADER => $headers_no_host,
                    CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 15,
                    CURLOPT_ENCODING => '', CURLOPT_COOKIEJAR => $cookie_jar,
                    CURLOPT_COOKIEFILE => $cookie_jar,
                    CURLOPT_HEADERFUNCTION => function($curl, $header) use (&$response_headers) {
                        $len = strlen($header);
                        $header = explode(':', $header, 2);
                        if (count($header) < 2) return $len;
                        $response_headers[trim($header[0])] = trim($header[1]);
                        return $len;
                    }
                ]);
                
                $playlist = curl_exec($ch);
                $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curl_error = curl_error($ch);
                $effective_url = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
                curl_close($ch);
                
                if ($curl_error || $http_code >= 400) {
                    @unlink($cookie_jar);
                    throw new Exception("Gagal fetch playlist (HTTP $http_code): " . ($curl_error ?: "Access Denied"));
                }
                
                $playlist_trimmed = trim($playlist);
                if (empty($playlist_trimmed)) {
                    @unlink($cookie_jar);        
                    throw new Exception("Playlist kosong dari server.");
                }
                if (stripos($playlist_trimmed, '<!DOCTYPE') === 0 || stripos($playlist_trimmed, '<html') === 0) {
                    @unlink($cookie_jar);
                    throw new Exception("Server mengembalikan halaman error.");
                }
                if (strpos($playlist_trimmed, '#EXTM3U') !== 0) {
                    @unlink($cookie_jar);
                    throw new Exception("Response bukan format M3U8 valid.");
                }
                
                $base_url = $effective_url;
                
                if (strpos($playlist, '#EXT-X-STREAM-INF') !== false) {
                    $update_progress('processing', 15, '0 B', 'Parsing variant playlist...', ['phase' => 'init', 'speed' => '0 B/s']);
                    
                    $lines = explode("\n", $playlist);
                    $best_bw = -1; $best_res = -1; $selected_url = '';
                    
                    for ($i = 0; $i < count($lines); $i++) {
                        $line = trim($lines[$i]);
                        if (stripos($line, '#EXT-X-STREAM-INF') === 0) {
                            $bw = 0; $width = 0; $height = 0;
                            if (preg_match('/BANDWIDTH=(\d+)/', $line, $m)) $bw = (int)$m[1];
                            if (preg_match('/RESOLUTION=(\d+)x(\d+)/', $line, $m)) {
                                $width = (int)$m[1]; $height = (int)$m[2];
                            }
                            for ($j = $i + 1; $j < count($lines); $j++) {
                                $next = trim($lines[$j]);
                                if ($next && $next[0] !== '#' && !empty($next)) {
                                    $score = $bw * 1000 + $width * $height;
                                    if ($score > ($best_bw * 1000 + $best_res)) {
                                        $best_bw = $bw; $best_res = $width * $height;
                                        $selected_url = $next;
                                    }                        
                                    break;
                                }
                            }
                        }
                    }
                    
                    if ($selected_url) {
                        $selected_url = sanitize_curl_url(resolve_hls_url($base_url, $selected_url));
                        if ($selected_url) {
                            $ch = curl_init();
                            curl_setopt_array($ch, [
                                CURLOPT_URL => $selected_url, CURLOPT_RETURNTRANSFER => true,
                                CURLOPT_FOLLOWLOCATION => true, CURLOPT_SSL_VERIFYPEER => false,
                                CURLOPT_SSL_VERIFYHOST => false, CURLOPT_USERAGENT => $curl_ua,
                                CURLOPT_HTTPHEADER => $filter_host_header($base_headers),
                                CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEJAR => $cookie_jar,
                                CURLOPT_COOKIEFILE => $cookie_jar
                            ]);
                            $playlist = curl_exec($ch);
                            $base_url = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
                            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                            curl_close($ch);
                            
                            if (!$playlist || $http_code >= 400) {
                                @unlink($cookie_jar);
                                throw new Exception("Gagal fetch sub-playlist quality terpilih (HTTP $http_code)");
                            }
                        }
                    }
                }
                
                $lines = explode("\n", $playlist);
                $segments = [];
                $current_byterange = null;
                $last_offset = 0;
                $total_duration_sec = 0; 
                
                foreach ($lines as $line) {
                    $line = trim($line);
                    if (empty($line)) continue;

                    if (preg_match('/#EXTINF:([\d\.]+)/', $line, $m)) $total_duration_sec += (float)$m[1];
                    if (preg_match('/#EXT-X-BYTERANGE:(\d+(?:@\d+)?)/', $line, $m)) { $current_byterange = $m[1]; continue; }
                    if (preg_match('/#EXT-X-MAP:URI="([^"]+)"(?:,BYTERANGE="([^"]+)")?/', $line, $m)) {
                        $init_url = sanitize_curl_url(resolve_hls_url($base_url, $m[1]));
                        if ($init_url) $segments[] = ['url' => $init_url, 'range' => $m[2] ?? null];
                        continue;
                    }
                    
                    if ($line[0] === '#' || stripos($line, '#EXT') === 0) continue;
                    $resolved = resolve_hls_url($base_url, $line);
                    $sanitized = sanitize_curl_url($resolved);        
                    
                    if ($sanitized && filter_var($sanitized, FILTER_VALIDATE_URL)) {
                        $segments[] = ['url' => $sanitized, 'range' => $current_byterange];
                        $current_byterange = null; 
                    }
                }
                
                @unlink($cookie_jar); 
                
                if ($total_duration_sec > 0) {
                    $dur_path = $server_upload_dir . "/dur_" . $job_id . ".txt";
                    file_put_contents($dur_path, round($total_duration_sec));
                }
                
                if (empty($segments)) throw new Exception("Tidak ditemukan segment video valid.");
                
                $update_progress('processing', 20, '0 B', "Ditemukan " . count($segments) . " segments...", ['phase' => 'init', 'speed' => '0 B/s']);

                $total_segs = count($segments);
                if (file_exists($filepath)) @unlink($filepath);
                
                $fp = fopen($filepath, 'wb');
                if (!$fp) throw new Exception("Gagal buka file untuk write: $filepath");
                
                $dl_start = microtime(true);
                $total_downloaded = 0;
                
                foreach ($segments as $idx => $seg_info) {
                    $seg_url = $seg_info['url'];
                    $range = $seg_info['range'];
                    
                    $retry = 0; $success = false; $last_error = '';
                    
                    while ($retry < 3 && !$success) {
                        $ch = curl_init();
                        $seg_headers = $filter_host_header($base_headers);
                        
                        if ($range) {
                            if (strpos($range, '@') !== false) {
                                list($len, $offset) = explode('@', $range);
                                $offset = (int)$offset; $end = $offset + (int)$len - 1;
                                $last_offset = $end + 1; $seg_headers[] = "Range: bytes=$offset-$end";
                            } else {
                                $len = (int)$range; $end = $last_offset + $len - 1;
                                $seg_headers[] = "Range: bytes=$last_offset-$end"; $last_offset = $end + 1;
                            }
                        }

                        curl_setopt_array($ch, [
                            CURLOPT_URL => $seg_url, CURLOPT_RETURNTRANSFER => true, 
                            CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
                            CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false,
                            CURLOPT_TIMEOUT => 45, CURLOPT_CONNECTTIMEOUT => 15,
                            CURLOPT_USERAGENT => $curl_ua, CURLOPT_HTTPHEADER => $seg_headers,
                            CURLOPT_ENCODING => '', CURLOPT_NOPROGRESS => false,
                            CURLOPT_FAILONERROR => false, CURLOPT_COOKIEJAR => $cookie_jar,
                            CURLOPT_COOKIEFILE => $cookie_jar,                
                            CURLOPT_PROGRESSFUNCTION => function($ch, $dl_total, $dl_now, $ul_total, $ul_now) use ($update_progress, $dl_start, $idx, $total_segs, &$total_downloaded) {
                                if ($dl_now > 0) {
                                    $elapsed = max(microtime(true) - $dl_start, 0.01);
                                    $curr_total = $total_downloaded + $dl_now;
                                    $speed = $curr_total / $elapsed;
                                    $seg_pct = $dl_total > 0 ? ($dl_now / $dl_total) : 0;
                                    $overall_pct = round((($idx + $seg_pct) / $total_segs) * 90);
                                    $update_progress('downloading', $overall_pct, formatBytes($curr_total), "Seg " . ($idx+1) . "/$total_segs", [
                                        'phase' => 'server_download',
                                        'speed' => formatBytes($speed).'/s'
                                    ]);
                                }
                                return 0;
                            }
                        ]);
                        
                        $seg_data = curl_exec($ch);
                        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                        $curl_err = curl_error($ch);
                        curl_close($ch);
                        
                        if (($http_code == 200 || $http_code == 206) && empty($curl_err) && strlen($seg_data) > 0) {
                            fwrite($fp, $seg_data);
                            $total_downloaded += strlen($seg_data);
                            $success = true;
                        } else {
                            $last_error = "HTTP $http_code" . ($curl_err ? " | $curl_err" : "");
                            $retry++;
                            if ($retry < 3) usleep(500000); 
                        }
                    }
                    
                    if (!$success) {
                        fclose($fp);
                        throw new Exception("Gagal download segment #".($idx+1)." setelah 3 retry: $last_error");
                    }
                    unset($seg_data);
                }
                fclose($fp);
            
            } else {
                // ========== DOWNLOAD FILE BIASA (Non-HLS) ==========
                error_log("Mencoba download final: " . $original_url);
                
                $headers_no_host = $filter_host_header($base_headers);
                $headers_no_host = array_filter($headers_no_host, function($h) {
                    return stripos($h, 'Range:') === false; 
                });

                $max_retries = 3;      
                $retry_count = 0;
                $success = false;
                $last_error = '';

                while ($retry_count < $max_retries && !$success) {
                    $existing_size = file_exists($filepath) ? filesize($filepath) : 0;
                    
                    $fp = fopen($filepath, $existing_size > 0 ? 'ab' : 'wb');
                    if (!$fp) throw new Exception("Gagal buka file: $filepath");
                    
                    $ch = curl_init();
                    $dl_start = microtime(true);
                    
                    $curl_options = [
                        CURLOPT_URL => $original_url,
                        CURLOPT_FILE => $fp,
                        CURLOPT_FOLLOWLOCATION => true,
                        CURLOPT_MAXREDIRS => 5,                    
                        CURLOPT_SSL_VERIFYPEER => false,
                        CURLOPT_SSL_VERIFYHOST => false,
                        
                        CURLOPT_TIMEOUT => 0,             
                        CURLOPT_CONNECTTIMEOUT => 30,     
                        CURLOPT_LOW_SPEED_LIMIT => 1024,  
                        CURLOPT_LOW_SPEED_TIME => 45,     
                        
                        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4, 
                        CURLOPT_USERAGENT => $curl_ua,
                        CURLOPT_HTTPHEADER => $headers_no_host,
                        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                        CURLOPT_NOPROGRESS => false,
                        
                        CURLOPT_PROGRESSFUNCTION => function($ch, $dl_total, $dl_now, $ul_total, $ul_now) use ($update_progress, &$dl_start, $existing_size) {
                            $true_total = ($dl_total > 0) ? ($existing_size + $dl_total) : 0;
                            $absolute_now = $existing_size + $dl_now;
                            
                            if ($true_total > 0 && $absolute_now > 0) {
                                $elapsed = max(microtime(true) - $dl_start, 0.01);
                                $speed = $dl_now / $elapsed; 
                                $pct = min(90, round(($absolute_now / $true_total) * 90));
                                
                                $update_progress('downloading', $pct, formatBytes($absolute_now), formatBytes($true_total), [
                                    'phase' => 'server_download',
                                    'speed' => formatBytes($speed).'/s'
                                ]);
                            }
                            return 0;
                        }
                    ];

                    if ($existing_size > 0) {
                        $curl_options[CURLOPT_RESUME_FROM] = $existing_size;
                        error_log("Resume download dari byte ke: $existing_size");
                    }

                    curl_setopt_array($ch, $curl_options);
                    
                    curl_exec($ch);
                    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    $curl_err = curl_error($ch);
                    curl_close($ch);
                    fclose($fp);
                    
                    if (($http_code == 200 || $http_code == 206) && empty($curl_err)) {
                        $success = true;
                    } else {
                        $last_error = "HTTP $http_code" . ($curl_err ? " | $curl_err" : "");
                        $retry_count++;
                        
                        if ($retry_count < $max_retries) {
                            error_log("Koneksi terputus ($last_error). Mencoba resume... ($retry_count/$max_retries)");
                            sleep(3); 
                        }
                    }
                }
                
                if (!$success) {
                    @unlink($filepath); 
                    throw new Exception("Download gagal (Terputus) setelah $max_retries percobaan. Error: $last_error");
                }
            } 
        } 



        // =================================================================
        // ========== POST-PROCESSING & THUMBNAIL WAITING ==========
        // =================================================================
        $final_size_bytes = file_exists($filepath) ? filesize($filepath) : 0;
        $final_size = formatBytes($final_size_bytes);
        $final_size = ($final_size && $final_size !== '0 B') ? $final_size : 'Unknown';

        $is_video = in_array(strtolower(pathinfo($filepath, PATHINFO_EXTENSION)), ['mp4', 'ts', 'mkv', 'webm', 'mov']);
        $local_thumb = null;

        if ($is_video) {
            $update_progress('processing', 96, $final_size, 'Menunggu thumbnail...', [
                'phase' => 'thumbnail', 
                'speed' => '0 B/s', 
                'short_id' => $short_id
            ]);

            error_log("[WORKER] Job $job_id: Menunggu file thumbnail di $thumb_path");

            $wait = 150; 
            $thumb_found = false;
            $heartbeat_counter = 0; 
            
            while ($wait > 0) { 
                clearstatcache();
                if (file_exists($thumb_path) && filesize($thumb_path) > 0) {
                    $thumb_found = true;
                    break;
                }
                
                if ($heartbeat_counter % 5 === 0) {
                    $update_progress('processing', 96, $final_size, 'Menunggu thumbnail... (' . $wait . 's)', [
                        'phase' => 'thumbnail', 
                        'speed' => 'Tunggu API...', 
                        'short_id' => $short_id
                    ]);
                }
                
                sleep(1); 
                $wait--;
                $heartbeat_counter++; 
            }

            if (!$thumb_found) {
                error_log("[WORKER-TIMEOUT] Job $job_id: Gagal mendapatkan thumbnail...");
            } else {
                error_log("[WORKER] Job $job_id: Thumbnail berhasil ditangkap.");
                $local_thumb = $thumb_path;
            }
        } else {
            error_log("[WORKER] Job $job_id: File dokumen (ZIP/Tar), menggunakan dummy thumbnail.");
            
            // Tentukan lokasi file dummy yang ada di server Anda
            $default_dummy_image = __DIR__ . '/dummy_doc.jpg'; 
            
            if (file_exists($default_dummy_image)) {
                // Copy dummy ke folder temp agar diproses dan dihapus otomatis nantinya
                $temp_dummy_path = $server_upload_dir . "/thumb_" . $job_id . ".jpg";
                copy($default_dummy_image, $temp_dummy_path);
                $local_thumb = $temp_dummy_path;
            } else {
                // (Opsional) Fallback jika file dummy_doc.jpg tidak ditemukan, gunakan base64 hitam 1x1
                $dummy_base64 = "data:image/jpeg;base64,/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=";
                $img_data = base64_decode(str_replace('data:image/jpeg;base64,', '', $dummy_base64));
                $temp_dummy_path = $server_upload_dir . "/thumb_" . $job_id . ".jpg";
                file_put_contents($temp_dummy_path, $img_data);
                $local_thumb = $temp_dummy_path;
            }
        }



        // =================================================================
        // ========== UPLOAD TO TELEGRAM VIA MTPROTO ==========
        // =================================================================
        
        $update_progress('uploading', 0, '0 B', $final_size, [
            'phase' => 'telegram_upload', 
            'speed' => '0 B/s'
        ]);            

        $tg_result = push_to_telegram_via_mtproto(
            $filepath, 
            "", 
            function($phase, $percent, $sent, $total, $extra = []) use ($update_progress) {
                $update_progress($phase, $percent, $sent, $total, $extra);
            }, 
            $local_thumb, 
            $real_filename, 
            $job_id
        );

        if (isset($tg_result['status']) && $tg_result['status'] === true) {
            $bot_link = "https://t.me/{$botUsername}?start={$short_id}";
            
            $map_file = __DIR__ . '/bot_file_map.json';
            $map = file_exists($map_file) ? json_decode(file_get_contents($map_file), true) : [];
            
            $map[$short_id] = [
                'message_id' => $tg_result['message_id'],
                'size' => $final_size,
                'at' => date('Y-m-d H:i'),
                'original_url' => $original_url,
                'real_filename' => $real_filename,
                'duration' => $tg_result['duration'] ?? 0
            ];
            file_put_contents($map_file, json_encode($map, JSON_PRETTY_PRINT));

            error_log("[WORKER] Job $job_id: Sukses Upload ke Telegram. Link: $bot_link");

            $update_progress('success', 100, $final_size, $final_size, [
                "result" => [
                    "local_url" => $bot_link,
                    "raw_video_url" => $domain . $_SERVER['PHP_SELF'] . "?play_raw={$short_id}",
                    "short_id" => $short_id,
                    "size" => $final_size
                ],
                'phase' => 'complete',
                'speed' => 'Selesai'
            ]);

        } else {
            throw new Exception($tg_result['error'] ?? 'Gagal upload ke Telegram.');
        }

    } catch (\Throwable $e) {
        error_log("Job $job_id FATAL ERROR: " . $e->getMessage() . " in " . $e->getFile() . " on line " . $e->getLine());
        
        $update_progress('error', 0, '0 B', 'Error', [
            'phase' => 'error',
            'speed' => '0 B/s',
            'result' => ['message' => $e->getMessage()]
        ]);
    } finally {
        if (isset($filepath) && file_exists($filepath)) {
            if (isset($is_already_local) && !$is_already_local) {
                @unlink($filepath);
                error_log("[CLEANUP] Menghapus video temp: $filepath");
            }
        }
        if (isset($thumb_path) && file_exists($thumb_path)) {
            @unlink($thumb_path);
            error_log("[CLEANUP] Menghapus thumbnail temp: $thumb_path");
        }
        if (isset($queue_file) && file_exists($queue_file)) {
            @unlink($queue_file);
        }    
    }
    exit;
}


// Tambahkan di bagian awal file PHP setelah koneksi/inisialisasi
if (isset($_GET['action']) && $_GET['action'] === 'cleanup_session') {
    header('Content-Type: application/json');
    
    $tempDir = __DIR__ . '/temp_download/';
    $success = false;
    $message = '';

    if (is_dir($tempDir)) {
        // Mengambil semua file di dalam folder temp_download
        $files = glob($tempDir . '*'); 
        foreach ($files as $file) {
            if (is_file($file)) {
                unlink($file); // Menghapus file
            }
        }
        $success = true;
        $message = 'Folder dibersihkan';
    } else {
        $message = 'Folder tidak ditemukan';
    }

    echo json_encode(['success' => $success, 'message' => $message]);
    exit;
}


// =================================================================
// ROUTING & HANDLERS
// =================================================================

if (isset($_POST['action']) && $_POST['action'] === 'force_kill_stuck') {
    $job_id = preg_replace('/[^a-zA-Z0-9]/', '', $_POST['job_id'] ?? '');
    $prog_file = $server_upload_dir . "/progress_" . $job_id . ".json";
    
    if (file_exists($prog_file)) {
        $data = json_decode(file_get_contents($prog_file), true);
        if (!empty($data['pid'])) {
            @exec("kill -9 " . escapeshellarg($data['pid'])); 
            if (function_exists('posix_kill')) { @posix_kill((int)$data['pid'], 9); }
        }
    }
    
    $short_id = $_POST['short_id'] ?? $job_id;
    file_put_contents($server_upload_dir . "/kill_" . $short_id . ".txt", "kill");
    
    echo json_encode(['status' => 'killed']);
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'nuke_everything') {
    header('Content-Type: application/json');
    
    // Daftar folder yang akan disapu bersih
    $targets = [
        __DIR__ . '/session.madeline',
        __DIR__ . '/session_uploader.madeline',
        __DIR__ . '/temp_download'
    ];

    function deleteRecursive($dir) {
        if (!file_exists($dir)) return;
        if (is_file($dir)) { @unlink($dir); return; }
        
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        
        foreach ($files as $fileinfo) {
            $todo = ($fileinfo->isDir() ? 'rmdir' : 'unlink');
            @$todo($fileinfo->getRealPath());
        }
        @rmdir($dir);
    }

    foreach ($targets as $path) {
        deleteRecursive($path);
        // Pastikan folder temp_download dibuat ulang agar tidak error saat upload berikutnya
        if (strpos($path, 'temp_download') !== false) {
            @mkdir($path, 0777, true);
        }
    }

    echo json_encode(['status' => 'success', 'message' => 'Semua sesi dan file temp telah dimusnahkan.']);
    exit;
}


if (isset($_POST['action']) && $_POST['action'] === 'reset_session') {
    $session_path = __DIR__ . '/session_uploader.madeline';
    
    if (is_dir($session_path)) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($session_path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $fileinfo) {
            $todo = ($fileinfo->isDir() ? 'rmdir' : 'unlink');
            @$todo($fileinfo->getRealPath());
        }
        @rmdir($session_path);
    } elseif (is_file($session_path)) {
        @unlink($session_path);
    }
    
    @unlink($session_path . '.lock');
    @unlink($session_path . '/ipc.socket'); 
    
    echo json_encode(['status' => 'success', 'message' => 'Sesi Madeline direset total']);
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'check_local_files') {
    $ids = json_decode($_POST['ids'] ?? '[]', true);
    $existing = [];
    foreach ($ids as $id) {
        if (empty($id)) continue;
        $clean_id = preg_replace('/[^a-zA-Z0-9\-]/', '', $id);
        $matched = glob($server_upload_dir . "/" . $clean_id . '*.{mp4,ts,mkv,webm}', GLOB_BRACE);
        if (!empty($matched) && file_exists($matched[0])) {
            $existing[] = $clean_id;
        }
    }
    echo json_encode(['status' => 'success', 'existing' => $existing]);
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'delete_local') {
    $short_id = preg_replace('/[^a-zA-Z0-9\-]/', '', $_POST['short_id'] ?? '');
    if ($short_id) {
        $matched = glob($server_upload_dir . "/" . $short_id . '*.*'); 
        foreach ($matched as $file) { 
            if (is_file($file)) @unlink($file); 
        }
        echo json_encode(['status' => 'success']);
    } else { 
        echo json_encode(['status' => 'error']); 
    }
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'log_thumb_error') {
    $file_id = preg_replace('/[^a-zA-Z0-9\-]/', '', $_POST['file_id'] ?? 'Unknown');
    $original_url = filter_var($_POST['original_url'] ?? 'Unknown URL', FILTER_SANITIZE_URL);
    error_log("[File ID: {$file_id} , source URL: {$original_url}] Thumbnail Failure: " . ($_POST['message'] ?? ''));
    echo json_encode(['status' => 'logged']);
    exit;
}

if (isset($_POST['action']) && $_POST['action'] === 'save_duration') {
    $job_id = preg_replace('/[^a-zA-Z0-9]/', '', $_POST['job_id'] ?? '');
    $duration = (int)($_POST['duration'] ?? 0);
    
    if ($job_id && $duration > 0) {
        file_put_contents($server_upload_dir . "/dur_" . $job_id . ".txt", $duration);
        $dim_path = $server_upload_dir . "/dim_" . $job_id . ".txt";
        if (file_exists($dim_path)) {
            $current = explode('|', file_get_contents($dim_path));
            $w = $current[0] ?? 1280;
            $h = $current[1] ?? 720;
            file_put_contents($dim_path, "$w|$h|$duration");
        }
    }
    echo json_encode(['status' => 'success']);
    exit;
}


// =====================================================================
// PHP THUMBNAIL HANDLERS — OPTIMIZED v2.0
// Perbaikan: retry FFmpeg, file lock duplikat, cache check, validasi JPEG,
//            save_thumb lebih ketat, logging lebih informatif
// =====================================================================


// ─────────────────────────────────────────────────────────────────────
// ACTION: request_cloud_thumb  — Minta FFmpeg API buat screenshot
// ─────────────────────────────────────────────────────────────────────
if (isset($_POST['action']) && $_POST['action'] === 'request_cloud_thumb') {

    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

    // ── Validasi input ───────────────────────────────────────────────
    $job_id   = preg_replace('/[^a-zA-Z0-9_-]/', '', $_POST['job_id']   ?? 'UNKNOWN');
    $short_id = preg_replace('/[^a-zA-Z0-9_-]/', '', $_POST['short_id'] ?? 'UNKNOWN');
    $original_url = filter_var($_POST['original_url'] ?? '', FILTER_SANITIZE_URL);

    if (empty($job_id) || $job_id === 'UNKNOWN' || empty($short_id)) {
        echo json_encode(['status' => 'error', 'message' => 'Parameter job_id / short_id tidak valid']);
        exit;
    }

    $temp_dir   = __DIR__ . '/temp_download';
    $thumb_path = $temp_dir . '/thumb_' . $job_id . '.jpg';

    // ── ★ Cache check: thumbnail sudah ada? Langsung kembalikan ─────
    if (file_exists($thumb_path) && filesize($thumb_path) > 1000) {
        $img_content = file_get_contents($thumb_path);
        error_log("[THUMB-CACHE] Job $job_id: Thumbnail sudah ada, dikembalikan dari cache.");
        echo json_encode([
            'status' => 'success',
            'source' => 'cache',
            'base64' => 'data:image/jpeg;base64,' . base64_encode($img_content),
        ]);
        exit;
    }

    // ── ★ File Lock: cegah proses ganda untuk job yang sama ─────────
    $lock_file = sys_get_temp_dir() . '/thumb_lock_' . $job_id . '.lock';
    $lock_fp   = fopen($lock_file, 'c');
    if (!$lock_fp || !flock($lock_fp, LOCK_EX | LOCK_NB)) {
        error_log("[THUMB-LOCK] Job $job_id: Sudah dikunci oleh proses lain.");
        echo json_encode(['status' => 'error', 'message' => 'Job sedang diproses oleh proses lain.']);
        exit;
    }

    // ── Tentukan URL target untuk FFmpeg ────────────────────────────
    $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $base_url  = $protocol . '://' . $_SERVER['HTTP_HOST']
                 . rtrim(dirname($_SERVER['PHP_SELF']), '/\\');

    $is_hls = stripos($original_url, '.m3u8') !== false
           || stripos($original_url, 'm3u8_stream') !== false;
    $ext = $is_hls ? 'ts' : 'mp4';
    if (!$is_hls && preg_match('/\.([a-zA-Z0-9]{2,5})(?:[?&#]|$)/', $original_url, $m)) {
        if (in_array(strtolower($m[1]), ['mp4', 'ts', 'mkv', 'webm'])) {
            $ext = strtolower($m[1]);
        }
    }

    $target_url = $original_url;
    $local_path = $temp_dir . '/' . $short_id . '.' . $ext;
    $matched    = glob($temp_dir . '/*' . $short_id . '*.{mp4,ts,mkv,webm}', GLOB_BRACE);

    if (!empty($short_id) && is_file($local_path)) {
        $target_url = $base_url . '/temp_download/' . rawurlencode(basename($local_path));
        error_log("[THUMB-INFO] Job $job_id: File lokal (exact) -> " . basename($local_path));
    } elseif (!empty($matched) && is_file($matched[0])) {
        $target_url = $base_url . '/temp_download/' . rawurlencode(basename($matched[0]));
        error_log("[THUMB-INFO] Job $job_id: File lokal (via ID) -> " . basename($matched[0]));
    } else {
        error_log("[THUMB-WARN] Job $job_id: File lokal tidak ditemukan, pakai URL cloud asli.");
    }

    // ── ★ Retry loop untuk FFmpeg API (maks 2 kali) ─────────────────
    $auth        = 'Basic UVk5Y3Q4ZmVMRkxRblp5alQzVTM6ZjZhYzVhN2QxODYxMmIxZTFjZTI1MWU2';
    $max_retries = 2;
    $result_data = null;
    $last_error  = '';

    for ($attempt = 1; $attempt <= $max_retries; $attempt++) {
        error_log("[THUMB-API] Job $job_id | Percobaan $attempt/$max_retries | Target: $target_url");

        $ch = curl_init('https://api.ffmpeg-api.com/ffmpeg/process');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => [
                'Authorization: ' . $auth,
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS     => json_encode([
                'task' => [
                    'inputs'  => [[
                        'file_path' => $target_url,
                        'options'   => ['-ss', '00:00:02'],
                    ]],
                    'outputs' => [[
                        'file'    => $short_id . '.jpg',
                        'options' => ['-vframes', '1', '-q:v', '3'],
                    ]],
                ],
            ]),
            CURLOPT_TIMEOUT        => 20,  // Sedikit lebih longgar dari JS timeout (22 s)
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
        ]);

        $res        = curl_exec($ch);
        $http_code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_errno = curl_errno($ch);
        $curl_error = curl_error($ch);
        curl_close($ch);

        if ($curl_errno === 0 && $http_code === 200) {
            $data = json_decode($res, true);
            if (!empty($data['result'][0]['download_url'])) {
                $result_data = $data;
                break; // ✅ Berhasil
            }
            $last_error = 'API tidak mengembalikan download_url. Response: ' . substr($res, 0, 200);
        } else {
            $last_error = $curl_errno !== 0
                ? "CURL ($curl_errno): $curl_error"
                : "HTTP $http_code | " . substr($res, 0, 200);
        }

        error_log("[THUMB-FAIL] Job $job_id | Percobaan $attempt gagal: $last_error");

        if ($attempt < $max_retries) sleep(2 * $attempt); // Backoff: 2 s, 4 s, …
    }

    // ── Lepas lock sebelum response apapun ──────────────────────────
    flock($lock_fp, LOCK_UN);
    fclose($lock_fp);
    @unlink($lock_file);

    if (!$result_data) {
        error_log("[THUMB-FAIL] Job $job_id: Semua percobaan API gagal.");
        echo json_encode([
            'status'  => 'error',
            'message' => "API FFmpeg gagal setelah $max_retries percobaan: $last_error",
        ]);
        exit;
    }

    // ── Download gambar hasil FFmpeg ────────────────────────────────
    $thumb_url = $result_data['result'][0]['download_url'];
    error_log("[THUMB-API] Job $job_id: Download URL -> $thumb_url");

    $ch_img = curl_init($thumb_url);
    curl_setopt_array($ch_img, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; ThumbBot/1.0)',
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_FOLLOWLOCATION => true,  // ★ ikuti redirect jika ada
        CURLOPT_MAXREDIRS      => 3,
    ]);
    $img_content = curl_exec($ch_img);
    $img_http    = curl_getinfo($ch_img, CURLINFO_HTTP_CODE);
    curl_close($ch_img);

    if (!$img_content || $img_http !== 200) {
        error_log("[THUMB-FAIL] Job $job_id: Gagal download gambar (HTTP $img_http)");
        echo json_encode([
            'status'  => 'error',
            'message' => "Gagal mendownload thumbnail (HTTP $img_http)",
        ]);
        exit;
    }

    // ── ★ Validasi magic bytes JPEG (FF D8) ─────────────────────────
    if (strlen($img_content) < 500 || substr($img_content, 0, 2) !== "\xFF\xD8") {
        error_log("[THUMB-FAIL] Job $job_id: File bukan JPEG valid (magic bytes salah)");
        echo json_encode(['status' => 'error', 'message' => 'Thumbnail yang diterima bukan JPEG valid.']);
        exit;
    }

    // ── Simpan ke disk ──────────────────────────────────────────────
    file_put_contents($thumb_path, $img_content);

    $dur_file          = $temp_dir . '/dur_' . $job_id . '.txt';
    $existing_duration = file_exists($dur_file) ? (int) file_get_contents($dur_file) : 0;
    $api_duration      = (int) ($result_data['result'][0]['meta']['duration'] ?? $existing_duration);
    file_put_contents($temp_dir . '/dim_' . $job_id . '.txt', "1280|720|$api_duration");

    error_log("[THUMB-SUCCESS] Job $job_id: Thumbnail selesai disimpan.");
    echo json_encode([
        'status' => 'success',
        'source' => 'ffmpeg',
        'base64' => 'data:image/jpeg;base64,' . base64_encode($img_content),
    ]);
    exit;
}


// ─────────────────────────────────────────────────────────────────────
// ACTION: save_thumb  — Terima gambar dari JS fallback / browser canvas
// ─────────────────────────────────────────────────────────────────────
if (isset($_POST['action']) && $_POST['action'] === 'save_thumb') {

    $job_id   = preg_replace('/[^a-zA-Z0-9_-]/', '', $_POST['job_id'] ?? '');
    $img_data = $_POST['image'] ?? '';

    if (empty($job_id) || empty($img_data)) {
        echo json_encode(['status' => 'error', 'message' => 'Missing data']);
        exit;
    }

    // ★ Tangani semua prefix data URI (jpeg, png, webp, dll.)
    $img_data  = preg_replace('/^data:image\/[a-z]+;base64,/', '', $img_data);
    $img_bytes = base64_decode($img_data, true);

    if ($img_bytes === false || strlen($img_bytes) < 50) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid base64 data']);
        exit;
    }

    // Gunakan path konsisten dengan handler di atas
    $temp_dir   = __DIR__ . '/temp_download';
    $thumb_path = $temp_dir . '/thumb_' . $job_id . '.jpg';

    if (file_put_contents($thumb_path, $img_bytes) !== false) {
        // ★ Clamp nilai agar tidak bisa diisi nilai absurd
        $width    = min(max((int) ($_POST['width']    ?? 1280), 1), 7680);
        $height   = min(max((int) ($_POST['height']   ?? 720),  1), 4320);
        $duration = max((int) ($_POST['duration'] ?? 0), 0);

        file_put_contents($temp_dir . '/dim_' . $job_id . '.txt', "{$width}|{$height}|{$duration}");
        echo json_encode(['status' => 'success']);
    } else {
        error_log("[SAVE-THUMB] Gagal menulis: $thumb_path — periksa permission folder");
        echo json_encode(['status' => 'error', 'message' => 'Write failed — periksa permission folder temp_download']);
    }
    exit;
}



if (isset($_POST['action']) && $_POST['action'] === 'log_stream_error') {
    $short_id = preg_replace('/[^a-zA-Z0-9\-]/', '', $_POST['short_id'] ?? 'unknown');
    $error_msg = $_POST['error_msg'] ?? 'Unknown Javascript Error';
    
    $detected_format = 'UNKNOWN';
    $map_file = __DIR__ . '/bot_file_map.json';
    
    if (file_exists($map_file)) {
        $map = json_decode(file_get_contents($map_file), true);
        if (isset($map[$short_id])) {
            $filename = $map[$short_id]['real_filename'] ?? '';
            $ori_url = $map[$short_id]['original_url'] ?? '';
            
            if (!empty($filename)) {
                $detected_format = strtoupper(pathinfo($filename, PATHINFO_EXTENSION));
            }
            if (stripos($ori_url, 'm3u8') !== false || stripos($ori_url, 'r66nv9ed') !== false) {
                $detected_format .= ' (HLS/M3U8 SOURCE)';
            }
        }
    }

    $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? "https" : "http";
    $raw_url = $protocol . "://" . $_SERVER['HTTP_HOST'] . $_SERVER['PHP_SELF'] . "?stream=" . $short_id;

    $log_file = __DIR__ . '/Streaming_log.txt';
    $time = date('Y-m-d H:i:s');
    
    $log_entry = "[$time] [ID: $short_id] CLIENT ERROR: $error_msg | FORMAT VIDEO: $detected_format | URL: $raw_url\n";
    file_put_contents($log_file, $log_entry, FILE_APPEND);
    
    echo json_encode(['status' => 'logged']);
    exit;
}


if (isset($_GET['worker_job'])) {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    ignore_user_abort(true);
    set_time_limit(0); 
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    
    run_background_job($_GET['worker_job'], $server_upload_dir, $upload_dir, $domain);
    exit;
}



// =================================================================
// HANDLER DOWNLOAD VIA TELEGRAM PROXY (FORCE DOWNLOAD)
// =================================================================
if (isset($_GET['download']) && !empty($_GET['download'])) {
    $short_id = preg_replace('/[^a-zA-Z0-9\-]/', '', $_GET['download']);
    $map_file = __DIR__ . '/bot_file_map.json';

    ini_set('display_errors', 0);
    error_reporting(E_ALL);

    if (!file_exists($map_file)) { http_response_code(404); exit("Database map hilang."); }

    $map = json_decode(file_get_contents($map_file), true);
    if (!isset($map[$short_id])) { http_response_code(404); exit("ID file tidak ditemukan."); }

    $msg_id = $map[$short_id]['message_id'];
    $filename = $map[$short_id]['real_filename'] ?? ($short_id . '.mp4');

    $phar_file = __DIR__ . '/madeline81.phar';
    $config_file = __DIR__ . '/config.php';
    $session_path = __DIR__ . '/session_uploader.madeline';

    if (!file_exists($config_file) || !file_exists($phar_file)) {
        http_response_code(500); exit("Konfigurasi Madeline hilang.");
    }

    require $config_file;
    require_once $phar_file;

    try {
        ini_set('memory_limit', '512M');
        set_time_limit(0);
        ignore_user_abort(true);

        $settings = new \danog\MadelineProto\Settings;
        $settings->getAppInfo()->setApiId((int)$apiId);
        $settings->getAppInfo()->setApiHash($apiHash);
        $settings->getLogger()->setType(0);
        $settings->getLogger()->setLevel(0);

        $MadelineProto = new \danog\MadelineProto\API($session_path, $settings);
        $MadelineProto->botLogin($botToken);

        $messages = $MadelineProto->messages->getMessages([
            'peer' => $adminChatId ?? "5245932891",
            'id' => [$msg_id]
        ]);

        $media = $messages['messages'][0]['media'] ?? null;
        if (!$media || !isset($media['document'])) throw new Exception("Media Telegram tidak ditemukan.");

        if (ob_get_level()) ob_end_clean();
        if (connection_aborted()) exit(1);

        header('Content-Description: File Transfer');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . basename($filename) . '"');

        $MadelineProto->downloadToBrowser($media);
        exit;
    } catch (\Throwable $e) {
        if (!headers_sent()) header('HTTP/1.1 500 Internal Server Error');
        exit("Gagal download dari MTProto.");
    }
}

// =================================================================
// HANDLER STREAMING VIA TELEGRAM PROXY (VERSI FIX)
// =================================================================
if (isset($_GET['stream']) && !empty($_GET['stream'])) {
    $short_id = preg_replace('/[^a-zA-Z0-9\-]/', '', $_GET['stream']);
    $map_file = __DIR__ . '/bot_file_map.json';

    ini_set('display_errors', 0);
    error_reporting(E_ALL);

    if (class_exists('\Revolt\EventLoop')) {
        \Revolt\EventLoop::setErrorHandler(function (\Throwable $e) { exit(1); });
    }

    $is_terminated = false;
    if (function_exists('pcntl_signal')) {
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, function() use (&$is_terminated) { $is_terminated = true; exit(1); });
        pcntl_signal(SIGINT, function() use (&$is_terminated) { $is_terminated = true; exit(1); });
    }

    if (!file_exists($map_file)) { http_response_code(404); exit("Database map hilang."); }

    $map = json_decode(file_get_contents($map_file), true);
    if (!isset($map[$short_id])) { http_response_code(404); exit("ID file tidak ditemukan."); }

    $msg_id = $map[$short_id]['message_id'];
    $filename = $map[$short_id]['real_filename'] ?? ($short_id . '.mp4');

    $phar_file = __DIR__ . '/madeline81.phar';
    $config_file = __DIR__ . '/config.php';
    $session_path = __DIR__ . '/session_uploader.madeline';

    if (!file_exists($config_file) || !file_exists($phar_file)) {
        http_response_code(500); exit("Konfigurasi Madeline hilang.");
    }

    require $config_file;
    require_once $phar_file;

    try {
        ini_set('memory_limit', '512M');
        set_time_limit(0);
        ignore_user_abort(false);

        $settings = new \danog\MadelineProto\Settings;
        $settings->getAppInfo()->setApiId((int)$apiId);
        $settings->getAppInfo()->setApiHash($apiHash);
        $settings->getLogger()->setType(0);
        $settings->getLogger()->setLevel(0);

        $MadelineProto = new \danog\MadelineProto\API($session_path, $settings);
        $MadelineProto->botLogin($botToken);

        $messages = $MadelineProto->messages->getMessages([
            'peer' => $adminChatId ?? "5245932891",
            'id' => [$msg_id]
        ]);

        $media = $messages['messages'][0]['media'] ?? null;
        if (!$media || !isset($media['document'])) throw new Exception("Media Telegram tidak ditemukan.");

        if (ob_get_level()) ob_end_clean();
        if (connection_aborted()) exit(1);

        $MadelineProto->downloadToBrowser($media);

        if ($is_terminated || connection_aborted()) exit(1);
        exit;
    } catch (\Throwable $e) {
        if (!headers_sent()) header('HTTP/1.1 500 Internal Server Error');
        exit("Gagal streaming dari MTProto.");
    }
}




if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (isset($_GET['progress_id'])) {
        header('Content-Type: application/json');
        $prog_file = $server_upload_dir . "/progress_" . preg_replace('/[^a-zA-Z0-9]/', '', $_GET['progress_id']) . ".json";
        
        if (file_exists($prog_file)) {
            echo file_get_contents($prog_file);
        } else {
            echo json_encode(['status' => 'waiting', 'percentage' => 0, 'downloaded' => '0 B', 'total' => 'Menunggu...', 'phase' => 'init', 'speed' => '0 B/s']);
        }
        exit;
    }

    if (isset($_GET['play_raw'])) {
        $short_id = preg_replace('/[^a-zA-Z0-9\-]/', '', $_GET['play_raw']);
        $matched = glob($server_upload_dir . "/" . $short_id . '*.{mp4,ts,mkv,webm}', GLOB_BRACE);
       
        if (!empty($matched) && file_exists($matched[0])) {
            $file = $matched[0];
            if (ob_get_level()) ob_end_clean();

            $size = filesize($file);
            $ext  = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            
            $mimeMap = ['ts' => 'video/mp2t', 'mkv' => 'video/x-matroska', 'webm' => 'video/webm'];
            $mime = $mimeMap[$ext] ?? 'video/mp4';
            $download_filename = $short_id . '.' . $ext;

            $fp = fopen($file, 'rb');
            $start = 0; $end = $size - 1;

            header("Access-Control-Allow-Origin: *");
            header("Content-Type: $mime");
            header("Accept-Ranges: bytes");
            header("Cache-Control: public, max-age=3600");
            header("Content-Disposition: inline; filename=\"$download_filename\"");
            header("Content-Transfer-Encoding: binary");

            if ($_SERVER['REQUEST_METHOD'] === 'HEAD') { header("Content-Length: $size"); fclose($fp); exit; }

            if (isset($_SERVER['HTTP_RANGE'])) {
                list(, $range) = explode('=', $_SERVER['HTTP_RANGE'], 2);
                if (strpos($range, ',') !== false) {
                    header('HTTP/1.1 416 Requested Range Not Satisfiable');
                    header("Content-Range: bytes $start-$end/$size"); 
                    exit;
                }
                $range = explode('-', $range);
                $c_start = (int)($range[0] ?: $start);
                $c_end = (isset($range[1]) && is_numeric($range[1])) ? (int)$range[1] : $end;
                $c_end = min($c_end, $end);
                
                if ($c_start > $c_end || $c_start >= $size) {
                    header('HTTP/1.1 416 Requested Range Not Satisfiable');
                    header("Content-Range: bytes $start-$end/$size"); 
                    exit;
                }
                $length = $c_end - $c_start + 1;
                fseek($fp, $c_start);
                header('HTTP/1.1 206 Partial Content');
                header("Content-Range: bytes $c_start-$c_end/$size");
                header("Content-Length: $length");
            } else {
                header("Content-Length: $size");
            }

            $buffer = 1024 * 64;
            while (!feof($fp) && ($p = ftell($fp)) <= $end) {
                $read = min($buffer, $end - $p + 1);
                echo fread($fp, $read); flush();
            }
            fclose($fp); 
            exit;
        }
        http_response_code(404); 
        exit('File tidak ditemukan');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');

    if (isset($_POST['action']) && $_POST['action'] === 'reupload_telegram') {
        $file_url = $_POST['url'] ?? '';
        preg_match('/start=([a-zA-Z0-9]+)/', $file_url, $matches);
        
        if (isset($matches[1])) {
            $short_id = $matches[1];
            $matched = glob($server_upload_dir . "/" . $short_id . '*.{mp4,ts,mkv,webm}', GLOB_BRACE);
            
            if (!empty($matched) && file_exists($matched[0])) {
                $filepath = $matched[0];
                $res = push_to_telegram_via_mtproto($filepath, "");
                if ($res['status'] === true) {
                    echo json_encode(['status' => 'success', 'message' => 'Berhasil Upload Ulang']);
                    cleanup_temp_files($server_upload_dir, $short_id);
                } else {
                    echo json_encode(['status' => 'error', 'message' => $res['error']]);
                }
            } else {
                echo json_encode(['status' => 'success', 'message' => 'File sudah ada di Telegram', 'bot_link' => "https://t.me/GetVid0_bot?start={$short_id}"]);
            }
        } else {
            echo json_encode(['status' => 'error', 'message' => 'ID File tidak valid.']);
        }
        exit;
    }

    if (isset($_POST['action']) && $_POST['action'] === 'clear_all') {
        $target_dir = __DIR__ . '/' . $upload_dir;
        $files = glob($target_dir . '/*');
        $success_count = 0; $error_count = 0;
        foreach ($files as $file) {
            if (is_file($file)) { if (@unlink($file)) $success_count++; else $error_count++; }
        }
        echo json_encode(['status' => 'success', 'details' => "Berhasil hapus $success_count file, Gagal $error_count file."]);
        exit;
    }

    if (isset($_POST['action']) && $_POST['action'] === 'delete') {
        $target_url = $_POST['url'] ?? '';
        preg_match('/start=([a-zA-Z0-9]+)/', $target_url, $matches);        
        if (isset($matches[1])) {
            $matched = glob($server_upload_dir . "/" . $matches[1] . '*.*'); 
            foreach ($matched as $file) { if (is_file($file)) @unlink($file); }
            echo json_encode(['status' => 'success']);
        } else { 
            echo json_encode(['status' => 'error']); 
        }
        exit;
    }

    function ekstrak_url_dari_body($url_awal, $ua) {
        $ch = curl_init($url_awal);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3, CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false, CURLOPT_USERAGENT => $ua,
            CURLOPT_TIMEOUT        => 10, CURLOPT_RANGE => '0-50000',
            CURLOPT_HTTPHEADER     => ["Accept: */*", "Accept-Language: id-ID,id;q=0.9,en-US;q=0.8,en;q=0.7", "Connection: keep-alive"]
        ]);
        
        $body = curl_exec($ch);
        $final_url = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);

        if (stripos($final_url, 'vid4me.com') !== false && stripos($final_url, '.mp4') !== false) return $final_url;
        if (!empty($body)) {
            $body_clean = stripslashes($body); 
            if (preg_match('/https?:\/\/assets\.vid4me\.com\/videos\/\d{4}\/\d{2}\/\d{2}\/[a-zA-Z0-9_\-]+\.mp4/i', $body_clean, $matches)) {
                return $matches[0];
            }
        }
        return $url_awal; 
    }

    // =================================================================
    // BLOK ROUTING INPUT POST
    // =================================================================
    if (isset($_POST['url_input'])) {
        cleanup_temp_files($server_upload_dir);
        $original_url = filter_var(trim($_POST['url_input']), FILTER_SANITIZE_URL);
        
        if (!$original_url) {
            echo json_encode(["status" => "error", "message" => "URL tidak valid"]);
            exit;
        }

        $ua_android13 = 'Mozilla/5.0 (Linux; Android 13; 2201117TY Build/TKQ1.221114.001; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/147.0.7727.112 Mobile Safari/537.36';

        if (stripos($original_url, 'slineedrive.mom') !== false || (stripos($original_url, 'vid4me.com') !== false && stripos($original_url, 'assets.vid4me.com') === false)) {
            $original_url = ekstrak_url_dari_body($original_url, $ua_android13);
        }
        
        $job_id = !empty($_POST['job_id']) ? preg_replace('/[^a-zA-Z0-9]/', '', $_POST['job_id']) : "JOB" . bin2hex(random_bytes(5));
        
        @unlink($server_upload_dir . "/thumb_" . $job_id . ".jpg");
        
        $queue_file = $server_upload_dir . "/queue_" . $job_id . ".json";

        $local_url_path = dirname($_SERVER['PHP_SELF']);
        
        file_put_contents($queue_file, json_encode(['url' => $original_url, 'domain' => $domain, 'path' => $local_url_path]));
        
        $progress_file = $server_upload_dir . "/progress_" . $job_id . ".json";
        file_put_contents($progress_file, json_encode([
            'status' => 'starting', 
            'percentage' => 0, 
            'downloaded' => '0 B', 
            'total' => 'Menunggu antrean...',
            'phase' => 'init',
            'speed' => '0 B/s'
        ]));

        $worker_url = $domain . $_SERVER['PHP_SELF'] . "?worker_job=" . $job_id;
        
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $worker_url, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false, CURLOPT_TIMEOUT_MS => 500, 
            CURLOPT_NOSIGNAL => 1, CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false
        ]);
        curl_exec($ch);
        curl_close($ch);

        echo json_encode(["status" => "started", "job_id" => $job_id]);
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="id" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Enterprise Uploader - Dual Speed Tracking</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/hls.js@latest"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        .animate-fadeIn { animation: fadeIn 0.4s ease-out; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(5px); } to { opacity: 1; transform: translateY(0); } }
        .progress-glow { box-shadow: 0 0 10px rgba(59, 130, 246, 0.5); }
        .phase-indicator { font-size: 0.7rem; padding: 2px 8px; border-radius: 999px; }
        .phase-download { background: #3b82f620; color: #60a5fa; border: 1px solid #3b82f640; }
        .phase-upload { background: #8b5cf620; color: #a78bfa; border: 1px solid #8b5cf640; }
        .phase-complete { background: #10b98120; color: #34d399; border: 1px solid #10b98140; }
        .phase-error { background: #ef444420; color: #f87171; border: 1px solid #ef444440; }
    </style>
</head>
<body class="bg-gray-900 text-white font-sans flex flex-col items-center min-h-screen p-4 sm:p-6">

<div class="w-full max-w-2xl bg-gray-800 p-5 sm:p-7 rounded-2xl shadow-2xl shadow-black/40 border border-gray-700">
    
    <h1 class="text-center text-blue-400 text-xl sm:text-2xl font-bold mb-6 flex items-center justify-center gap-2">  
        <i class="fas fa-cloud-arrow-up cursor-pointer hover:text-blue-300 transition" onclick="location.reload()"></i> 
        Cloud Uploader <span class="text-xs bg-blue-500/20 text-blue-300 px-2 py-0.5 rounded">v2.6 Fix</span>
    </h1>

    <div class="flex items-center border-b border-gray-700 mb-6 relative">
        <button class="tab-btn active flex-1 py-3 text-[15px] font-semibold transition text-blue-400 flex items-center justify-center border-b-2 border-blue-500 relative" 
                onclick="switchTab('upload', this)">
            <div class="flex items-center justify-center gap-2">
                <i class="fas fa-cloud-upload-alt"></i> <span>Upload Baru</span>
            </div>
        </button>
        <button class="tab-btn px-6 py-3 text-gray-400 transition hover:text-gray-300 border-b-2 border-transparent flex items-center justify-center" 
                onclick="switchTab('history', this)" title="History">
            <i class="fas fa-history text-lg"></i>
        </button>
    </div>

    <div id="tab-upload" class="tab-content active animate-fadeIn">
        <form id="uploadForm">
            <div class="mb-5">
                <div class="flex gap-2">
                    <input type="text" id="url_input" required 
                           placeholder="Paste URL video (MP4/M3U8/TS)..." 
                           class="flex-1 px-4 py-3 border border-gray-600 rounded-lg bg-gray-900/80 focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none text-sm">
                    <button type="button" id="pasteBtn" 
                            class="px-4 py-3 bg-gray-700 hover:bg-gray-600 rounded-lg font-medium flex items-center gap-1.5 text-sm transition">                        
                        <i class="fas fa-paste"></i> <span class="hidden sm:inline">Paste</span>
                    </button>
                </div>
            </div>
            <button type="submit" id="submitBtn" 
                    class="w-full py-3.5 bg-blue-600 hover:bg-blue-500 active:bg-blue-700 rounded-lg text-base font-semibold transition disabled:opacity-50 disabled:cursor-not-allowed flex items-center justify-center gap-2">
                <i class="fas fa-bolt"></i> <span>Mulai Proses Download & Upload</span>
            </button>
        </form>

        <div class="mt-6 hidden" id="progressContainer">
            <div class="flex items-center justify-between mb-3">
                <span id="progressLabel" class="text-sm font-medium text-blue-300">Memulai...</span>
                <span id="speedDisplay" class="text-xs font-mono text-gray-400 phase-indicator phase-download">0 B/s</span>
            </div>
            
            <div class="w-full bg-gray-700/60 rounded-full h-3 overflow-hidden mb-3">
                <div id="progressBarFill" class="bg-gradient-to-r from-blue-500 to-blue-400 h-full rounded-full transition-all duration-300 progress-glow" style="width: 0%"></div>
            </div>
            
            <div class="grid grid-cols-2 gap-3 mb-3">
                <div class="bg-gray-900/40 p-2 rounded-lg border border-gray-700/50">
                    <div class="flex justify-between text-[10px] text-gray-400 mb-1.5">
                        <span><i class="fas fa-download text-blue-400 mr-1"></i> Download</span>
                        <span id="dlPercent" class="font-bold">0%</span>
                    </div>
                    <div class="w-full bg-gray-700/40 rounded-full h-1.5">
                        <div id="dlBar" class="bg-blue-500 h-full rounded-full transition-all" style="width: 0%"></div>
                    </div>
                </div>
                <div class="bg-gray-900/40 p-2 rounded-lg border border-gray-700/50">
                    <div class="flex justify-between text-[10px] text-gray-400 mb-1.5">
                        <span><i class="fas fa-upload text-purple-400 mr-1"></i> Telegram</span>
                        <span id="tgPercent" class="font-bold">0%</span>
                    </div>
                    <div class="w-full bg-gray-700/40 rounded-full h-1.5">
                        <div id="tgBar" class="bg-purple-500 h-full rounded-full transition-all" style="width: 0%"></div>
                    </div>
                </div>
            </div>
            
            <div class="flex justify-between items-center text-[11px] text-gray-500 font-mono mt-1">
                <span id="progressStats" class="font-bold text-gray-400">0 B / 0 B</span>
                <span id="phaseLabel" class="phase-indicator phase-download">Inisialisasi</span>
            </div>        
        

<div class="mt-6 pt-4 border-t border-gray-800">
    <button type="button" onclick="confirmStopSession()" 
        class="w-full py-3 px-4 bg-red-900/20 hover:bg-red-900/40 text-red-500 border border-red-500/30 rounded-xl transition-all flex items-center justify-center gap-2 group">
        <i class="fas fa-hand-paper group-hover:animate-pulse"></i>
        <span class="font-bold text-sm">Hentikan/Hapus Sessions</span>
    </button>
    <p class="text-[10px] text-gray-500 text-center mt-2 italic">
        Menghapus semua file di folder /temp_download
    </p>
</div>
</div>
        <div id="result-message" class="mt-5"></div>
    </div>
    
    <div id="tab-history" class="tab-content hidden">
    <div id="historyList" class="flex flex-col gap-4 max-h-[60vh] overflow-y-auto pr-2 custom-scrollbar"></div>
    
    <div class="flex gap-2 mt-5">
        <button onclick="clearHistory()" id="clearHistoryBtn" 
                class="flex-1 py-2.5 text-xs text-white bg-gray-700 hover:bg-gray-600 font-bold rounded-lg transition hidden">
            <i class="fas fa-eraser mr-1"></i> Clear History 
        </button>
        
        <button onclick="nukeEverything()" id="nukeBtn" 
                class="flex-1 py-2.5 text-xs text-white bg-red-600 hover:bg-red-700 font-bold rounded-lg transition hidden shadow-lg shadow-red-900/20">
            <i class="fas fa-bomb mr-1"></i> Delete Sessions 
        </button>
    </div>
</div>

    
    <div class="mt-8 border-t border-gray-700/50 pt-5 pb-1 w-full animate-fadeIn">
        <h3 class="text-center text-[11px] font-semibold text-gray-500 mb-3 tracking-[0.15em] uppercase">User's Online</h3>
        <div class="flex justify-center items-center gap-4 text-sm">
            <div class="flex items-center gap-2 bg-blue-900/30 px-4 py-1.5 rounded-full border border-blue-500/30 shadow-[0_0_10px_rgba(59,130,246,0.1)] transition hover:bg-blue-900/50">
                <i class="fab fa-telegram-plane text-blue-400 text-lg drop-shadow-[0_0_5px_rgba(96,165,250,0.5)]"></i>
                <span class="text-blue-300 font-medium text-xs">Bot (<span class="font-mono font-bold text-blue-200"><?= $bot_online_count; ?></span>)</span>
            </div>
            
            <div class="flex items-center gap-2 bg-emerald-900/30 px-4 py-1.5 rounded-full border border-emerald-500/30 shadow-[0_0_10px_rgba(16,185,129,0.1)] transition hover:bg-emerald-900/50">
                <i class="fas fa-globe text-emerald-400 text-lg drop-shadow-[0_0_5px_rgba(52,211,153,0.5)]"></i>
                <span class="text-emerald-300 font-medium text-xs">Website (<span class="font-mono font-bold text-emerald-200"><?= $web_online_count; ?></span>)</span>
            </div>
        </div>
    </div>

<div id="tabNotification" class="w-full max-w-2xl mt-4 hidden animate-fadeIn">
    <div id="tabNotifContent" class="p-3 bg-blue-900/40 border border-blue-500/30 rounded-xl text-blue-300 text-sm font-medium flex items-center justify-center gap-2 text-center transition-all">
        <i class="fas fa-info-circle"></i>
        <span>Harap tidak menutup tab ketika proses unduhan sedang berlangsung.</span>
    </div>
</div>

<div id="streamModal" class="fixed inset-0 z-[100] hidden bg-black/95 backdrop-blur-md flex items-center justify-center p-2 sm:p-4 opacity-0 transition-opacity duration-300">
    <div class="bg-gray-900 rounded-2xl overflow-hidden shadow-[0_0_40px_rgba(0,0,0,0.8)] border border-gray-700 w-full max-w-4xl max-h-[90vh] transform scale-95 transition-transform duration-300 flex flex-col" id="streamModalContent">
        
        <div class="flex justify-between items-center px-4 py-3 border-b border-gray-800 bg-gray-900 shrink-0">
            <div class="flex items-center gap-2 overflow-hidden">
                <i class="fab fa-telegram-plane text-blue-400"></i>
                <h3 class="text-gray-200 font-semibold text-sm truncate" id="streamTitle">Memuat Video...</h3>
            </div>
            <button onclick="closeStreamModal()" class="text-gray-400 hover:text-white transition-colors rounded-full w-8 h-8 flex items-center justify-center bg-gray-800 hover:bg-red-500/80">
                <i class="fas fa-times text-lg"></i>
            </button>
        </div>

        <div class="relative w-full bg-black flex-1 min-h-[300px] sm:min-h-[400px] flex items-center justify-center overflow-hidden">
            <div id="streamLoading" class="absolute inset-0 flex flex-col items-center justify-center z-10 text-blue-400 bg-black/60 backdrop-blur-sm p-4">
                <i class="fas fa-circle-notch fa-spin text-4xl mb-3"></i>
                <span class="text-xs font-medium tracking-wide animate-pulse text-blue-200">Menghubungkan ke server Telegram...</span>
            </div>
            <video id="streamVideo" class="max-w-full max-h-full outline-none z-20 relative mx-auto" controls playsinline>
                Browser kamu tidak mendukung pemutar video.
            </video>
        </div>
    </div>
</div>

<style>
.custom-scrollbar::-webkit-scrollbar { width: 6px; }
.custom-scrollbar::-webkit-scrollbar-track { background: transparent; }
.custom-scrollbar::-webkit-scrollbar-thumb { background: #4b5563; border-radius: 10px; }
.custom-scrollbar::-webkit-scrollbar-thumb:hover { background: #6b7280; }
</style>

<script>
const HISTORY_KEY = 'td_upload_history_v2';
const activePolls = {};
const capturedJobs = {};
let currentActiveJobId = null;


async function confirmStopSession() {
    if (confirm("Hentikan proses dan hapus file terkait?")) {
        try {
            const response = await fetch('?action=cleanup_session', { method: 'POST' });
            const result = await response.json();
            
            if (result.success) {
                alert("Sesi dihentikan dan folder temp_download telah dibersihkan.");
                location.reload(); 
            } else {
                alert("Gagal menghapus file: " + result.message);
            }
        } catch (error) {
            console.error("Error:", error);
            alert("Terjadi kesalahan koneksi.");
        }
    }
}

async function nukeEverything() {
    if (!confirm("Hentikan proses dan hapus  file terkait (Sesi & Temp)? \n\nIni akan meriset koneksi bot dan menghapus antrean terkait.")) return;

    const nukeBtn = document.getElementById('nukeBtn');
    const originalHTML = nukeBtn.innerHTML;
    nukeBtn.disabled = true;
    nukeBtn.innerHTML = '<i class="fas fa-circle-notch fa-spin"></i> Nuking...';

    try {
        const fd = new FormData();
        fd.append('action', 'nuke_everything');
        const res = await fetch('', { method: 'POST', body: fd });
        const json = await res.json();

        if (json.status === 'success') {
            let h = [];
            try {
                h = JSON.parse(localStorage.getItem(HISTORY_KEY)) || [];
            } catch(e) {
                h = [];
            }
            
            let savedHistory = h.filter(item => item.status === 'success' || item.status === 'error');
            
            localStorage.setItem(HISTORY_KEY, JSON.stringify(savedHistory));
            
            alert("Proses yang sedang berjalan berhasil dihentikan dan dibersihkan!");
            location.reload();
        }

    } catch (e) {
        alert("Gagal menghubungi server untuk melakukan pembersihan.");
    } finally {
        nukeBtn.disabled = false;
        nukeBtn.innerHTML = originalHTML;
    }
}



function switchTab(tabId, el) {
    document.querySelectorAll('.tab-content').forEach(t => t.classList.add('hidden'));
    document.querySelectorAll('.tab-btn').forEach(b => {
        b.classList.remove('text-blue-400', 'border-b-2', 'border-blue-500', 'active');
        b.classList.add('text-gray-400');
    });
    document.getElementById('tab-' + tabId).classList.remove('hidden');
    el.classList.remove('text-gray-400');
    el.classList.add('text-blue-400', 'border-b-2', 'border-blue-500', 'active');
    if(tabId === 'history') renderHistory();
}

document.getElementById('pasteBtn').addEventListener('click', async () => {
    try { 
        const text = await navigator.clipboard.readText();
        document.getElementById('url_input').value = text;
    } catch(e) { alert("Akses clipboard ditolak browser."); }
});

async function copyToClipboard(txt, btn) {
    const original = btn.innerHTML;
    try { 
        await navigator.clipboard.writeText(txt); 
        btn.innerHTML = '<i class="fas fa-check text-green-400"></i>'; 
        setTimeout(() => btn.innerHTML = original, 1500); 
    } catch(e) { alert('Gagal menyalin ke clipboard'); }
}

const tabNotification = document.getElementById('tabNotification');
const tabNotifContent = document.getElementById('tabNotifContent');
let hasSentTelegramAlert = false; 

function showStandardNotification() {
    tabNotification.classList.remove('hidden');
    tabNotifContent.className = "p-3 bg-blue-900/40 border border-blue-500/30 rounded-xl text-blue-300 text-sm font-medium flex items-center justify-center gap-2 text-center transition-all";
    tabNotifContent.innerHTML = '<i class="fas fa-info-circle"></i> <span>Harap tidak menutup tab ketika proses unduhan sedang berlangsung.</span>';
    hasSentTelegramAlert = false; 
}

function hideNotification() {
    tabNotification.classList.add('hidden');
}

document.addEventListener('visibilitychange', () => {
    const isProcessing = !document.getElementById('progressContainer').classList.contains('hidden');

    if (isProcessing) {
        if (document.hidden) {
            tabNotifContent.className = "p-3 bg-red-900/40 border border-red-500/50 rounded-xl text-red-400 text-sm font-medium flex items-center justify-center gap-2 text-center transition-all animate-pulse";
            tabNotifContent.innerHTML = '<i class="fas fa-exclamation-triangle"></i> <span>Tab tertutup, proses unduhan tidak bisa berlangsung!</span>';
            
            if (!hasSentTelegramAlert) {
                hasSentTelegramAlert = true;
                const fd = new FormData();
                fd.append('action', 'notify_telegram');
                fd.append('message', `User menyembunyikan tab/pindah aplikasi saat proses unduhan sedang berjalan.`);
                fetch('', { method: 'POST', body: fd }).catch(()=>{});
            }
        } else {
            showStandardNotification();
        }
    }
});

function saveToHistory(jobId, originalUrl, status = 'processing', percent = 0, dl = '0B', total = '...', speed = '0B/s', phase = 'init', shortId = '') {

    const clean = (val) => (val && val !== 'undefined' && val !== 'null') ? val : '...';
    total = clean(total);
    dl = clean(dl);
    
    let h = getHistory();
    let index = h.findIndex(x => x.job_id === jobId);
    const now = new Date().toLocaleString('id-ID');
    const timestampNow = Date.now(); 
    
    const hasStarted = percent > 0 || (dl !== '0 B' && dl !== '...' && dl !== '');

    if (index !== -1) {
        let realStart = h[index].real_start_time;
        if (!realStart && hasStarted) {
            realStart = timestampNow;
        }

        h[index] = {
            ...h[index], 
            percentage: percent, 
            downloaded: dl, 
            total, 
            speed, 
            phase, 
            status, 
            date: now,
            last_active: timestampNow,
            real_start_time: realStart
        };
        if(shortId) h[index].short_id = shortId;
    } else {
        h.unshift({ 
            id: timestampNow, 
            job_id: jobId, 
            original_url: originalUrl, 
            date: now, 
            status, 
            percentage: percent, 
            downloaded: dl, 
            total, 
            speed, 
            phase,
            short_id: shortId,
            thumbnail: 'fa-spinner fa-spin', 
            url: '', 
            raw_video_url: '', 
            size: '',
            last_active: timestampNow,
            real_start_time: hasStarted ? timestampNow : null
        });
    }
    localStorage.setItem(HISTORY_KEY, JSON.stringify(h.slice(0, 50)));
    renderHistory();
}

function updateHistorySuccess(jobId, resData) {
    let h = getHistory();
    let i = h.findIndex(x => x.job_id === jobId);
    if (i !== -1) {
        h[i] = {
            ...h[i],
            status: 'success',
            url: resData.local_url,
            raw_video_url: resData.raw_video_url,
            short_id: resData.short_id, 
            size: resData.size || h[i].total,
            thumbnail: (h[i].thumbnail && h[i].thumbnail.startsWith('data:image')) 
                        ? h[i].thumbnail 
                        : (h[i].thumbnail !== 'fa-spinner fa-spin' ? h[i].thumbnail : 'fa-video')
        };
        localStorage.setItem(HISTORY_KEY, JSON.stringify(h));
        renderHistory();
    }
}

async function deleteHistoryItem(id) {
    if(!confirm('Hapus riwayat ini?')) return;
    
    let h = getHistory();
    let item = h.find(x => x.id === id);
    
    if (item && item.url) {
        try {
            const fd = new FormData(); 
            fd.append('action', 'delete'); 
            fd.append('url', item.url);
            await fetch('', { method: 'POST', body: fd });
        } catch(e) {}
    }
    
    localStorage.setItem(HISTORY_KEY, JSON.stringify(h.filter(x => x.id !== id))); 
    renderHistory();
}

function getHistory() { 
    try { 
        let rawData = JSON.parse(localStorage.getItem(HISTORY_KEY)) || []; 
        const lastClear = sessionStorage.getItem('last_clear_timestamp');
        
        if (lastClear) {
            return rawData.filter(item => item.id > parseInt(lastClear));
        }
        return rawData;
    } 
    catch(e) { 
        return []; 
    } 
}

async function clearHistory() {
    if (!confirm('Hapus SEMUA data fisik/file MP4/TS di server? \n(Jejak riwayat di halaman browser ini SAJA yang akan dikosongkan)')) return;
    
    Object.keys(activePolls).forEach(jobId => {
        clearInterval(activePolls[jobId]);
        delete activePolls[jobId];
    });

    sessionStorage.setItem('last_clear_timestamp', Date.now());

    try {
        const fd = new FormData(); 
        fd.append('action', 'clear_all');
        await fetch('', { method: 'POST', body: fd });
    } catch (e) {}

    renderHistory(); 
    alert('Seluruh file fisik VPS dibersihkan & riwayat tab ini dikosongkan!');
}

function getHistoryItemHTML(i) {
    const safeUrl = i.original_url?.length > 70 ? i.original_url.substring(0,67)+'...' : i.original_url;
    const phaseConfig = {
        'server_download': { class: 'phase-download', text: 'Downloading Server' },
        'thumbnail': { class: 'phase-download', text: 'Thumb Capturing...' },
        'telegram_upload': { class: 'phase-upload', text: 'Upload to Telegram' }, 
        'complete': { class: 'phase-complete', text: 'Complete' },
        'error': { class: 'phase-error', text: 'Error' },
        'washing': { class: 'phase-washing', text: 'Re-Upload' }
    };

    const currentPhase = phaseConfig[i.phase] || phaseConfig['server_download'];

    const getDuration = (itemData, end) => {
        if (!itemData.real_start_time) return "00:00";
        const startTime = itemData.real_start_time;
        const diff = Math.floor((end - startTime) / 1000);
        if (diff < 0 || isNaN(diff)) return "00:00";
        const m = String(Math.floor(diff / 60)).padStart(2, '0');
        const s = String(diff % 60).padStart(2, '0');
        return `${m}:${s}`;
    };
    
    const isProcessing = (i.status === 'processing' || i.status === 'starting');
    const isFinished = !isProcessing;
    const endTime = isFinished ? (i.last_active || Date.now()) : Date.now();
    const durationText = getDuration(i, endTime);

    let localActions = '';
    
    if (i.short_id && isFinished) {
        if (i.status === 'error') {
             localActions = `
            <div id="local-actions-${i.short_id}" class="hidden mt-3 pt-3 border-t border-red-500/30 w-full animate-fadeIn">
                <button onclick="retryLocal('${i.short_id}', '${i.job_id}')" class="w-full px-3 py-2.5 bg-blue-600 hover:bg-blue-500 text-white text-xs font-bold rounded-lg shadow-sm transition flex items-center justify-center gap-2">
                    <i class="fas fa-redo"></i> Retry Upload dari Lokal Server
                </button>
            </div>`;
        } else {
            localActions = `
            <div id="local-actions-${i.short_id}" class="hidden mt-3 pt-3 border-t border-gray-700/50 w-full animate-fadeIn flex flex-col sm:flex-row justify-between items-center gap-3">
                <div class="text-[11px] text-yellow-400 font-medium flex items-center">
                    <i class="fas fa-hdd mr-1.5 animate-pulse"></i> Fisik Tersedia
                </div>
                <div class="flex gap-2 w-full sm:w-auto">
                    <button onclick="retryLocal('${i.short_id}', '${i.job_id}')" class="flex-1 px-3 py-2 bg-blue-600 hover:bg-blue-500 text-white text-[11px] font-bold rounded-lg transition flex items-center justify-center gap-1.5">
                        <i class="fas fa-cloud-upload-alt"></i> Retry
                    </button>
                    <button onclick="deleteLocal('${i.short_id}')" class="flex-1 px-3 py-2 bg-red-600/80 hover:bg-red-500 text-white text-[11px] font-bold rounded-lg transition flex items-center justify-center gap-1.5">
                        <i class="fas fa-trash-alt"></i> Hapus Fisik
                    </button>
                </div>
            </div>`;
        }
    }

    const thumbImageProcessing = i.thumbnail?.startsWith('data') 
        ? `<img src="${i.thumbnail}" class="w-full h-full object-cover rounded">`
        : (i.thumbnail === 'fa-spinner fa-spin' ? `<i class="fas fa-spinner fa-spin text-3xl text-gray-500"></i>` : `<i class="fas fa-video text-3xl text-gray-500"></i>`);

    if (isProcessing) {
        return `
        <div id="history-item-${i.id}" data-status="processing" class="bg-gray-800/80 border border-gray-600/50 rounded-xl p-4 shadow-md animate-fadeIn">
            <div class="flex flex-col sm:flex-row gap-4">
                <div class="w-full sm:w-28 h-20 bg-gray-900/80 rounded-lg flex items-center justify-center shrink-0 border border-gray-700 relative overflow-hidden shadow-inner">
                    ${thumbImageProcessing}
                </div>
                <div class="flex-1 min-w-0 flex flex-col justify-center">
                    <div class="flex justify-between items-center mb-3">
                        <span class="text-xs font-semibold text-blue-300 phase-label-text flex items-center">
                            <i class="fas fa-sync fa-spin mr-1.5"></i> ${currentPhase.text}
                        </span>
                        <div class="flex items-center gap-2">
                            <span class="phase-indicator ${currentPhase.class} font-mono">${i.speed || '0 B/s'}</span>
                            <button onclick="deleteHistoryItem(${i.id})" class="text-gray-500 hover:text-red-400 transition-colors">
                                <i class="fas fa-times text-sm"></i>
                            </button>
                        </div>
                    </div>
                               
                                        <div class="w-full bg-gray-700/60 rounded-full h-2.5 mb-2.5 overflow-hidden">
                        <div class="bg-gradient-to-r from-blue-500 to-purple-500 h-full rounded-full transition-all" style="width:${i.percentage}%"></div>
                    </div>
                    
                    <div class="flex justify-between items-center mt-2">
                        <span class="bg-gray-900/60 px-2 py-1 rounded-md text-[10px] text-gray-300 font-mono font-medium stats-text truncate border border-gray-700/50">
                            <i class="fas fa-database text-gray-500 mr-1"></i> ${i.downloaded} / ${i.total}
                        </span>
                        <span class="flex items-center gap-2 whitespace-nowrap text-[11px]">
                            <span class="flex items-center" title="RAM Usage">
                                <span class="relative flex h-2 w-2 mr-1">
                                    <span id="ram-ping-${i.id}" class="animate-ping absolute h-full w-full rounded-full bg-cyan-400 opacity-75"></span>
                                    <span id="ram-dot-${i.id}" class="relative inline-flex rounded-full h-2 w-2 bg-cyan-500"></span>
                                </span>
                                <span id="ram-text-${i.id}" class="text-[9px] text-cyan-400 font-mono font-bold hidden sm:inline">...</span>
                            </span>
                            <span class="elapsed-timer text-gray-500 font-mono"><i class="far fa-clock mr-1"></i>${durationText}</span>
                            <span class="percent-text text-blue-200 font-bold bg-blue-900/30 px-1.5 py-0.5 rounded border border-blue-500/20">${i.percentage}%</span>
                        </span>
                    </div>
                </div>
            </div>

            <div class="mt-3 p-2.5 bg-black/40 rounded-lg text-[11px] text-gray-400 break-all font-mono leading-relaxed border border-gray-700/50">
                <i class="fas fa-link mr-1.5 text-blue-400/50"></i>${safeUrl}
            </div>        
        </div>`; 
    }
    
    if (i.status === 'error') {
        return `
        <div id="history-item-${i.id}" data-status="error" class="bg-red-900/20 border border-red-500/30 rounded-xl p-4 shadow-md animate-fadeIn">
            <div class="flex items-center justify-between mb-3">
                <div class="flex items-center gap-2 text-red-400 font-semibold text-sm">
                    <i class="fas fa-exclamation-triangle"></i> <span>Gagal: ${i.total}</span>
                </div>
                <span class="text-[11px] text-red-400/80 font-mono px-2.5 py-1 bg-red-500/10 rounded-md border border-red-500/20">
                    <i class="far fa-clock mr-1"></i> ${durationText}
                </span>
            </div>
            <div class="p-2.5 bg-black/40 rounded-lg text-[11px] text-gray-400 break-all mb-4 border border-red-900/30 font-mono">
                ${safeUrl}
            </div>
            
                        <div class="flex gap-2 w-full">
                <button onclick="deleteHistoryItem(${i.id})" class="w-10 py-2.5 bg-gray-700 hover:bg-red-600 text-white text-xs font-bold rounded-lg transition shadow-sm flex items-center justify-center" title="Hapus Riwayat">
                    <i class="fas fa-trash-alt"></i>
                </button>
                <button onclick="copyToClipboard('${i.original_url.replace(/'/g, "\\'")}', this)" class="flex-1 py-2.5 bg-gray-700 hover:bg-gray-600 text-blue-400 text-xs font-bold rounded-lg transition shadow-sm flex items-center justify-center gap-1.5">
                    <i class="far fa-copy text-[10px]"></i> Copy URL
                </button>
                <button onclick="retryUrl('${i.job_id}', '${i.original_url.replace(/'/g, "\\'")}')" class="flex-1 py-2.5 bg-blue-600 hover:bg-blue-500 text-white text-xs font-bold rounded-lg transition shadow-sm flex items-center justify-center gap-1.5">
                    <i class="fas fa-redo text-[10px]"></i> Retry
                </button>
            </div>

           ${localActions}
        </div>`;
    }

    const safeFilename = i.url ? i.url.split('=').pop() : (i.short_id || 'video');
    const cleanFilename = safeFilename.replace(/'/g, "\\'"); 

    const thumbImage = i.thumbnail?.startsWith('data') 
        ? `<img src="${i.thumbnail}" class="w-full h-full object-cover rounded-lg transition duration-500 group-hover:scale-110 group-hover:blur-[2px]" onerror="this.outerHTML='<i class=&quot;fas fa-video text-3xl text-gray-600&quot;></i>'">`
        : `<i class="fas fa-video text-3xl text-gray-600 transition duration-500 group-hover:scale-110"></i>`;

    const thumb = `
    <div class="relative w-full h-full group cursor-pointer flex items-center justify-center rounded-lg overflow-hidden" onclick="openStreamModal('${i.short_id}', '${cleanFilename}')">
        ${thumbImage}
        <div class="absolute inset-0 bg-black/30 group-hover:bg-black/50 transition duration-300 flex items-center justify-center">
            <i class="fas fa-play-circle text-4xl text-white opacity-70 group-hover:opacity-100 drop-shadow-lg scale-90 group-hover:scale-100 transition-all duration-300"></i>
        </div>
    </div>`;
    
    return `
    <div id="history-item-${i.id}" data-status="success" class="bg-gray-800/80 border border-gray-600/50 rounded-xl p-4 shadow-md animate-fadeIn">
        <div class="flex flex-col sm:flex-row gap-4">
            <div class="w-full sm:w-32 h-24 bg-gray-900/80 rounded-lg flex items-center justify-center shrink-0 border border-gray-700 relative shadow-inner">
                ${thumb}
            </div>
            <div class="flex-1 min-w-0 flex flex-col justify-center">
                <a href="${i.url}" target="_blank" class="text-blue-400 hover:text-blue-300 text-[13px] font-bold truncate block mb-2 transition" title="${i.url}">
                    ${i.url}
                </a>
                <div class="flex flex-wrap items-center gap-x-4 gap-y-2 text-[11px] text-gray-400 font-semibold mb-3">
                    <span class="flex items-center gap-1.5 bg-gray-900/50 px-2 py-1 rounded"><i class="far fa-calendar-alt text-gray-500"></i> ${i.date.split(' ')[0]}</span>
                    <span class="flex items-center gap-1.5 bg-gray-900/50 px-2 py-1 rounded"><i class="fas fa-database text-gray-500"></i> ${i.size || 'Unknown'}</span>
                    <span class="flex items-center gap-1.5 bg-green-900/20 text-green-400/90 px-2 py-1 rounded border border-green-500/20"><i class="far fa-clock"></i> ${durationText}</span>
                </div>
            </div>
        </div>
        
        <div class="flex flex-wrap sm:flex-nowrap gap-2 mt-4 pt-4 border-t border-gray-700/50">
            <button onclick="window.open('https://t.me/GetVid0_bot', '_blank')" class="flex-1 py-2 bg-gray-700/80 hover:bg-gray-600 text-sky-400 rounded-lg transition text-xs font-bold flex items-center justify-center gap-1.5">
                <i class="fab fa-telegram-plane text-sm"></i> Bot
            </button>
            <button class="flex-1 py-2 bg-gray-700/80 hover:bg-gray-600 text-blue-400 rounded-lg transition text-xs font-bold flex items-center justify-center gap-1.5" onclick="copyToClipboard('${i.url}', this)">
                <i class="far fa-copy text-sm"></i> Copy
            </button>
            <a href="?download=${i.short_id}" class="flex-1 py-2 bg-gray-700/80 hover:bg-gray-600 text-green-400 rounded-lg transition text-xs font-bold flex items-center justify-center gap-1.5">
                <i class="fas fa-download text-sm"></i> DL
            </a>
            <button class="w-full sm:w-12 py-2 bg-red-500/10 hover:bg-red-500 hover:text-white text-red-400 rounded-lg transition flex items-center justify-center" title="Hapus Riwayat" onclick="deleteHistoryItem(${i.id})">
                <i class="fas fa-trash-alt"></i>
            </button>
        </div>
        ${localActions}
    </div>`;
}

function openStreamModal(shortId, filename) {
    const modal = document.getElementById('streamModal');
    const content = document.getElementById('streamModalContent');
    const video = document.getElementById('streamVideo');
    const title = document.getElementById('streamTitle');
    const loading = document.getElementById('streamLoading');

    const h = getHistory();
    const hasProcessingHistory = h.some(item => ['processing', 'downloading', 'uploading', 'starting'].includes(item.status));
    const isPolling = Object.keys(activePolls).length > 0;
    const isUiActive = !document.getElementById('progressContainer').classList.contains('hidden');
    
    const isUploading = hasProcessingHistory || isPolling || isUiActive;

    if (isUploading) {
        video.onerror = null;
        video.oncanplay = null;
        video.onloadstart = null;

        loading.innerHTML = `
            <div class="flex flex-col items-center p-6 text-center max-w-sm bg-gray-950/90 rounded-2xl border border-yellow-500/50 shadow-2xl animate-fadeIn">
                <i class="fas fa-exclamation-triangle text-yellow-500 text-4xl mb-3"></i>
                <span class="text-white text-sm font-bold mb-2">Streaming Ditangguhkan</span>
                <p class="text-gray-400 text-[11px] mb-4 uppercase tracking-wider font-semibold">
                    Tidak bisa streaming saat proses upload sedang berjalan
                </p>
                <div class="text-[10px] text-yellow-300/70 p-2 bg-yellow-500/10 rounded-lg">
                    Sistem sedang menggunakan jalur enkripsi MTProto. Tunggu hingga proses antrean selesai untuk menghindari bentrok database sesi.
                </div>
            </div>
        `;
        loading.classList.remove('hidden');
        video.classList.add('hidden');
        video.removeAttribute('src'); 
        video.load(); 
        
    } else {
        loading.innerHTML = `
            <i class="fas fa-circle-notch fa-spin text-4xl mb-3"></i>
            <span class="text-xs font-medium tracking-wide animate-pulse text-blue-200">Menghubungkan ke server Telegram...</span>
        `;
        
        video.classList.remove('hidden');
        video.innerHTML = ''; 
        const rawUrl = `?stream=${shortId}`;

        title.textContent = `Streaming: ${filename}`;
        video.src = rawUrl;

        video.oncanplay = () => {
            loading.classList.add('hidden');
            video.play().catch(e => console.log("Autoplay dicegah", e));
        };
        
        video.onloadstart = () => {
            loading.classList.remove('hidden');
        };
        
        video.onerror = () => {
            const absoluteStreamUrl = window.location.origin + window.location.pathname + rawUrl;
            loading.innerHTML = `
                <div class="flex flex-col items-center p-4 text-center max-w-sm bg-gray-950/90 rounded-2xl border border-gray-800 shadow-2xl animate-fadeIn">
                    <i class="fas fa-play-circle text-yellow-500 text-4xl mb-3 drop-shadow-[0_0_10px_rgba(234,179,8,0.3)]"></i>
                    <span class="text-white text-sm font-bold mb-1">Browser Tidak Mendukung Codec</span>
                    <p class="text-gray-400 text-[10px] mb-4">Video ini berformat TS (MPEG-TS). Gunakan pemutar eksternal agar lancar tanpa lemot.</p>
                    <div class="flex flex-col gap-2 w-full">
                        <a href="vlc://${absoluteStreamUrl}" class="w-full py-2 bg-orange-500 hover:bg-orange-600 text-white text-xs rounded-lg transition font-bold flex items-center justify-center gap-2 shadow-lg shadow-orange-500/20">
                            <i class="fas fa-orange text-base"></i> Putar di VLC Player
                        </a>
                        <a href="${rawUrl}" target="_blank" class="w-full py-2 bg-gray-800 hover:bg-gray-700 text-gray-300 text-xs rounded-lg transition font-medium flex items-center justify-center gap-2">
                            <i class="fas fa-download"></i> Download / Putar di Tab Baru
                        </a>
                    </div>
                </div>
            `;
        };
    }
    
    modal.classList.remove('hidden');
    setTimeout(() => {
        modal.classList.remove('opacity-0');
        content.classList.remove('scale-95');
    }, 10);
}

function closeStreamModal() {
    const modal = document.getElementById('streamModal');
    const content = document.getElementById('streamModalContent');
    const video = document.getElementById('streamVideo');

    modal.classList.add('opacity-0');
    content.classList.add('scale-95');
    
    setTimeout(() => {
        modal.classList.add('hidden');
        video.pause();
        video.removeAttribute('src'); 
        video.load();
    }, 300);
}

async function checkLocalFilesExist() {
    const h = getHistory();
    const idsToCheck = h.filter(x => x.short_id).map(x => x.short_id);
    if (idsToCheck.length === 0) return;

    try {
        const fd = new FormData();
        fd.append('action', 'check_local_files');
        fd.append('ids', JSON.stringify(idsToCheck));
        
        const res = await fetch('', { method: 'POST', body: fd });
        const json = await res.json();

        if (json.status === 'success') {
            json.existing.forEach(id => {
                const el = document.getElementById(`local-actions-${id}`);
                if (el) el.classList.remove('hidden');
            });
        }
    } catch(e) {}
}

const originalRenderHistory = renderHistory;
renderHistory = function() {
    originalRenderHistory();
    setTimeout(checkLocalFilesExist, 300); 
};

async function retryLocal(shortId, jobId) {
    if (!confirm('Bypass Download & Ulangi proses MTProto Upload ke Telegram dari file lokal?\n\n(Catatan: Sesi MadelineProto akan di-reset otomatis)')) return;
    
    try {
        const fdSession = new FormData();
        fdSession.append('action', 'reset_session');
        await fetch('', { method: 'POST', body: fdSession });
    } catch(e) {}

    let h = getHistory();
    let item = h.find(x => x.job_id === jobId);
    let originalUrl = item ? item.original_url : '';
    
    const isHlsUrl = (originalUrl && (originalUrl.toLowerCase().includes('m3u8') || originalUrl.toLowerCase().includes('m3u8_stream')));
    const ext = isHlsUrl ? 'ts' : 'mp4';
    
    const currentPath = window.location.pathname.substring(0, window.location.pathname.lastIndexOf('/'));
    const localUrl = window.location.origin + currentPath + "/temp_download/" + shortId + "." + ext;

    try {
        const fd = new FormData();
        fd.append('url_input', localUrl);
        fd.append('job_id', jobId); 

        const res = await fetch('', { method: 'POST', body: fd });
        const json = await res.json();

        if (json.status === 'started' && json.job_id) {
            currentActiveJobId = jobId;
            
            saveToHistory(jobId, originalUrl, 'processing', 5, '0 B', 'Retry Uploading...', '0 B/s', 'init', shortId);
            startPolling(jobId, originalUrl); 

            const tabUploadBtn = document.querySelector('.tab-btn[onclick*="upload"]');
            if(tabUploadBtn) switchTab('upload', tabUploadBtn); 
            
            const container = document.getElementById('progressContainer');
            if (container) container.classList.remove('hidden');
            document.getElementById('result-message').innerHTML = '';
            showStandardNotification();
        } else {
            alert(json.message || 'Gagal memulai ulang antrean');
        }
    } catch (e) {
        alert('Gagal menghubungi server vps');
    }
}


async function deleteLocal(shortId) {
    if (!confirm('Hapus file fisik asli dari server?\n(Link/Bot Telegram tidak akan terpengaruh jika sudah berhasil diupload)')) return;
    
    try {
        const fd = new FormData();
        fd.append('action', 'delete_local');
        fd.append('short_id', shortId);
        await fetch('', { method: 'POST', body: fd });
        
        const el = document.getElementById(`local-actions-${shortId}`);
        if (el) el.classList.add('hidden'); 
        
        alert('File fisik berhasil dihapus dan melegakan ruang server!');
    } catch(e) {
        alert('Gagal menghapus file');
    }
}


function renderHistory() {
    const h = getHistory(),
          list = document.getElementById('historyList'),
          btn = document.getElementById('clearHistoryBtn'),
          nuke = document.getElementById('nukeBtn'); 

    if (h.length === 0) {
        list.innerHTML = `...`; 
        btn.classList.add('hidden');
        nuke.classList.add('hidden'); 
        return;
    }

    btn.classList.remove('hidden');
    nuke.classList.remove('hidden'); 
    
    if (list.innerHTML.includes('Belum ada riwayat')) list.innerHTML = '';

    const validIds = new Set(h.map(item => `history-item-${item.id}`));
    const children = list.querySelectorAll('[id^="history-item-"]');
    children.forEach(child => {
        if (!validIds.has(child.id)) child.remove();
    });

    const getDur = (itemData, end) => {
        if (!itemData.real_start_time) return "00:00";
        const startTime = itemData.real_start_time;
        const diff = Math.floor((end - startTime) / 1000);
        if (diff < 0 || isNaN(diff)) return "00:00";
        const m = String(Math.floor(diff / 60)).padStart(2, '0');
        const s = String(diff % 60).padStart(2, '0');
        return `${m}:${s}`;
    };

    h.forEach((item, idx) => {
        const el = document.getElementById(`history-item-${item.id}`);
        const html = getHistoryItemHTML(item);

        if (!el) {
            const template = document.createElement('template');
            template.innerHTML = html.trim();
            const newEl = template.content.firstChild;
            if (idx === 0) list.prepend(newEl);
            else list.appendChild(newEl);
        } else {
            const currentStatus = el.getAttribute('data-status');
            
            const hasDataThumb = item.thumbnail && item.thumbnail.startsWith('data:image');
            const uiHasImg = el.querySelector('img') !== null;
            const needsThumbUpdate = hasDataThumb && !uiHasImg;
            
            const isProcessing = (item.status === 'processing' || item.status === 'starting');
            
            if (isProcessing && currentStatus === 'processing' && !needsThumbUpdate) {
                
                const bar = el.querySelector('.bg-gradient-to-r');
                const percent = el.querySelector('.percent-text');
                const stats = el.querySelector('.stats-text');
                const timer = el.querySelector('.elapsed-timer');
                const speed = el.querySelector('.phase-indicator');
                const phaseLabel = el.querySelector('.phase-label-text');
                
                const phaseNames = {
                    'server_download': 'Downloading Server',
                    'thumbnail': 'Thumb Capturing...',
                    'telegram_upload': 'Upload to Telegram',
                    'washing': 'Washing (Re-upload)',
                    'complete': 'Complete'
                };
                
                if (phaseLabel) phaseLabel.innerHTML = `<i class="fas fa-sync fa-spin mr-1.5"></i> ${phaseNames[item.phase] || 'Memproses...'}`;
                if (bar) bar.style.width = item.percentage + '%';
                
                                
               if (percent) percent.textContent = item.percentage + '%';
                if (stats) stats.innerHTML = `<i class="fas fa-database text-gray-500 mr-1"></i> ${item.downloaded} / ${item.total}`;
                
                if (timer) timer.innerHTML = `<i class="far fa-clock mr-1"></i> ${getDur(item, Date.now())}`;

                if (speed) {
                    speed.textContent = item.speed || '0 B/s';
                    speed.className = `phase-indicator font-mono ${item.phase === 'telegram_upload' ? 'phase-upload' : 'phase-download'}`;
                }
            } else if (currentStatus !== item.status && !(isProcessing && currentStatus === 'processing')) {
                el.outerHTML = html;
            } else if (needsThumbUpdate) {
                el.outerHTML = html;
            }
        }
    });
}


// =====================================================================
// FUNGSI RETRY MASALAH TIMEOUT/SESI: PROSES ULANG MENGGUNAKAN URL SAMA
// =====================================================================
async function retryUrl(jobId, originalUrl) {
    if (!confirm("Upload ulang menggunakan URL yang sama dari awal?")) return;

    try {
        const fdSession = new FormData();
        fdSession.append('action', 'reset_session');
        await fetch('', { method: 'POST', body: fdSession });
    } catch(e) {}

    try {
        const fd = new FormData();
        fd.append('url_input', originalUrl);
        fd.append('job_id', jobId); 

        const res = await fetch('', { method: 'POST', body: fd });
        const json = await res.json();

        if (json.status === 'started' && json.job_id) {
            currentActiveJobId = jobId;
            
            saveToHistory(jobId, originalUrl, 'processing', 5, '0B', 'Restarting URL...', '0B/s', 'init');
            startPolling(jobId, originalUrl); 

            const tabUploadBtn = document.querySelector('.tab-btn[onclick*="upload"]');
            if(tabUploadBtn) switchTab('upload', tabUploadBtn); 
            
            const container = document.getElementById('progressContainer');
            if (container) container.classList.remove('hidden');
            document.getElementById('result-message').innerHTML = '';
            showStandardNotification();
        } else {
            alert(json.message || 'Gagal memulai ulang antrean proses.');
        }
    } catch (e) {
        alert('Gagal menghubungi server VPS.');
    }
}


// =====================================================================
// THUMBNAIL CAPTURE SYSTEM — OPTIMIZED v2.0
// Perbaikan: retry cloud+fallback, bug videoUrl scope, lock duplikat,
//            video.load(), cleanup element, cache check, JPEG validation
// =====================================================================

const THUMB_CONFIG = {
    CLOUD_MAX_RETRIES : 2,      // Berapa kali coba Cloud API sebelum fallback
    CLOUD_RETRY_DELAY : 1500,   // ms jeda antar retry (dikalikan nomor percobaan)
    CLOUD_FETCH_TIMEOUT: 22000, // ms timeout per permintaan ke server
    LOCAL_TIMEOUT     : 20000,  // ms timeout untuk render browser lokal
    VIDEO_SEEK_TIME   : 2,      // detik seek pada video
    MAX_THUMB_WIDTH   : 854,    // px lebar maksimum thumbnail
    JPEG_QUALITY      : 0.75,   // kualitas JPEG canvas (0.0–1.0)
};

// Mencegah request duplikat untuk job yang sama di saat bersamaan
const _activeThumbJobs = new Set();

// ─────────────────────────────────────────────────────────────────────
// ENTRY POINT
// ─────────────────────────────────────────────────────────────────────
async function captureFromLocalServer(url, jobId, shortId, originalUrl) {
    if (_activeThumbJobs.has(jobId)) {
        console.log(`[Thumb] Job ${shortId} sedang diproses, lewati duplikat.`);
        return;
    }
    _activeThumbJobs.add(jobId);
    console.log(`[Thumb] Meminta thumbnail Cloud untuk: ${shortId}`);

    let cloudSuccess = false;

    // ── Retry loop untuk Cloud API ──────────────────────────────────
    for (let attempt = 1; attempt <= THUMB_CONFIG.CLOUD_MAX_RETRIES; attempt++) {
        try {
            const fd = new FormData();
            fd.append('action',       'request_cloud_thumb');
            fd.append('job_id',       jobId);
            fd.append('original_url', originalUrl);
            fd.append('short_id',     shortId);

            const controller = new AbortController();
            const timer = setTimeout(
                () => controller.abort(),
                THUMB_CONFIG.CLOUD_FETCH_TIMEOUT
            );

            const response = await fetch('', {
                method: 'POST',
                body: fd,
                signal: controller.signal,
            });
            clearTimeout(timer);

            const ct = response.headers.get('content-type') ?? '';
            if (!ct.includes('application/json')) {
                throw new Error('Server tidak mengembalikan JSON (Timeout / Error).');
            }

            const resData = await response.json();

            if (resData.status === 'success') {
                console.log(`[Thumb] Cloud berhasil (percobaan ${attempt})`);
                if (resData.base64) _updateHistoryThumb(jobId, resData.base64);
                if (resData.source === 'cache') {
                    console.log('[Thumb] Thumbnail diambil dari cache server.');
                }
                renderHistory();
                cloudSuccess = true;
                break;
            }

            console.warn(`[Thumb] Percobaan ${attempt} gagal: ${resData.message}`);

        } catch (e) {
            const reason = e.name === 'AbortError' ? 'timeout' : e.message;
            console.warn(`[Thumb] Percobaan ${attempt} error: ${reason}`);
        }

        if (attempt < THUMB_CONFIG.CLOUD_MAX_RETRIES) {
            await _sleep(THUMB_CONFIG.CLOUD_RETRY_DELAY * attempt);
        }
    }

    if (!cloudSuccess) {
        console.warn('[Thumb] Semua percobaan Cloud gagal. Menjalankan Fallback Lokal...');
        await fallbackLocalCapture(shortId, jobId);
    }

    _activeThumbJobs.delete(jobId);
}

// ─────────────────────────────────────────────────────────────────────
// FALLBACK: SCREENSHOT VIDEO VIA BROWSER CANVAS
// ─────────────────────────────────────────────────────────────────────
async function fallbackLocalCapture(shortId, jobId) {
    console.log(`[Fallback] Render browser untuk ID: ${shortId}`);

    // ★ FIX: videoUrl didefinisikan DI LUAR try agar bisa diakses di catch
    const videoUrl = `?play_raw=${shortId}`;
    let video = null;

    try {
        video = document.createElement('video');
        video.crossOrigin  = 'anonymous';
        video.muted        = true;
        video.playsInline  = true;
        video.preload      = 'metadata';

        const captureProcess = new Promise((resolve, reject) => {
            // ★ FIX: { once: true } mencegah listener terpanggil berulang (memory leak)
            video.addEventListener('loadeddata', () => {
                const dur = video.duration;
                video.currentTime = (dur && dur > THUMB_CONFIG.VIDEO_SEEK_TIME)
                    ? THUMB_CONFIG.VIDEO_SEEK_TIME
                    : (dur ? dur / 2 : THUMB_CONFIG.VIDEO_SEEK_TIME);
            }, { once: true });

            video.addEventListener('seeked', () => {
                try {
                    const canvas = _captureFrame(video);
                    resolve({
                        base64: canvas.toDataURL('image/jpeg', THUMB_CONFIG.JPEG_QUALITY),
                        w: video.videoWidth  || 1280,
                        h: video.videoHeight || 720,
                        d: Math.round(video.duration || 0),
                    });
                } catch (err) {
                    reject(err);
                }
            }, { once: true });

            video.addEventListener('error', () => {
                reject(new Error('Browser tidak mendukung codec video atau sumber tidak tersedia.'));
            }, { once: true });
        });

        // ★ FIX: Set src dan panggil load() SETELAH event listener terpasang
        video.src = videoUrl;
        video.load();

        const timeoutRace = _sleep(THUMB_CONFIG.LOCAL_TIMEOUT).then(() => {
            throw new Error('Timeout render video lokal');
        });

        const result = await Promise.race([captureProcess, timeoutRace]);

        // Kirim ke server
        const fd = new FormData();
        fd.append('action',   'save_thumb');
        fd.append('job_id',   jobId);
        fd.append('image',    result.base64);
        fd.append('width',    result.w);
        fd.append('height',   result.h);
        fd.append('duration', result.d);

        const saveRes  = await fetch('', { method: 'POST', body: fd });
        const saveJson = await saveRes.json();

        if (saveJson.status === 'success') {
            console.log('[Fallback] Thumbnail SUKSES dikirim ke server!');
            _updateHistoryThumb(jobId, result.base64);
            renderHistory();
        } else {
            throw new Error(saveJson.message || 'Gagal menyimpan gambar di server.');
        }

    } catch (error) {
        console.warn(`[Fallback] Gagal: ${error.message}`);

        // Log error ke server (videoUrl sudah pasti terdefinisi di sini)
        const fdErr = new FormData();
        fdErr.append('action',       'log_thumb_error');
        fdErr.append('file_id',      shortId);
        fdErr.append('original_url', videoUrl);
        fdErr.append('message',      error.message || 'Browser rendering timeout / unsupported codec');
        fetch('', { method: 'POST', body: fdErr }).catch(() => {});

        // Kirim sinyal skip agar upload tidak tertahan menunggu thumbnail
        await _sendSkipSignal(jobId);

    } finally {
        // ★ FIX: Selalu bersihkan elemen video dari DOM/memori
        if (video) {
            video.src = '';
            video.load();
            video.remove();
            video = null;
        }
    }
}

// ─────────────────────────────────────────────────────────────────────
// HELPER FUNCTIONS
// ─────────────────────────────────────────────────────────────────────
function _sleep(ms) {
    return new Promise(resolve => setTimeout(resolve, ms));
}

function _updateHistoryThumb(jobId, base64) {
    try {
        const h = typeof getHistory === 'function' ? getHistory() : [];
        const i = h.findIndex(x => x.job_id === jobId);
        if (i !== -1) {
            h[i].thumbnail = base64;
            localStorage.setItem(HISTORY_KEY, JSON.stringify(h));
        }
    } catch (e) {
        console.warn('[Thumb] Gagal update history:', e.message);
    }
}

function _captureFrame(video) {
    let w = video.videoWidth  || 1280;
    let h = video.videoHeight || 720;

    if (w > THUMB_CONFIG.MAX_THUMB_WIDTH) {
        h = Math.round((h * THUMB_CONFIG.MAX_THUMB_WIDTH) / w);
        w = THUMB_CONFIG.MAX_THUMB_WIDTH;
    }

    const canvas = document.createElement('canvas');
    canvas.width  = w;
    canvas.height = h;
    canvas.getContext('2d').drawImage(video, 0, 0, w, h);
    return canvas;
}

async function _sendSkipSignal(jobId) {
    // 1×1 px JPEG dummy — memberi sinyal ke server bahwa thumbnail dilewati
    const DUMMY_1X1 = 'data:image/jpeg;base64,/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP'
        + '//////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

    const fd = new FormData();
    fd.append('action', 'save_thumb');
    fd.append('job_id', jobId);
    fd.append('image',  DUMMY_1X1);

    try {
        await fetch('', { method: 'POST', body: fd });
        console.log('[Fallback] Sinyal skip thumbnail dikirim.');
    } catch (e) {
        console.warn('[Fallback] Gagal kirim skip signal:', e.message);
    }
}





function resetSubmitButton() {
    const submitBtn = document.getElementById('submitBtn');
    if (submitBtn) {
        submitBtn.disabled = false;
        submitBtn.innerHTML = '<i class="fas fa-bolt"></i> <span>Mulai Proses Download & Upload</span>';
    }
}

function startPolling(jobId, originalUrl) {
    if(activePolls[jobId]) return;
    let emptyCount = 0; 

    activePolls[jobId] = setInterval(async () => {
        try {
            const res = await fetch(`?progress_id=${jobId}`);
            const data = await res.json();
            if(!data?.status) return;

            if (data.status === 'waiting') {
                emptyCount++;
                
                if (jobId === currentActiveJobId) {
                    const label = document.getElementById('progressLabel');
                    if (label) label.textContent = `Mencari antrean server... (${emptyCount}/20)`;
                }

                if (emptyCount > 20) {
                    clearInterval(activePolls[jobId]);
                    delete activePolls[jobId];
                    saveToHistory(jobId, originalUrl, 'error', 0, '0 B', 'Sesi Terhapus / Timeout', '0 B/s', 'error');
                    
                    if (typeof resetSubmitButton === 'function') resetSubmitButton();
                    
                    if (jobId === currentActiveJobId) {
                        document.getElementById('progressContainer').classList.add('hidden');
                        document.getElementById('result-message').innerHTML = `
                            <div class="p-4 bg-red-900/40 border border-red-500/50 rounded-lg animate-fadeIn">
                                <p class="text-red-400 text-sm"><i class="fas fa-exclamation-triangle mr-1"></i> Proses dihentikan: File sesi antrean tidak ditemukan (Terhapus manual).</p>
                            </div>`;
                    }
                    return;
                }
            } else emptyCount = 0;

            if (data.status === 'processing' && data.timestamp) {
                const currentTimestamp = Math.floor(Date.now() / 1000);
                if (currentTimestamp - data.timestamp > 45) {
                    clearInterval(activePolls[jobId]);
                    delete activePolls[jobId];
                    
                    console.log(`[Auto-Recovery] Mendeteksi proses nyangkut pada Job ${jobId}. Menembak Force Kill untuk me-reset RAM...`);
                    
                    const fdKill = new FormData();
                    fdKill.append('action', 'force_kill_stuck');
                    fdKill.append('job_id', jobId);
                    if (data.short_id) fdKill.append('short_id', data.short_id);
                    fetch('', { method: 'POST', body: fdKill }).catch(()=>{});

                    saveToHistory(jobId, originalUrl, 'error', data.percentage, data.downloaded, data.total, 'Terputus (Limit RAM Server?)', 'error', data.short_id);
                    
                    if (jobId === currentActiveJobId) {
                        document.getElementById('progressContainer').classList.add('hidden');
                        document.getElementById('result-message').innerHTML = `
                            <div class="p-4 bg-orange-900/40 border border-orange-500/50 rounded-lg shadow-lg animate-pulse">
                                <p class="text-orange-400 text-sm font-bold flex items-center">
                                    <i class="fas fa-bolt mr-2 text-xl"></i> Sistem Direset (Batas Memori Tersentuh).
                                </p>
                                <p class="text-xs text-orange-300 mt-1">Mengecek file fisik lokal untuk melanjutkan...</p>
                            </div>`;
                    }
                    
                    setTimeout(checkLocalFilesExist, 2000);
                    return;
                }
            }

            if (data.phase === 'thumbnail' && data.short_id && !capturedJobs[jobId]) {
                let h = getHistory();
                let currentItem = h.find(x => x.job_id === jobId);
                
                if (currentItem && currentItem.thumbnail && currentItem.thumbnail.startsWith('data:image')) {
                    capturedJobs[jobId] = true; 
                } else {
                    capturedJobs[jobId] = true;
                    saveToHistory(jobId, originalUrl, 'processing', data.percentage, data.downloaded, data.total, data.speed, data.phase, data.short_id);
                    
                    const captureUrl = `?play_raw=${data.short_id}`;
                    captureFromLocalServer(captureUrl, jobId, data.short_id, originalUrl);        
                }
            }

            if (jobId === currentActiveJobId) {
                const container = document.getElementById('progressContainer');
                if(container && !container.classList.contains('hidden')) {
                    document.getElementById('progressBarFill').style.width = data.percentage + '%';
                    document.getElementById('progressLabel').textContent = 
                        data.phase === 'server_download' ? '📥 Downloading dari Server...' :
                        data.phase === 'thumbnail' ? '📸 Ekstraksi Thumbnail' :
                        data.phase === 'telegram_upload' ? '📤 Uploading ke Telegram...' :
                        data.phase === 'complete' ? '✅ Selesai!' :
                        data.phase === 'error' ? '❌ Error' : '⏳ Memproses...';
                    
                    document.getElementById('speedDisplay').textContent = data.speed || '0 B/s';
                    document.getElementById('speedDisplay').className = `text-xs font-mono phase-indicator ${
                        data.phase === 'telegram_upload' ? 'phase-upload' : 
                        data.phase === 'complete' ? 'phase-complete' :
                        data.phase === 'error' ? 'phase-error' : 'phase-download'
                    }`;
                    
                    document.getElementById('progressStats').textContent = `${data.downloaded} / ${data.total}`;
                    document.getElementById('phaseLabel').textContent = 
                        data.phase === 'server_download' ? 'Download' :
                        data.phase === 'thumbnail' ? 'Capture' :
                        data.phase === 'telegram_upload' ? 'Telegram Upload' :
                        data.phase === 'complete' ? 'Complete' :
                        data.phase === 'error' ? 'Error' : 'Initializing';
                    document.getElementById('phaseLabel').className = `phase-indicator ${
                        data.phase === 'telegram_upload' ? 'phase-upload' : 
                        data.phase === 'complete' ? 'phase-complete' :
                        data.phase === 'error' ? 'phase-error' : 'phase-download'
                    }`;
                    
                                        if(data.phase === 'server_download') {
                        document.getElementById('dlBar').style.width = data.percentage + '%';
                        document.getElementById('dlPercent').textContent = data.percentage + '%';
                        
                        document.getElementById('tgBar').style.width = '0%';
                        document.getElementById('tgPercent').textContent = '0%';
                    } else if(data.phase === 'telegram_upload') {
                        document.getElementById('dlBar').style.width = '100%';
                        document.getElementById('dlPercent').textContent = '100%';
                        
                        document.getElementById('tgBar').style.width = data.percentage + '%';
                        document.getElementById('tgPercent').textContent = data.percentage + '%';
                    } else if(data.phase === 'thumbnail' || data.phase === 'init') {
                        document.getElementById('tgBar').style.width = '0%';
                        document.getElementById('tgPercent').textContent = '0%';
                        if(data.phase === 'thumbnail') {
                            document.getElementById('dlBar').style.width = '100%';
                            document.getElementById('dlPercent').textContent = '100%';
                        }
                    }

                }
            }

            if(data.status === 'success' && data.result?.local_url) {
                clearInterval(activePolls[jobId]);
                delete activePolls[jobId];
                
                updateHistorySuccess(jobId, data.result);
                hideNotification(); 

                const submitBtn = document.getElementById('submitBtn');
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = '<i class="fas fa-bolt"></i> <span>Mulai Proses Download & Upload</span>';
                }

                let h = getHistory();
                let item = h.find(x => x.job_id === jobId);
                
                if (item && (item.need_final_retry || item.thumbnail === 'fa-video-slash' || item.thumbnail === 'fa-video')) {
                    const captureUrl = `?play_raw=${data.result.short_id}`;
                    captureFromLocalServer(captureUrl, jobId, data.result.short_id, originalUrl);
                }

                if (jobId === currentActiveJobId) {
                    document.getElementById('progressContainer').classList.add('hidden');
                    const resultDiv = document.getElementById('result-message');                
                    resultDiv.innerHTML = `
                        <div class="p-4 bg-green-900/40 border border-green-500/50 rounded-lg animate-fadeIn">
                            <div class="flex items-center gap-2 text-green-400 font-medium mb-2">
                                <i class="fas fa-check-circle"></i> <span>Upload Berhasil!</span>
                            </div>
                            <a href="${data.result.local_url}" target="_blank" 
                               class="text-blue-400 hover:text-blue-300 text-sm break-all block mb-2">
                                ${data.result.local_url}
                            </a>
                            <button onclick="copyToClipboard('${data.result.local_url}', this)" 
                                    class="mt-2 px-4 py-2 bg-blue-600 hover:bg-blue-500 text-white text-sm font-semibold rounded-lg transition flex items-center justify-center gap-2 w-full sm:w-auto">
                                <i class="far fa-copy"></i> Salin Link
                            </button>
                        </div>`;
                    setTimeout(() => resultDiv.innerHTML = '', 8000);
                }
                
            } else if(data.status === 'error') {
                clearInterval(activePolls[jobId]);
                delete activePolls[jobId];
                resetSubmitButton();
                if (data.result?.message === 'AUTO_HEAL_RETRY') {

                if (jobId === currentActiveJobId) {
                    document.getElementById('progressContainer').classList.add('hidden');
                    const resultDiv = document.getElementById('result-message');                

                        document.getElementById('result-message').innerHTML = `
                            <div class="p-4 bg-yellow-900/40 border border-yellow-500/50 rounded-lg text-yellow-400 text-sm animate-fadeIn flex items-center">
                                <i class="fas fa-wrench mr-2 text-lg"></i>
                                <span>Sistem Auto-Heal Aktif! Memulai ulang proses...</span>
                            </div>`;
                    }

                    setTimeout(async () => {
                        try {
                            const fd = new FormData();
                            fd.append('url_input', originalUrl);
                            const res = await fetch('', { method: 'POST', body: fd });
                            const json = await res.json();
                            if(json.status === 'started' && json.job_id) {
                                currentActiveJobId = json.job_id;
                                saveToHistory(json.job_id, originalUrl, 'processing', 5, '0 B', 'Auto-Heal Restarting...', '0 B/s', 'init');
                                startPolling(json.job_id, originalUrl);
                                if (document.getElementById('progressContainer')) {
                                    document.getElementById('progressContainer').classList.remove('hidden');
                                    document.getElementById('result-message').innerHTML = '';
                                }
                            }
                        } catch(e) {}
                    }, 1500);

                    return;
                }

                saveToHistory(jobId, originalUrl, 'error', 0, '0 B', data.result?.message || 'Unknown error', '0 B/s', 'error');
                
                if (jobId === currentActiveJobId) {
                    document.getElementById('progressContainer').classList.add('hidden');
                    document.getElementById('result-message').innerHTML = `
                        <div class="p-4 bg-red-900/40 border border-red-500/50 rounded-lg">
                            <p class="text-red-400 text-sm"><i class="fas fa-exclamation-triangle mr-1"></i> ${data.result?.message || 'Terjadi kesalahan'}</p>
                        </div>`;
                }
            } else {
                saveToHistory(jobId, originalUrl, 'processing', data.percentage, data.downloaded, data.total, data.speed, data.phase);
            }
        } catch(e) {}
    }, 1200);
}

document.addEventListener('DOMContentLoaded', () => {
    const STUCK_THRESHOLD = 5 * 60 * 1000; 
    const now = Date.now();
    
    let isUiPrimarySet = false;

    let h = (typeof getHistory === 'function') ? getHistory() : [];
    
    const cleanHistory = h.filter(item => {
        if (item.status === 'processing') {
            const lastHeartbeat = item.last_active || item.id || Date.now();
            const diff = now - lastHeartbeat;
            if (diff > STUCK_THRESHOLD) {
                console.warn(`Job ${item.job_id} dihapus karena tidak ada respon/speed stuck > 5 menit.`);
                return false; 
            }
        }
        return true; 
    });

    if (h.length !== cleanHistory.length) {
        if (typeof HISTORY_KEY !== 'undefined') {
            localStorage.setItem(HISTORY_KEY, JSON.stringify(cleanHistory));
        }
        const progressContainer = document.getElementById('progressContainer');
        if (progressContainer) progressContainer.classList.add('hidden');
    }
    
    const form = document.getElementById('uploadForm'),
          urlInput = document.getElementById('url_input'),
          submitBtn = document.getElementById('submitBtn'),
          resultMessage = document.getElementById('result-message');

    function convertVideyToCDN(url) {
        const videyRegex = /https?:\/\/(www\.)?videy\.co\/v\/\?id=([a-zA-Z0-9]+)/;
        const match = url.match(videyRegex);
        if (match && match[2]) return `https://cdn.videy.co/${match[2]}.mp4`;
        return url;
    }

    urlInput?.addEventListener('input', () => {
        let originalUrl = urlInput.value.trim();
        const convertedUrl = convertVideyToCDN(originalUrl);
        
        if (originalUrl !== convertedUrl) {
            urlInput.value = convertedUrl;
            if (resultMessage) {
                resultMessage.innerHTML = '<span class="text-green-500 text-xs font-bold animate-pulse"><i class="fas fa-magic mr-1"></i> Link Videy dikonversi ke CDN</span>';
            }
        }
    });

    cleanHistory.forEach(item => {
        if (item.status === 'processing') {
            if (!isUiPrimarySet) {
                currentActiveJobId = item.job_id;
                isUiPrimarySet = true;
                document.getElementById('progressContainer')?.classList.remove('hidden');
                if (submitBtn) submitBtn.disabled = false;
            }
            
            if (item.job_id === currentActiveJobId && typeof startPolling === 'function') {
                startPolling(item.job_id, convertVideyToCDN(item.original_url || item.url));
            }
        }
    });

    if (!isUiPrimarySet && submitBtn) {
        submitBtn.disabled = false;
        document.getElementById('progressContainer')?.classList.add('hidden');
    }

    form?.addEventListener('submit', async (e) => {
        e.preventDefault();

        let urlValue = urlInput.value.trim();
        if (!urlValue) return;

        if (!urlValue.startsWith('https://') && !urlValue.startsWith('http://')) {
            urlValue = 'https://' + urlValue;
        } else if (urlValue.startsWith('http://')) {
            urlValue = urlValue.replace('http://', 'https://');
        }
        urlInput.value = urlValue;

        const finalUrl = typeof convertVideyToCDN === 'function' ? convertVideyToCDN(urlValue) : urlValue;
        if (!finalUrl) return;

        const originalBtnHTML = submitBtn.innerHTML;
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<i class="fas fa-circle-notch fa-spin mr-2"></i>Menghubungkan...';

        const container = document.getElementById('progressContainer');
        const label = document.getElementById('progressLabel');
        const barFill = document.getElementById('progressBarFill');

                if (container) {
            container.classList.remove('hidden');
            if (barFill) barFill.style.width = '5%';
            if (label) label.textContent = 'Mengirim antrean baru ke server...';
            
            document.getElementById('dlBar').style.width = '0%';
            document.getElementById('dlPercent').textContent = '0%';
            document.getElementById('tgBar').style.width = '0%';
            document.getElementById('tgPercent').textContent = '0%';
        }

        
        resultMessage.innerHTML = '';

        try {
            const formData = new FormData();
            formData.append('url_input', finalUrl); 

            const response = await fetch('', { 
                method: 'POST', 
                body: formData 
            });
            
            if (!response.ok) throw new Error(`Server Error: ${response.status}`);
            
            const json = await response.json();

            if (json.status === 'started' && json.job_id) {
                currentActiveJobId = json.job_id;
                
                if (typeof saveToHistory === 'function') {
                    saveToHistory(json.job_id, finalUrl, 'processing', 5, '0 B', 'Menunggu server...', '0 B/s', 'init');
                }
                
                if (typeof startPolling === 'function') {
                    startPolling(json.job_id, finalUrl);
                }

                urlInput.value = ""; 
                submitBtn.disabled = false; 
                submitBtn.innerHTML = originalBtnHTML; 

                if (typeof showStandardNotification === 'function') {
                    showStandardNotification("Video berhasil ditambahkan ke antrean!");
                }

            } else {
                throw new Error(json.message || 'Gagal memulai antrean di server.');
            }

        } catch (err) {
            resultMessage.innerHTML = `
                <div class='p-3 bg-red-500/10 border border-red-500/30 rounded-xl text-red-400 text-xs font-bold'>
                    <i class="fas fa-exclamation-circle mr-2"></i>${err.message}
                </div>`;
            
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalBtnHTML;
            
            if (typeof resetSubmitButton === 'function') resetSubmitButton(); 
        }
    });

    if (typeof renderHistory === 'function') renderHistory();

    setInterval(async () => {
        const h = typeof getHistory === 'function' ? getHistory() : [];
        const processingItems = h.filter(x => x.status === 'processing');
        
        if (processingItems.length === 0) return;

        try {
            const res = await fetch('https://shtl.pw/monitoring/cPanel.php?status');
            if (!res.ok) throw new Error('Network error');
            const data = await res.json();
            
            const ramData = data['Physical Memory Usage'];
            let percent = 0;
            
            if (ramData) {
                const match = ramData.match(/\((\d+\.?\d*)%\)/);
                if (match) percent = parseFloat(match[1]);
            }

            let colorClass = 'bg-cyan-500';
            let pingClass = 'bg-cyan-400';
            let textClass = 'text-cyan-400';
            
            if (percent > 90) {
                colorClass = 'bg-red-500'; 
                pingClass = 'bg-red-400'; 
                textClass = 'text-red-400';
            } else if (percent > 75) {
                colorClass = 'bg-orange-500'; 
                pingClass = 'bg-orange-400'; 
                textClass = 'text-orange-400';
            }

            processingItems.forEach(item => {
                const dot = document.getElementById(`ram-dot-${item.id}`);
                const ping = document.getElementById(`ram-ping-${item.id}`);
                const text = document.getElementById(`ram-text-${item.id}`);
                
                if (dot && ping && text) {
                    dot.className = `relative inline-flex rounded-full h-2 w-2 ${colorClass}`;
                    ping.className = `animate-ping absolute inline-flex h-full w-full rounded-full opacity-75 ${pingClass}`;
                    text.className = `text-[9px] mr-2 font-mono font-bold ${textClass}`;
                    text.textContent = `RAM: ${percent}%`;
                }
            });

        } catch (e) {}
    }, 3000);
});
</script>
</body>
</html>