<?php
//======================================================================
// UNIT TESTS: database connection, catalog search, and rollback
//======================================================================
// Run from the project folder with MySQL running in XAMPP:
//   composer install
//   vendor/bin/phpunit
// The tests rebuild library_db from php/start.php first, so they always
// start from the demo data in the README. Rerun start.php afterwards if
// you want to demo, since the return test checks a book back in.

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../php/db_credentials.php';
require_once __DIR__ . '/../php/helpers.php';

class DatabaseTest extends TestCase
{
    private static mysqli $db;

    public static function setUpBeforeClass(): void
    {
        // Reset to the demo data, the same way the README setup does
        ob_start();
        include __DIR__ . '/../php/start.php';
        ob_end_clean();

        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        self::$db = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
    }

    public static function tearDownAfterClass(): void
    {
        self::$db->close();
    }

    /* Look up a user_id by username so tests don't depend on id order */
    private function userId(string $username): int
    {
        $s = self::$db->prepare("SELECT user_id FROM Credentials WHERE username = ?");
        $s->bind_param('s', $username);
        $s->execute();
        return (int)$s->get_result()->fetch_column();
    }

    private function rows(string $sql): int
    {
        return (int)self::$db->query($sql)->fetch_column();
    }

    //------------------------------------------------------------------
    // Database connection
    //------------------------------------------------------------------

    public function testDatabaseConnection(): void
    {
        $this->assertSame(0, self::$db->connect_errno);
        $this->assertSame(DB_NAME, self::$db->query("SELECT DATABASE()")->fetch_column());
    }

    public function testDemoDataIsLoaded(): void
    {
        $this->assertSame(10, $this->rows("SELECT COUNT(*) FROM Books"));
        $this->assertGreaterThan(0, $this->userId('janesmith'));
    }

    //------------------------------------------------------------------
    // Catalog search (search_catalog in php/helpers.php)
    //------------------------------------------------------------------

    public function testSearchByTitle(): void
    {
        $books = search_catalog(self::$db, 0, 'Hobbit');
        $this->assertCount(1, $books);
        $this->assertSame('The Hobbit', $books[0]['title']);
        $this->assertSame('J.R.R. Tolkien', $books[0]['authors']);
    }

    public function testSearchByAuthor(): void
    {
        $books = search_catalog(self::$db, 0, 'Orwell');
        $this->assertCount(1, $books);
        $this->assertSame('Nineteen Eighty-Four', $books[0]['title']);
    }

    public function testSearchByGenre(): void
    {
        $titles = array_column(search_catalog(self::$db, 0, 'Classic'), 'title');
        $this->assertContains('Pride and Prejudice', $titles);
        $this->assertContains('The Great Gatsby', $titles);
    }

    public function testSearchIsCaseInsensitive(): void
    {
        $this->assertCount(1, search_catalog(self::$db, 0, 'hOBBIT'));
    }

    public function testSearchWithNoMatchReturnsNothing(): void
    {
        $this->assertSame([], search_catalog(self::$db, 0, 'zzz no such book'));
    }

    public function testEmptySearchListsWholeCatalog(): void
    {
        $this->assertCount(10, search_catalog(self::$db, 0, ''));
    }

    public function testSearchTreatsQuotesAsText(): void
    {
        // Prepared statements: a quote is just part of the search, not SQL
        $this->assertSame([], search_catalog(self::$db, 0, "' OR '1'='1"));
    }

    public function testStaffPicksMode(): void
    {
        $books = search_catalog(self::$db, 0, '', 'staff');
        $this->assertCount(3, $books);
        foreach ($books as $b) {
            $this->assertNotEmpty($b['review_blurb']);
        }
    }

    public function testSearchShowsMembersOwnLoan(): void
    {
        $jane = $this->userId('janesmith');
        $hobbit = search_catalog(self::$db, $jane, 'Hobbit')[0];
        $this->assertSame(1, (int)$hobbit['my_loan']);

        $mike = $this->userId('mikejones');
        $hobbit = search_catalog(self::$db, $mike, 'Hobbit')[0];
        $this->assertSame(0, (int)$hobbit['my_loan']);
        $this->assertSame('waiting', $hobbit['my_hold']);
    }

    //------------------------------------------------------------------
    // Transactions and rollback
    //------------------------------------------------------------------

    public function testRollbackUndoesChanges(): void
    {
        $before = $this->rows("SELECT COUNT(*) FROM Authors");

        self::$db->begin_transaction();
        self::$db->query("INSERT INTO Authors (first_name, last_name) VALUES ('Test', 'Rollback')");
        $this->assertSame($before + 1, $this->rows("SELECT COUNT(*) FROM Authors"));
        self::$db->rollback();

        $this->assertSame($before, $this->rows("SELECT COUNT(*) FROM Authors"));
    }

    public function testReturnHandsCopyToNextHold(): void
    {
        // Jane has The Hobbit out and Mike is waiting on it
        $jane = $this->userId('janesmith');
        $mike = $this->userId('mikejones');
        $loan = self::$db->query(
            "SELECT l.loan_id, l.copy_id FROM Loans l JOIN Copies c ON c.copy_id = l.copy_id
             JOIN Books b ON b.book_id = c.book_id
             WHERE b.title = 'The Hobbit' AND l.user_id = $jane AND l.return_date IS NULL")->fetch_assoc();
        $this->assertNotNull($loan);

        $msg = return_loan(self::$db, (int)$loan['loan_id']);
        $this->assertStringContainsString('set aside', $msg);

        $this->assertSame('on_hold', self::$db->query(
            "SELECT status FROM Copies WHERE copy_id = {$loan['copy_id']}")->fetch_column());
        $this->assertSame('ready', self::$db->query(
            "SELECT h.status FROM Holds h JOIN Books b ON b.book_id = h.book_id
             WHERE b.title = 'The Hobbit' AND h.user_id = $mike")->fetch_column());

        // Returning the same loan twice does nothing
        $this->assertNull(return_loan(self::$db, (int)$loan['loan_id']));
    }

    public function testLateReturnChargesFine(): void
    {
        // Mike's Great Gatsby is 5 days overdue: 5 x $0.25 = $1.25
        $mike = $this->userId('mikejones');
        $loan_id = (int)self::$db->query(
            "SELECT l.loan_id FROM Loans l JOIN Copies c ON c.copy_id = l.copy_id
             JOIN Books b ON b.book_id = c.book_id
             WHERE b.title = 'The Great Gatsby' AND l.user_id = $mike AND l.return_date IS NULL")->fetch_column();

        return_loan(self::$db, $loan_id);

        $fine = (float)self::$db->query("SELECT fine FROM Loans WHERE loan_id = $loan_id")->fetch_column();
        $this->assertEqualsWithDelta(5 * FINE_PER_DAY, $fine, 0.001);
    }
}
