<?php
header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'status' => 'ok',
    'service' => 'English Mastery Telegram Bot',
    'version' => '1.2.0',
    'gd_enabled' => extension_loaded('gd')
]);
