<?php

use App\Controllers\Dashboard\DashboardController;
use App\Models\BookModel;
use App\Models\BookStockModel;
use App\Models\FineModel;
use App\Models\LoanModel;
use Tests\Support\LibraryTestCase;

/**
 * @internal
 */
final class LibraryAdminTest extends LibraryTestCase
{
    private function dashboard(string $method): array
    {
        return $this->getPrivateMethodInvoker(new DashboardController(), $method)();
    }

    private function createFine(int $amount, ?int $paid, string $createdAt): int
    {
        $loan = $this->createLoan('2025-01-10', 1, '2025-01-12 10:00:00');
        $id   = (new FineModel())->insert(['loan_id' => $loan['id'], 'fine_amount' => $amount, 'amount_paid' => $paid, 'paid_at' => $paid >= $amount ? $createdAt : null]);
        (new FineModel())->builder()->where('id', $id)->update(['created_at' => $createdAt]);

        return $id;
    }

    public function testDashboardSummariesAndReports(): void
    {
        $this->createLoan(date('Y-m-d'));
        $this->createLoan(date('Y-m-d', strtotime('+1 day')));
        $old = $this->createLoan('2025-01-10', 1, date('Y-m-d H:i:s'));
        (new LoanModel())->builder()->where('id', $old['id'])->update(['created_at' => date('Y-m-d 12:00:00', strtotime('-6 days'))]);

        $summary = $this->dashboard('getDataSummaries');
        $this->assertSame(2, $summary['bookCount']);
        $this->assertSame(4, $summary['totalBookStock']);
        $this->assertSame(1, $summary['memberCount']);
        $this->assertSame(3, $summary['loanCount']);

        // Yang jatuh tempo besok tidak ikut dihitung.
        $this->assertSame(
            ['newMembersToday' => 1, 'newLoansToday' => 2, 'newBookReturnsToday' => 1, 'returnDueToday' => 1],
            $this->dashboard('getReports')
        );

        $weekly = $this->dashboard('getWeeklyOverview');
        $this->assertSame([1, 0, 0, 0, 0, 0, 2], $weekly['loansOverview']);
        $this->assertSame([0, 0, 0, 0, 0, 0, 1], $weekly['returnsOverview']);
        $this->assertCount(7, $weekly['lastWeekDateStringRange']);
    }

    public function testDashboardFines(): void
    {
        $this->createFine(5000, 2000, date('Y-m-01 00:00:00'));
        $this->createFine(1000, 3000, date('Y-m-d H:i:s', strtotime(date('Y-m-01') . ' -1 second')));
        $cancelled = $this->createFine(9000, null, '2025-01-01 00:00:00');
        (new FineModel())->delete($cancelled);

        $monthly = $this->dashboard('getMonthlyFines');
        $this->assertSame(2000, $monthly['fineIncomeThisMonth']['value']);
        $this->assertSame(3000, $monthly['fineIncomeLastMonth']['value']);

        // Kelebihan bayar satu denda tidak mengurangi tunggakan denda lain.
        $this->assertSame(3000, $this->dashboard('getTotalArrears')['totalArrears']);
        $this->send('GET', 'admin/dashboard')->assertSee('Rp3000');
    }

    public function testDashboardRendersWithoutTransactions(): void
    {
        $this->send('GET', 'admin/dashboard')->assertStatus(200);
    }

    public function testBookIsRolledBackWhenStockFails(): void
    {
        $books = new BookModel();
        $data  = ['title' => 'Baru', 'author' => 'a', 'publisher' => 'p', 'isbn' => '1234567890', 'year' => '2024', 'rack_id' => $this->book['rack_id'], 'category_id' => $this->book['category_id']];

        $table = $books->db->prefixTable('book_stock');
        $books->db->query("CREATE TRIGGER stock_fails BEFORE INSERT ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000'");

        try {
            $this->assertFalse($books->saveWithStock($data + ['slug' => 'gagal'], 1));
        } finally {
            $books->db->query('DROP TRIGGER stock_fails');
        }

        $this->assertNull($books->where('slug', 'gagal')->first());

        $this->assertTrue($books->saveWithStock($data + ['slug' => 'sukses'], 7));
        $book = $books->where('slug', 'sukses')->first();
        $this->assertTrue($books->saveWithStock(['id' => $book['id'], 'title' => 'Ganti'], 9));

        $stocks = (new BookStockModel())->where('book_id', $book['id'])->findAll();
        $this->assertCount(1, $stocks);
        $this->assertSame(9, (int) $stocks[0]['quantity']);
    }

    public function testFinePaymentsAccumulate(): void
    {
        $id  = $this->createFine(5000, null, '2025-01-12 10:00:00');
        $uid = (new LoanModel())->find((new FineModel())->find($id)['loan_id'])['uid'];

        foreach ([2000 => false, 3000 => true] as $nominal => $isPaidOff) {
            $this->send('PUT', 'admin/fines/' . $uid, ['nominal' => $nominal]);
            $this->assertSame($isPaidOff, (new FineModel())->find($id)['paid_at'] !== null);
        }

        $this->assertSame(5000, (int) (new FineModel())->find($id)['amount_paid']);
    }

    public function testBookCountsPerRackAndCategory(): void
    {
        $counts = (new BookModel())->countsBy('rack_id', [$this->book['rack_id'], 999]);
        $this->assertSame([(int) $this->book['rack_id'] => 1], $counts);

        foreach (['racks', 'categories'] as $page) {
            $this->send('GET', 'admin/' . $page)->assertStatus(200);
            $this->send('GET', "admin/{$page}/1")->assertStatus(200);
        }
    }

    public function testAjaxSearches(): void
    {
        $loan = $this->createLoan('2099-01-01', 2);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest']);

        $this->send('GET', 'admin/loans/new/books/search', ['param' => 'uji', 'memberUid' => $this->member['uid']])->assertSee('stock: "1"');
        $this->send('GET', 'admin/loans/new/members/search', ['param' => $this->member['uid']])->assertSee('Budi');
        $this->send('GET', 'admin/returns/new/search', ['param' => $loan['uid']])->assertSee($loan['uid']);
    }
}
