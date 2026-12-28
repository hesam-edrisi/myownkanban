<?php
declare(strict_types=1);

/*
  JSON API for the static frontend.
  Routes:
    GET    /api/health
    POST   /api/subscribe          { email }
    POST   /api/comments           { id, issueNumber, issueTitle, author, body }
    DELETE /api/comments/{id}
*/
define('HKB_APP', true);
require __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function api_json(array $data, int $status = 200): void
{
  http_response_code($status);
  echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

function api_body(): array
{
  $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
  if ($length > 16384) {
    api_json(['error' => 'Request is too large.'], 413);
  }
  $raw = file_get_contents('php://input', false, null, 0, 16385);
  if ($raw === false || $raw === '') return [];
  if (strlen($raw) > 16384) {
    api_json(['error' => 'Request is too large.'], 413);
  }
  $data = json_decode($raw, true);
  return is_array($data) ? $data : [];
}

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$path = rtrim($path, '/') ?: '/';

try {
  $pdo = hkb_db();
} catch (Throwable $e) {
  api_json(['error' => 'The database is not available.'], 500);
}

if ($path === '/api/health' && $method === 'GET') {
  api_json(['ok' => true]);
}

if ($path === '/api/subscribe' && $method === 'POST') {
  $body = api_body();
  $email = is_string($body['email'] ?? null) ? trim($body['email']) : '';
  if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    api_json(['error' => 'Enter a valid email address.'], 400);
  }
  $st = $pdo->prepare('INSERT OR IGNORE INTO subscribers (email, created_at) VALUES (?, ?)');
  $st->execute([strtolower($email), time()]);
  api_json(['ok' => true]);
}

if ($path === '/api/comments' && $method === 'POST') {
  $body = api_body();
  $id = is_string($body['id'] ?? null) ? $body['id'] : '';
  $rawNumber = $body['issueNumber'] ?? null;
  $issueNumber = is_int($rawNumber) ? $rawNumber : (is_string($rawNumber) ? filter_var($rawNumber, FILTER_VALIDATE_INT) : false);
  $text = is_string($body['body'] ?? null) ? trim($body['body']) : '';
  $author = is_string($body['author'] ?? null) ? trim($body['author']) : '';
  $title = is_string($body['issueTitle'] ?? null) ? trim($body['issueTitle']) : '';

  if (!preg_match('/^[a-z0-9_-]{4,40}$/', $id) || $issueNumber === false || $issueNumber < 1) {
    api_json(['error' => 'Invalid comment.'], 400);
  }
  if ($text === '' || strlen($text) > 5000) {
    api_json(['error' => 'Comment is empty or too long.'], 400);
  }

  $st = $pdo->prepare('INSERT OR IGNORE INTO comments (id, issue_number, issue_title, author, body, created_at) VALUES (?, ?, ?, ?, ?, ?)');
  $st->execute([$id, $issueNumber, substr($title, 0, 200), substr($author, 0, 80), $text, time()]);
  api_json(['ok' => true]);
}

if ($method === 'DELETE' && preg_match('#^/api/comments/([a-z0-9_-]{4,40})$#', $path, $match)) {
  $st = $pdo->prepare('DELETE FROM comments WHERE id = ?');
  $st->execute([$match[1]]);
  api_json(['ok' => true]);
}

api_json(['error' => 'Not found'], 404);
