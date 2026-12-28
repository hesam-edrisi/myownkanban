<?php
declare(strict_types=1);

/*
  hesamkanban admin panel: newsletter messages and comments.
  First visit asks for an admin password (stored as a hash in SQLite).
*/
define('HKB_APP', true);
require __DIR__ . '/../api/lib.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

hkb_session();

try {
  $pdo = hkb_db();
} catch (Throwable $e) {
  http_response_code(500);
  header('Content-Type: text/plain; charset=utf-8');
  exit('Database error. Make sure the data/ folder is writable by PHP.');
}

function admin_csrf(): string
{
  if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
  }
  return (string) $_SESSION['csrf'];
}

function admin_csrf_ok(): bool
{
  $token = $_POST['csrf'] ?? '';
  return is_string($token) && !empty($_SESSION['csrf']) && hash_equals((string) $_SESSION['csrf'], $token);
}

function admin_flash(?string $set = null): ?string
{
  if ($set !== null) {
    $_SESSION['flash'] = $set;
    return null;
  }
  $msg = $_SESSION['flash'] ?? null;
  unset($_SESSION['flash']);
  return is_string($msg) ? $msg : null;
}

function admin_go(string $page = 'messages'): void
{
  header('Location: ./?page=' . rawurlencode($page), true, 303);
  exit;
}

function admin_logged_in(): bool
{
  return ($_SESSION['admin'] ?? false) === true;
}

function admin_throttled(PDO $pdo, string $ip): bool
{
  $cut = time() - 15 * 60;
  $pdo->prepare('DELETE FROM login_attempts WHERE attempted_at < ?')->execute([$cut]);
  $st = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at >= ?');
  $st->execute([$ip, $cut]);
  return (int) $st->fetchColumn() >= 5;
}

function admin_like(string $q): string
{
  return '%' . strtr($q, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
}

function admin_url(string $page, array $params = []): string
{
  return './?' . http_build_query(array_merge(['page' => $page], $params));
}

function fdate(int $ts): string
{
  return date('M j, Y · H:i', $ts);
}

function icon(string $name): string
{
  $paths = [
    'mail' => '<rect x="3" y="5" width="18" height="14"/><path d="m3 7 9 6 9-6"/>',
    'message' => '<path d="M21 15a4 4 0 0 1-4 4H8l-5 3V6a4 4 0 0 1 4-4h10a4 4 0 0 1 4 4z"/>',
    'check' => '<path d="m5 12 5 5L20 7"/>',
    'checks' => '<path d="m2 12 5 5 9-9"/><path d="m11 17 2 2 8-8"/>',
    'trash' => '<path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6M10 11v6M14 11v6"/>',
    'sun' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
    'moon' => '<path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8Z"/>',
    'logout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
    'external' => '<path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6M15 3h6v6M10 14 21 3"/>',
    'search' => '<circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/>',
    'inbox' => '<path d="M22 12h-6l-2 3h-4l-2-3H2"/><path d="M5.5 5.1 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.5-6.9A2 2 0 0 0 16.8 4H7.2a2 2 0 0 0-1.7 1.1Z"/>',
  ];
  $p = $paths[$name] ?? '';
  return '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="square" stroke-linejoin="miter" aria-hidden="true">' . $p . '</svg>';
}

$hash = hkb_setting($pdo, 'admin_password_hash');
$hasAdmin = is_string($hash) && $hash !== '';
$error = null;
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

/* ---------------------------------------------------------------- */
/* First run: choose the admin password                             */
/* ---------------------------------------------------------------- */
if (!$hasAdmin) {
  if ($method === 'POST') {
    if (($_POST['action'] ?? '') !== 'setup') {
      http_response_code(400);
      exit('Bad request.');
    }
    $pw = (string) ($_POST['password'] ?? '');
    $pw2 = (string) ($_POST['password_confirm'] ?? '');
    if (!admin_csrf_ok()) {
      $error = 'Session expired. Reload the page and try again.';
    } elseif (strlen($pw) < 8) {
      $error = 'Use at least 8 characters.';
    } elseif ($pw !== $pw2) {
      $error = 'The passwords do not match.';
    } else {
      hkb_set_setting($pdo, 'admin_password_hash', password_hash($pw, PASSWORD_DEFAULT));
      session_regenerate_id(true);
      $_SESSION['admin'] = true;
      admin_flash('Admin password saved. Welcome.');
      admin_go();
    }
  }
  $mode = 'setup';
} elseif (!admin_logged_in()) {
  /* -------------------------------------------------------------- */
  /* Sign in                                                        */
  /* -------------------------------------------------------------- */
  if ($method === 'POST') {
    if (($_POST['action'] ?? '') !== 'login') {
      http_response_code(400);
      exit('Bad request.');
    }
    $ip = hkb_client_ip();
    $pw = (string) ($_POST['password'] ?? '');
    if (!admin_csrf_ok()) {
      $error = 'Session expired. Reload the page and try again.';
    } elseif (admin_throttled($pdo, $ip)) {
      $error = 'Too many attempts. Try again in a few minutes.';
    } elseif (password_verify($pw, (string) $hash)) {
      $pdo->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([$ip]);
      session_regenerate_id(true);
      $_SESSION['admin'] = true;
      admin_go();
    } else {
      $pdo->prepare('INSERT INTO login_attempts (ip, attempted_at) VALUES (?, ?)')->execute([$ip, time()]);
      $error = 'Wrong password.';
    }
  }
  $mode = 'login';
} else {
  $mode = 'panel';
}

/* ---------------------------------------------------------------- */
/* Auth screens                                                      */
/* ---------------------------------------------------------------- */
if ($mode !== 'panel') {
  $isSetup = $mode === 'setup';
  $flash = admin_flash();
  ?><!doctype html>
<html lang="en" data-theme="dark">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="dark light">
  <meta name="robots" content="noindex, nofollow">
  <title><?= $isSetup ? 'Set up admin' : 'Admin sign in' ?> · hesamkanban</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600&family=Geist+Mono:wght@400;500&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="admin.css">
  <script>try{var t=localStorage.getItem('hesamkanban:admin-theme');if(t==='light'||t==='dark')document.documentElement.dataset.theme=t;}catch(e){}</script>
</head>
<body class="auth">
  <main class="auth-card">
    <div class="auth-hatch hatch" aria-hidden="true"></div>
    <div class="auth-body">
      <a class="brand" href="../" aria-label="hesamkanban">
        <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><rect x="2" y="3" width="16" height="3.4"/><rect x="6" y="8.3" width="12" height="3.4"/><rect x="2" y="13.6" width="16" height="3.4"/></svg>
        <span class="brand-word">hesamkanban</span>
      </a>
      <p class="eyebrow auth-eyebrow">Admin</p>
      <h1><?= $isSetup ? 'Choose a password' : 'Sign in' ?></h1>
      <p class="lede"><?= $isSetup ? 'This password protects the admin panel on this site. Keep it somewhere safe.' : 'Enter the admin password to manage messages and comments.' ?></p>
      <?php if ($error): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
      <?php if ($flash): ?><div class="alert alert-ok" role="status"><?= e($flash) ?></div><?php endif; ?>
      <form method="post" action="./" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= e(admin_csrf()) ?>">
        <input type="hidden" name="action" value="<?= $isSetup ? 'setup' : 'login' ?>">
        <div class="field">
          <label for="password"><?= $isSetup ? 'New password' : 'Password' ?></label>
          <input class="input" id="password" name="password" type="password" required minlength="<?= $isSetup ? '8' : '1' ?>" autocomplete="<?= $isSetup ? 'new-password' : 'current-password' ?>" autofocus>
        </div>
        <?php if ($isSetup): ?>
        <div class="field">
          <label for="password_confirm">Confirm password</label>
          <input class="input" id="password_confirm" name="password_confirm" type="password" required minlength="8" autocomplete="new-password">
        </div>
        <?php endif; ?>
        <button class="btn btn-primary btn-block auth-submit" type="submit"><?= $isSetup ? 'Save password' : 'Sign in' ?></button>
      </form>
      <p class="auth-foot"><a href="../">← Back to site</a></p>
    </div>
  </main>
</body>
</html><?php
  exit;
}

/* ---------------------------------------------------------------- */
/* Panel actions (POST, redirect after)                              */
/* ---------------------------------------------------------------- */
$page = ($_GET['page'] ?? 'messages') === 'comments' ? 'comments' : 'messages';

if ($method === 'POST') {
  if (!admin_csrf_ok()) {
    admin_flash('Session expired. Try again.');
    admin_go($page);
  }
  $action = (string) ($_POST['action'] ?? '');
  $back = ($_POST['page'] ?? 'messages') === 'comments' ? 'comments' : 'messages';

  switch ($action) {
    case 'logout':
      $_SESSION = [];
      if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
      }
      session_destroy();
      header('Location: ./', true, 303);
      exit;

    case 'delete_message':
      $rawId = $_POST['id'] ?? '';
      $id = is_string($rawId) ? filter_var($rawId, FILTER_VALIDATE_INT) : false;
      if ($id !== false) {
        $pdo->prepare('DELETE FROM subscribers WHERE id = ?')->execute([$id]);
        admin_flash('Message deleted.');
      }
      admin_go($back);

    case 'delete_comment':
      $id = is_string($_POST['id'] ?? null) ? (string) $_POST['id'] : '';
      $st = $pdo->prepare('DELETE FROM comments WHERE id = ?');
      $st->execute([$id]);
      admin_flash($st->rowCount() > 0 ? 'Comment deleted.' : 'Comment not found.');
      admin_go($back);

    case 'toggle_comment':
      $id = is_string($_POST['id'] ?? null) ? (string) $_POST['id'] : '';
      $pdo->prepare('UPDATE comments SET read_at = CASE WHEN read_at IS NULL THEN ? ELSE NULL END WHERE id = ?')->execute([time(), $id]);
      admin_go($back);

    case 'mark_all_read':
      $pdo->prepare('UPDATE comments SET read_at = ? WHERE read_at IS NULL')->execute([time()]);
      admin_flash('All comments marked as read.');
      admin_go($back);
  }
  admin_go($back);
}

/* ---------------------------------------------------------------- */
/* Panel data                                                        */
/* ---------------------------------------------------------------- */
$flash = admin_flash();
$csrf = admin_csrf();
$now = time();
$week = $now - 7 * 86400;

$totalMessages = (int) $pdo->query('SELECT COUNT(*) FROM subscribers')->fetchColumn();
$weekMessages = (int) $pdo->query('SELECT COUNT(*) FROM subscribers WHERE created_at >= ' . (int) $week)->fetchColumn();
$totalComments = (int) $pdo->query('SELECT COUNT(*) FROM comments')->fetchColumn();
$unreadComments = (int) $pdo->query('SELECT COUNT(*) FROM comments WHERE read_at IS NULL')->fetchColumn();
$weekComments = (int) $pdo->query('SELECT COUNT(*) FROM comments WHERE created_at >= ' . (int) $week)->fetchColumn();

$q = trim((string) ($_GET['q'] ?? ''));
$like = admin_like($q);
$filter = ($_GET['filter'] ?? 'all') === 'unread' ? 'unread' : 'all';

if ($page === 'messages') {
  $st = $pdo->prepare("SELECT id, email, created_at FROM subscribers WHERE email LIKE ? ESCAPE '\\' ORDER BY created_at DESC, id DESC");
  $st->execute([$like]);
  $messages = $st->fetchAll();
} else {
  $sql = "SELECT id, issue_number, issue_title, author, body, created_at, read_at FROM comments
          WHERE (body LIKE ? ESCAPE '\\' OR author LIKE ? ESCAPE '\\' OR issue_title LIKE ? ESCAPE '\\' OR CAST(issue_number AS TEXT) LIKE ? ESCAPE '\\')";
  if ($filter === 'unread') $sql .= ' AND read_at IS NULL';
  $sql .= ' ORDER BY created_at DESC LIMIT 500';
  $st = $pdo->prepare($sql);
  $st->execute([$like, $like, $like, $like]);
  $comments = $st->fetchAll();
}
?><!doctype html>
<html lang="en" data-theme="dark">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="dark light">
  <meta name="robots" content="noindex, nofollow">
  <title><?= $page === 'messages' ? 'Messages' : 'Comments' ?> · Admin · hesamkanban</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600&family=Geist+Mono:wght@400;500&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="admin.css">
  <script>try{var t=localStorage.getItem('hesamkanban:admin-theme');if(t==='light'||t==='dark')document.documentElement.dataset.theme=t;}catch(e){}</script>
</head>
<body>
<div class="app">
  <aside class="sidebar">
    <a class="brand" href="./?page=messages">
      <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><rect x="2" y="3" width="16" height="3.4"/><rect x="6" y="8.3" width="12" height="3.4"/><rect x="2" y="13.6" width="16" height="3.4"/></svg>
      <span class="brand-word">hesamkanban</span>
    </a>
    <div class="side-nav">
      <p class="eyebrow side-eyebrow">Admin</p>
      <nav class="nav" aria-label="Admin sections">
        <a class="nav-item<?= $page === 'messages' ? ' is-active' : '' ?>" href="./?page=messages"<?= $page === 'messages' ? ' aria-current="page"' : '' ?>>
          <?= icon('mail') ?><span>Messages</span>
          <?php if ($totalMessages > 0): ?><span class="nav-count"><?= $totalMessages ?></span><?php endif; ?>
        </a>
        <a class="nav-item<?= $page === 'comments' ? ' is-active' : '' ?>" href="./?page=comments"<?= $page === 'comments' ? ' aria-current="page"' : '' ?>>
          <?= icon('message') ?><span>Comments</span>
          <?php if ($unreadComments > 0): ?><span class="nav-count accent"><?= $unreadComments ?></span><?php endif; ?>
        </a>
      </nav>
    </div>
    <div class="sidebar-foot">
      <button class="side-btn" id="theme-toggle" type="button">
        <span class="theme-icon theme-icon-sun"><?= icon('sun') ?></span>
        <span class="theme-icon theme-icon-moon"><?= icon('moon') ?></span>
        <span>Theme</span>
      </button>
      <a class="side-btn" href="../" target="_blank" rel="noopener"><?= icon('external') ?><span>View site</span></a>
      <form method="post" action="./">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="action" value="logout">
        <input type="hidden" name="page" value="<?= e($page) ?>">
        <button class="side-btn" type="submit"><?= icon('logout') ?><span>Sign out</span></button>
      </form>
    </div>
  </aside>

  <main class="main">
    <?php if ($flash): ?>
      <div class="flash" role="status"><?= icon('check') ?><?= e($flash) ?></div>
    <?php endif; ?>

    <?php if ($page === 'messages'): ?>
      <header class="page-head">
        <div>
          <p class="eyebrow">Newsletter</p>
          <h1>Messages</h1>
          <p class="lede">Email addresses submitted from the changelog form on the landing page.</p>
        </div>
      </header>

      <div class="stats">
        <div class="stat"><p class="eyebrow">Total</p><p class="stat-num"><?= $totalMessages ?></p></div>
        <div class="stat"><p class="eyebrow">Last 7 days</p><p class="stat-num"><?= $weekMessages ?></p></div>
      </div>

      <form class="toolbar" method="get" action="./">
        <input type="hidden" name="page" value="messages">
        <div class="search">
          <?= icon('search') ?>
          <input class="input" type="search" name="q" value="<?= e($q) ?>" placeholder="Search messages" aria-label="Search messages">
        </div>
        <button class="btn btn-outline btn-sm" type="submit">Search</button>
        <?php if ($q !== ''): ?><a class="btn btn-ghost btn-sm" href="./?page=messages">Clear</a><?php endif; ?>
      </form>

      <section class="panel" aria-label="Newsletter messages">
        <?php if (count($messages) === 0): ?>
          <div class="empty">
            <?= icon('inbox') ?>
            <h2><?= $q !== '' ? 'No messages match' : 'No messages yet' ?></h2>
            <p><?= $q !== '' ? 'Try a different search.' : 'When someone subscribes in the changelog form, their email shows up here.' ?></p>
          </div>
        <?php else: ?>
          <ul class="rows">
            <?php foreach ($messages as $m): ?>
              <li class="row">
                <span class="row-icon" aria-hidden="true"><?= icon('mail') ?></span>
                <div class="row-main">
                  <p class="row-title"><?= e($m['email']) ?></p>
                  <p class="row-meta"><?= e(fdate((int) $m['created_at'])) ?></p>
                </div>
                <form class="js-confirm" method="post" action="./" data-confirm="Delete this email from the list?">
                  <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                  <input type="hidden" name="action" value="delete_message">
                  <input type="hidden" name="page" value="messages">
                  <input type="hidden" name="id" value="<?= (int) $m['id'] ?>">
                  <button class="icon-btn danger" type="submit" aria-label="Delete message from <?= e($m['email']) ?>" title="Delete"><?= icon('trash') ?></button>
                </form>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </section>

    <?php else: ?>
      <header class="page-head">
        <div>
          <p class="eyebrow">Tracker</p>
          <h1>Comments</h1>
          <p class="lede">Comments left on issues in the app.</p>
        </div>
        <?php if ($unreadComments > 0): ?>
          <form method="post" action="./">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="mark_all_read">
            <input type="hidden" name="page" value="comments">
            <button class="btn btn-outline btn-sm" type="submit"><?= icon('checks') ?>Mark all read</button>
          </form>
        <?php endif; ?>
      </header>

      <div class="stats">
        <div class="stat"><p class="eyebrow">Total</p><p class="stat-num"><?= $totalComments ?></p></div>
        <div class="stat"><p class="eyebrow">Unread</p><p class="stat-num stat-accent"><?= $unreadComments ?></p></div>
        <div class="stat"><p class="eyebrow">Last 7 days</p><p class="stat-num"><?= $weekComments ?></p></div>
      </div>

      <div class="toolbar">
        <div class="seg" role="tablist" aria-label="Filter comments">
          <a class="<?= $filter === 'all' ? 'is-active' : '' ?>" href="<?= e(admin_url('comments', $q !== '' ? ['q' => $q] : [])) ?>">All <span class="seg-count"><?= $totalComments ?></span></a>
          <a class="<?= $filter === 'unread' ? 'is-active' : '' ?>" href="<?= e(admin_url('comments', array_merge(['filter' => 'unread'], $q !== '' ? ['q' => $q] : []))) ?>">Unread <span class="seg-count"><?= $unreadComments ?></span></a>
        </div>
        <form class="search-form" method="get" action="./">
          <input type="hidden" name="page" value="comments">
          <?php if ($filter === 'unread'): ?><input type="hidden" name="filter" value="unread"><?php endif; ?>
          <div class="search">
            <?= icon('search') ?>
            <input class="input" type="search" name="q" value="<?= e($q) ?>" placeholder="Search comments" aria-label="Search comments">
          </div>
          <button class="btn btn-outline btn-sm" type="submit">Search</button>
          <?php if ($q !== ''): ?><a class="btn btn-ghost btn-sm" href="<?= e(admin_url('comments', $filter === 'unread' ? ['filter' => 'unread'] : [])) ?>">Clear</a><?php endif; ?>
        </form>
      </div>

      <section class="panel" aria-label="Comments">
        <?php if (count($comments) === 0): ?>
          <div class="empty">
            <?= icon('message') ?>
            <h2><?= $q !== '' ? 'No comments match' : ($filter === 'unread' ? 'No unread comments' : 'No comments yet') ?></h2>
            <p><?= $q !== '' ? 'Try a different search.' : ($filter === 'unread' ? 'Everything is read.' : 'When someone comments on an issue in the app, it shows up here.') ?></p>
          </div>
        <?php else: ?>
          <ul class="rows">
            <?php foreach ($comments as $c): $unread = $c['read_at'] === null; ?>
              <li class="row<?= $unread ? ' is-unread' : '' ?>">
                <span class="row-icon" aria-hidden="true"><?= icon('message') ?></span>
                <div class="row-main">
                  <p class="row-title">
                    <?php if ($unread): ?><span class="unread-dot" aria-label="Unread"></span><?php endif; ?>
                    <?= e((string) $c['author'] !== '' ? (string) $c['author'] : 'Someone') ?>
                  </p>
                  <p class="row-meta">
                    <span class="issue-chip">TRG-<?= (int) $c['issue_number'] ?></span>
                    <span class="issue-title"><?= e((string) $c['issue_title']) ?></span>
                    <span><?= e(fdate((int) $c['created_at'])) ?></span>
                  </p>
                  <p class="row-body"><?= e((string) $c['body']) ?></p>
                </div>
                <div class="row-actions">
                  <form method="post" action="./">
                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="toggle_comment">
                    <input type="hidden" name="page" value="comments">
                    <input type="hidden" name="id" value="<?= e((string) $c['id']) ?>">
                    <button class="icon-btn" type="submit" aria-label="<?= $unread ? 'Mark as read' : 'Mark as unread' ?>" title="<?= $unread ? 'Mark as read' : 'Mark as unread' ?>"><?= icon('check') ?></button>
                  </form>
                  <form class="js-confirm" method="post" action="./" data-confirm="Delete this comment?">
                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="delete_comment">
                    <input type="hidden" name="page" value="comments">
                    <input type="hidden" name="id" value="<?= e((string) $c['id']) ?>">
                    <button class="icon-btn danger" type="submit" aria-label="Delete comment" title="Delete"><?= icon('trash') ?></button>
                  </form>
                </div>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </section>
    <?php endif; ?>
  </main>
</div>
<script src="admin.js" defer></script>
</body>
</html>
