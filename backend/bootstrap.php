<?php
declare(strict_types=1);
$config = require __DIR__ . '/config.php';
session_name($config['session_name'] ?? 'BM_SESSION');
session_start();
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
function db(): PDO {
    static $pdo = null;
    global $config;
    if ($pdo instanceof PDO) return $pdo;
    $d = $config['db'];
    $dsn = "mysql:host={$d['host']};dbname={$d['name']};charset={$d['charset']}";
    $pdo = new PDO($dsn, $d['user'], $d['pass'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false]);
    return $pdo;
}
function respond(array $data, int $status=200): never { http_response_code($status); echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }
function input(): array { $raw=file_get_contents('php://input'); $v=json_decode($raw ?: '{}', true); return is_array($v)?$v:[]; }
function require_auth(): void { if (empty($_SESSION['user_id'])) respond(['success'=>false,'message'=>'ابتدا وارد سیستم شوید.'],401); }
function money($v): float { if (!is_numeric($v) || (float)$v < 0) throw new InvalidArgumentException('مبلغ یا مقدار نامعتبر است.'); return round((float)$v,2); }
