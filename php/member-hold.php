<?php
//======================================================================
// MEMBER: place a hold on a book
//======================================================================
// Holds are only for books with every copy checked out. One active hold
// per book per member. First come, first served by hold_date.

include_once (__DIR__ . '/session.php');
require_role(ROLE_MEMBER);
require_post('user/search.php');

$book_id = (int)(isset($_POST['book_id']) ? $_POST['book_id'] : 0);

$db_connection->begin_transaction();
try {
  // Lock the book row first
  $lock = $db_connection->prepare("SELECT title FROM Books WHERE book_id = ? AND is_active = 1 FOR UPDATE");
  $lock->bind_param('i', $book_id);
  $lock->execute();
  $book = $lock->get_result()->fetch_assoc();
  $lock->close();

  if (!$book) {
    flash('warning', 'That book is not in the catalog.');
    $db_connection->commit();
    redirect('user/search.php');
  }

  $q = $db_connection->prepare(
    "SELECT
            (SELECT COUNT(*) FROM Copies c WHERE c.book_id = ? AND c.status = 'available') AS available,
            (SELECT COUNT(*) FROM Copies c WHERE c.book_id = ? AND c.status IN ('available', 'on_loan', 'on_hold')) AS in_circulation,
            (SELECT COUNT(*) FROM Holds h WHERE h.book_id = ? AND h.user_id = ? AND h.status IN ('waiting', 'ready')) AS my_holds,
            (SELECT COUNT(*) FROM Loans l JOIN Copies c ON c.copy_id = l.copy_id
              WHERE c.book_id = ? AND l.user_id = ? AND l.return_date IS NULL) AS my_loans"
  );
  $q->bind_param('iiiiii', $book_id, $book_id, $book_id, $user_id, $book_id, $user_id);
  $q->execute();
  $counts = $q->get_result()->fetch_assoc();
  $q->close();

  if ($counts['my_loans'] > 0) {
    flash('warning', 'You already have "' . $book['title'] . '" checked out.');
    $db_connection->commit();
    redirect('user/search.php');
  }
  if ($counts['my_holds'] > 0) {
    flash('info', 'You are already on the hold list for "' . $book['title'] . '".');
    $db_connection->commit();
    redirect('user/search.php');
  }
  if ($counts['available'] > 0) {
    flash('info', 'A copy of "' . $book['title'] . '" is on the shelf, so you can check it out now instead.');
    $db_connection->commit();
    redirect('user/search.php');
  }
  if ($counts['in_circulation'] == 0) {
    flash('warning', 'The library has no copies of "' . $book['title'] . '" to hold.');
    $db_connection->commit();
    redirect('user/search.php');
  }

  $ins = $db_connection->prepare("INSERT INTO Holds (book_id, user_id, status, hold_date) VALUES (?, ?, 'waiting', NOW())");
  $ins->bind_param('ii', $book_id, $user_id);
  $ins->execute();
  $ins->close();

  $db_connection->commit();
  flash('success', 'You\'re on the hold list for "' . $book['title'] . '". When a copy comes back it will be set aside for you for ' . HOLD_PICKUP_DAYS . ' days.');
  redirect('user/loans.php');
} catch (Throwable $ex) {
  $db_connection->rollback();
  flash('danger', 'Could not place hold. Please try again.');
  redirect('user/search.php');
}