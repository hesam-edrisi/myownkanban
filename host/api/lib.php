<?php
declare(strict_types=1);

/*
  Shared helpers for the PHP + SQLite backend.
  Included by api/index.php and admin/index.php; direct requests are blocked.
*/
if (!defined('HKB_APP')) {
  http_response_code(403);
  exit;
}

date_default_timezone_set('Asia/Tehran');

define('HKB_DATA_DIR', __DIR__ . '/../data');
define('HKB_DB_PATH', HKB_DATA_DIR . '/app.sqlite');

function hkb_db(): PDO
{
  static $pdo = null;
  if ($pdo instanceof PDO) return $pdo;

  if (!is_dir(HKB_DATA_DIR)) {
    @mkdir(HKB_DATA_DIR, 0775, true);
  }

  $pdo = new PDO('sqlite:' . HKB_DB_PATH, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
  ]);
  $pdo->exec('PRAGMA busy_timeout = 5000');
  hkb_migrate($pdo);
  @chmod(HKB_DB_PATH, 0600);
  return $pdo;
}

function hkb_migrate(PDO $pdo): void
{
  $pdo->exec('CREATE TABLE IF NOT EXISTS settings (
    key TEXT PRIMARY KEY,
    value TEXT NOT NULL
  )');
  $pdo->exec('CREATE TABLE IF NOT EXISTS subscribers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    email TEXT NOT NULL UNIQUE,
    created_at INTEGER NOT NULL
  )');
  $pdo->exec('CREATE TABLE IF NOT EXISTS comments (
    id TEXT PRIMARY KEY,
    issue_number INTEGER NOT NULL,
    issue_title TEXT NOT NULL DEFAULT \'\',
    author TEXT NOT NULL DEFAULT \'\',
    body TEXT NOT NULL,
    created_at INTEGER NOT NULL,
    read_at INTEGER
  )');
  $pdo->exec('CREATE INDEX IF NOT EXISTS idx_comments_created ON comments (created_at DESC)');
  $pdo->exec('CREATE TABLE IF NOT EXISTS login_attempts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ip TEXT NOT NULL,
    attempted_at INTEGER NOT NULL
  )');
  $pdo->exec('CREATE INDEX IF NOT EXISTS idx_login_attempts_ip ON login_attempts (ip, attempted_at)');
}

function hkb_setting(PDO $pdo, string $key): ?string
{
  $st = $pdo->prepare('SELECT value FROM settings WHERE key = ?');
  $st->execute([$key]);
  $value = $st->fetchColumn();
  return $value === false ? null : (string) $value;
}

function hkb_set_setting(PDO $pdo, string $key, string $value): void
{
  $st = $pdo->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)');
  $st->execute([$key, $value]);
}

function hkb_is_https(): bool
{
  if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') return true;
  if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) return true;
  return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function hkb_session(): void
{
  if (session_status() === PHP_SESSION_ACTIVE) return;
  session_name('hkb_admin');
  session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'httponly' => true,
    'secure' => hkb_is_https(),
    'samesite' => 'Lax',
  ]);
  session_start();
}

function hkb_client_ip(): string
{
  $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
  return substr($ip, 0, 64);
}

function e(?string $value): string
{
  return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
