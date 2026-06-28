<?php
/**
 * CONFIGURATION TEMPLATE
 * Salin file ini menjadi config.php dan isi dengan kredensial Anda
 */

// ============================================================
// TELEGRAM CREDENTIALS
// ============================================================
$apiId      = 'YOUR_API_ID_HERE';           // Diperoleh dari https://my.telegram.org/apps
$apiHash    = 'YOUR_API_HASH_HERE';         // Diperoleh dari https://my.telegram.org/apps
$botToken   = 'YOUR_BOT_TOKEN_HERE';        // Dari @BotFather di Telegram
$adminChatId = 'YOUR_ADMIN_CHAT_ID_HERE';   // ID chat admin untuk upload (contoh: 5245932891)

// ============================================================
// FFMPEG API CREDENTIALS
// ============================================================
// Gunakan format Base64 dari: username:password
// Contoh: echo -n "username:password" | base64
// Hasilnya: dXNlcm5hbWU6cGFzc3dvcmQ=
$ffmpeg_api_auth = 'Basic dXNlcm5hbWU6cGFzc3dvcmQ=';

// Alternatif: Jika menggunakan API key/token
// $ffmpeg_api_auth = 'Bearer YOUR_API_KEY_HERE';

// URL endpoint FFmpeg API (bisa disesuaikan jika menggunakan self-hosted)
$ffmpeg_api_endpoint = 'https://api.ffmpeg-api.com/ffmpeg/process';

// Timeout settings untuk FFmpeg API (dalam detik)
$ffmpeg_api_timeout = 60;  // Server-side curl timeout
$ffmpeg_api_client_timeout = 45000; // Client-side timeout (ms)

// ============================================================
// STORAGE & CLEANUP
// ============================================================
// TTL file temporary (dalam detik). File akan dihapus setelah waktu ini.
$temp_file_ttl = 3600; // 1 jam

// Maximum temporary storage size (dalam bytes)
$max_temp_storage = 10737418240; // 10 GB

// ============================================================
// UPLOAD SETTINGS
// ============================================================
// Maximum file size untuk upload (dalam bytes)
$max_upload_size = 2147483648; // 2 GB

// Thumbnail capture settings
$thumbnail_seek_time = 2;      // Detik (berapa detik dalam video untuk ambil screenshot)
$thumbnail_max_width = 854;    // Pixels (lebar max thumbnail)
$thumbnail_quality = 0.75;     // JPEG quality (0.0 - 1.0)

// Worker settings
$worker_thumbnail_wait_timeout = 30;  // Detik (max wait untuk thumbnail sebelum fallback)
$worker_max_retries = 3;              // Max retry untuk FFmpeg API per job

// ============================================================
// LOGGING & DEBUG
// ============================================================
$enable_debug_logging = false;  // Set ke true untuk verbose logging
$log_file_path = __DIR__ . '/error_debug.log';
$log_level = 'INFO'; // DEBUG, INFO, WARNING, ERROR

?>
