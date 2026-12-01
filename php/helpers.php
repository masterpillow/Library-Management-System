<?php
//======================================================================
// SHARED HELPERS
//======================================================================
// Included by php/session.php, so every logged-in page has these.
// Public pages (login, signup, password reset) include it directly.

include_once (__DIR__ . '/path.php');

/* Library rules (also listed on the Business Rules slide) */
const FINE_PER_DAY = 0.25;       // late fee per day, charged when a copy comes back
const HOLD_PICKUP_DAYS = 3;      // how long a returned copy is set aside for a hold
const MIN_PASSWORD_LENGTH = 8;

/* Roles, matching the Roles table */
const ROLE_ADMIN = 1;
const ROLE_MEMBER = 2;
const ROLE_GUEST = 3;

if (session_status() === PHP_SESSION_NONE) {
  session_start();
}

/* Escape a value for HTML output */
if (!function_exists('e')) {
  function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES);
  }
}

/* Absolute URL inside the app, e.g. url('user/search.php') */
function url($path = '') {
  return BASE_URL . '/' . ltrim($path, '/');
}

/* Redirect and stop */
function redirect($path) {
  header("Location: " . url($path));
  exit();
}

/* Only let these roles through; everyone else is sent to their own home page */
function require_role(...$roles) {
  $role = isset($_SESSION['user_role']) ? (int)$_SESSION['user_role'] : 0;
  if (!in_array($role, $roles, true)) {
    flash('danger', "You don't have access to that page.");
    redirect(home_for_role($role));
  }
}

function home_for_role($role) {
  switch ((int)$role) {
    case ROLE_ADMIN:  return 'admin/index.php';
    case ROLE_MEMBER: return 'user/index.php';
    case ROLE_GUEST:  return 'guest/index.php';
    default:          return 'index.php';
  }
}

//----------------------------------------------------------------------
// Flash messages: set before a redirect, shown once on the next page
//----------------------------------------------------------------------
function flash($type, $text) {
  $_SESSION['flash'][] = ['type' => $type, 'text' => $text];
}

function show_flashes() {
  if (empty($_SESSION['flash'])) {
    return;
  }
  foreach ($_SESSION['flash'] as $f) {
    echo '<div class="alert alert-' . e($f['type']) . ' alert-dismissible fade show" role="alert">'
       . e($f['text'])
       . '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>';
  }
  unset($_SESSION['flash']);
}

//----------------------------------------------------------------------
// CSRF protection: every form that changes data carries this token
//----------------------------------------------------------------------
function csrf_token() {
  if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
  }
  return $_SESSION['csrf_token'];
}

function csrf_field() {
  return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

/* Call at the top of every POST handler. Stops the request if the token is missing or wrong. */
function csrf_check($back = null) {
  $sent = isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
  if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
    flash('danger', 'Your session expired. Please try again.');
    redirect($back !== null ? $back : home_for_role(isset($_SESSION['user_role']) ? $_SESSION['user_role'] : 0));
  }
}

/* Only accept POST for actions that change data */
function require_post($back) {
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect($back);
  }
  csrf_check($back);
}

//----------------------------------------------------------------------
// Circulation rules shared by member and admin pages
//----------------------------------------------------------------------

/* Calendar days past the due date, worked out by MySQL so it uses the same clock that stamped the due date */
const DAYS_LATE_SQL = "GREATEST(0, DATEDIFF(NOW(), l.due_date))";

/* Close an open loan: set the return date and fine, then either hand the copy
   to the next waiting hold for that book or put it back on the shelf.
   Returns a short message describing what happened, or null if the loan wasn't open. */
function return_loan(mysqli $db, $loan_id) {
  $db->begin_transaction();
  try {
    $q = $db->prepare("SELECT l.loan_id, l.copy_id, c.book_id, " . DAYS_LATE_SQL . " AS days_late
                       FROM Loans l JOIN Copies c ON c.copy_id = l.copy_id
                       WHERE l.loan_id = ? AND l.return_date IS NULL FOR UPDATE");
    $q->bind_param('i', $loan_id);
    $q->execute();
    $loan = $q->get_result()->fetch_assoc();
    $q->close();
    if (!$loan) {
      $db->rollback();
      return null;
    }

    $fine = round((int)$loan['days_late'] * FINE_PER_DAY, 2);
    $u = $db->prepare("UPDATE Loans SET return_date = NOW(), fine = ? WHERE loan_id = ?");
    $u->bind_param('di', $fine, $loan['loan_id']);
    $u->execute();
    $u->close();

    // First come, first served: the oldest waiting hold gets this copy
    $h = $db->prepare("SELECT hold_id FROM Holds WHERE book_id = ? AND status = 'waiting'
                       ORDER BY hold_date, hold_id LIMIT 1 FOR UPDATE");
    $h->bind_param('i', $loan['book_id']);
    $h->execute();
    $hold = $h->get_result()->fetch_assoc();
    $h->close();

    if ($hold) {
      $r = $db->prepare("UPDATE Holds SET status = 'ready', ready_at = NOW() WHERE hold_id = ?");
      $r->bind_param('i', $hold['hold_id']);
      $r->execute();
      $r->close();
      $status = 'on_hold';
    } else {
      $status = 'available';
    }
    $c = $db->prepare("UPDATE Copies SET status = ? WHERE copy_id = ?");
    $c->bind_param('si', $status, $loan['copy_id']);
    $c->execute();
    $c->close();

    $db->commit();
  } catch (Exception $ex) {
    $db->rollback();
    throw $ex;
  }

  $msg = 'Returned.';
  if ($fine > 0) {
    $msg .= ' It was late, so a $' . number_format($fine, 2) . ' fine was added.';
  }
  if ($hold) {
    $msg .= ' The copy is now set aside for the next member on the hold list.';
  }
  return $msg;
}

//----------------------------------------------------------------------
// CATALOG SEARCH (used by user/search.php and tests/DatabaseTest.php)
//----------------------------------------------------------------------
// One row per book. Authors are combined, copy counts come from
// subqueries so a book with two authors isn't counted twice.
// $query matches title, genre, or any author's full name.
// $mode is 'all', 'authors' (sorted by author), or 'staff' (staff picks only).
function search_catalog(mysqli $db, $user_id, $query = '', $mode = 'all') {
  $query = trim((string)$query);
  if (!in_array($mode, ['all', 'authors', 'staff'], true)) {
    $mode = 'all';
  }
  $user_id = (int)$user_id;
  $sql = "
    SELECT b.book_id, b.title, b.release_year,
           g.name AS genre,
           GROUP_CONCAT(DISTINCT CONCAT(a.first_name, ' ', a.last_name)
                        ORDER BY a.last_name SEPARATOR ', ') AS authors,
           sp.review_blurb,
           (SELECT COUNT(*) FROM Copies c WHERE c.book_id = b.book_id AND c.status = 'available') AS available,
           (SELECT COUNT(*) FROM Copies c WHERE c.book_id = b.book_id AND c.status IN ('available', 'on_loan', 'on_hold')) AS in_circulation,
           (SELECT ROUND(AVG(r.rating), 1) FROM Ratings r WHERE r.book_id = b.book_id) AS avg_rating,
           (SELECT COUNT(*) FROM Ratings r WHERE r.book_id = b.book_id) AS rating_count,
           (SELECT COUNT(*) FROM Loans l JOIN Copies c ON c.copy_id = l.copy_id
             WHERE c.book_id = b.book_id AND l.user_id = ? AND l.return_date IS NULL) AS my_loan,
           (SELECT h.status FROM Holds h
             WHERE h.book_id = b.book_id AND h.user_id = ? AND h.status IN ('waiting', 'ready') LIMIT 1) AS my_hold
    FROM Books b
    LEFT JOIN Genres g ON g.genre_id = b.genre_id
    LEFT JOIN Book_Authors ba ON ba.book_id = b.book_id
    LEFT JOIN Authors a ON a.author_id = ba.author_id
    LEFT JOIN Staff_Picks sp ON sp.book_id = b.book_id
    WHERE b.is_active = 1";
  $types = 'ii';
  $params = [$user_id, $user_id];

  if ($query !== '') {
    // Match title, genre, or any author's full name
    $sql .= " AND (b.title LIKE ? OR g.name LIKE ?
                   OR EXISTS (SELECT 1 FROM Book_Authors ba2 JOIN Authors a2 ON a2.author_id = ba2.author_id
                              WHERE ba2.book_id = b.book_id
                                AND CONCAT(a2.first_name, ' ', a2.last_name) LIKE ?))";
    $like = '%' . $query . '%';
    $types .= 'sss';
    array_push($params, $like, $like, $like);
  }
  if ($mode === 'staff') {
    $sql .= " AND sp.pick_id IS NOT NULL";
  }
  $sql .= " GROUP BY b.book_id";
  $sql .= ($mode === 'authors') ? " ORDER BY MIN(a.last_name) IS NULL, MIN(a.last_name), b.title"
                                : " ORDER BY b.title";

  $stmt = $db->prepare($sql);
  $stmt->bind_param($types, ...$params);
  $stmt->execute();
  $books = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
  $stmt->close();
  return $books;
}

/* Holds that were set aside but never picked up go back on the shelf
   (or to the next person waiting). Called when circulation pages load. */
function expire_old_holds(mysqli $db) {
  $days = HOLD_PICKUP_DAYS;
  $stale = $db->query("SELECT hold_id, book_id FROM Holds
                       WHERE status = 'ready' AND ready_at < DATE_SUB(NOW(), INTERVAL $days DAY)");
  while ($row = $stale->fetch_assoc()) {
    $db->begin_transaction();
    try {
      $x = $db->prepare("UPDATE Holds SET status = 'expired' WHERE hold_id = ? AND status = 'ready'");
      $x->bind_param('i', $row['hold_id']);
      $x->execute();
      $changed = $x->affected_rows;
      $x->close();
      if ($changed) {
        promote_next_hold($db, (int)$row['book_id']);
      }
      $db->commit();
    } catch (Exception $ex) {
      $db->rollback();
    }
  }
}

/* A set-aside copy was freed (hold expired or cancelled): give it to the next
   waiting hold, or put it back on the shelf. Run inside a transaction. */
function promote_next_hold(mysqli $db, $book_id) {
  $c = $db->prepare("SELECT copy_id FROM Copies WHERE book_id = ? AND status = 'on_hold' LIMIT 1");
  $c->bind_param('i', $book_id);
  $c->execute();
  $copy = $c->get_result()->fetch_assoc();
  $c->close();
  if (!$copy) {
    return;
  }
  // Only free a set-aside copy if there are more set-aside copies than ready holds
  $ready = $db->prepare("SELECT COUNT(*) AS n FROM Holds WHERE book_id = ? AND status = 'ready'");
  $ready->bind_param('i', $book_id);
  $ready->execute();
  $ready_count = (int)$ready->get_result()->fetch_assoc()['n'];
  $ready->close();
  $held = $db->prepare("SELECT COUNT(*) AS n FROM Copies WHERE book_id = ? AND status = 'on_hold'");
  $held->bind_param('i', $book_id);
  $held->execute();
  $held_count = (int)$held->get_result()->fetch_assoc()['n'];
  $held->close();
  if ($held_count <= $ready_count) {
    return;
  }

  $h = $db->prepare("SELECT hold_id FROM Holds WHERE book_id = ? AND status = 'waiting'
                     ORDER BY hold_date, hold_id LIMIT 1");
  $h->bind_param('i', $book_id);
  $h->execute();
  $next = $h->get_result()->fetch_assoc();
  $h->close();
  if ($next) {
    $r = $db->prepare("UPDATE Holds SET status = 'ready', ready_at = NOW() WHERE hold_id = ?");
    $r->bind_param('i', $next['hold_id']);
    $r->execute();
    $r->close();
  } else {
    $a = $db->prepare("UPDATE Copies SET status = 'available' WHERE copy_id = ?");
    $a->bind_param('i', $copy['copy_id']);
    $a->execute();
    $a->close();
  }
}

/* Human-readable copy status */
function copy_status_label($status) {
  $labels = [
    'available' => 'Available',
    'on_loan'   => 'On loan',
    'on_hold'   => 'Set aside for a hold',
    'damaged'   => 'Damaged',
    'lost'      => 'Lost',
    'retired'   => 'Retired',
  ];
  return isset($labels[$status]) ? $labels[$status] : $status;
}

function copy_status_badge($status) {
  $colors = [
    'available' => 'success',
    'on_loan'   => 'primary',
    'on_hold'   => 'info',
    'damaged'   => 'warning',
    'lost'      => 'danger',
    'retired'   => 'secondary',
  ];
  $color = isset($colors[$status]) ? $colors[$status] : 'secondary';
  return '<span class="badge text-bg-' . $color . '">' . e(copy_status_label($status)) . '</span>';
}
