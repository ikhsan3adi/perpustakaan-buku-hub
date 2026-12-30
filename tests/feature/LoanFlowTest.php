<?php

use App\Models\BookModel;
use App\Models\BookStockModel;
use App\Models\CategoryModel;
use App\Models\FineModel;
use App\Models\LoanModel;
use App\Models\MemberModel;
use App\Models\RackModel;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserModel;
use CodeIgniter\Shield\Test\AuthenticationTesting;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;

/**
 * @internal
 */
final class LoanFlowTest extends CIUnitTestCase
{
    use AuthenticationTesting;
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace;
    private array $book;
    private array $member;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        // Lihat SecurityTest: jangan pernah menyentuh database development.
        $config          = config('Database');
        $config->default = $config->tests;

        // CSRF diuji di SecurityTest.
        $filters                    = config('Filters');
        $filters->globals['before'] = array_values(array_diff($filters->globals['before'], ['csrf']));

        helper(['auth', 'upload']);

        $users = new UserModel();
        $users->save(new User(['username' => 'petugas', 'email' => 'petugas@example.com', 'password' => 'rahasia-sekali']));
        $this->user = $users->findById($users->getInsertID());
        $this->user->addGroup('admin');

        // Baris stok tambahan membuat book_stock.id berbeda dari books.id.
        $first = $this->createBook('buku-lain', 1);
        (new BookStockModel())->where('book_id', $first['id'])->delete();
        (new BookStockModel())->insert(['book_id' => $first['id'], 'quantity' => 1]);
        $this->book = $this->createBook('buku-uji', 3);

        $memberId     = (new MemberModel())->insert(['uid' => sha1('anggota'), 'first_name' => 'Budi', 'last_name' => 'Uji', 'email' => 'budi@example.com', 'phone' => '08123456', 'address' => 'Jalan Uji', 'date_of_birth' => '2000-01-01', 'gender' => 'Male']);
        $this->member = (new MemberModel())->find($memberId);
    }

    protected function tearDown(): void
    {
        foreach ((new LoanModel())->findAll() as $loan) {
            deleteLoansQRCode($loan['qr_code']);
        }

        foreach ((new MemberModel())->findAll() as $member) {
            deleteMembersQRCode($member['qr_code']);
        }

        auth()->logout();
        parent::tearDown();
    }

    private function createBook(string $slug, int $stock): array
    {
        $rackId     = (new RackModel())->insert(['name' => '1A', 'floor' => '1']);
        $categoryId = (new CategoryModel())->insert(['name' => 'Fiksi']);
        $id         = (new BookModel())->insert(['slug' => $slug, 'title' => $slug, 'author' => 'a', 'publisher' => 'p', 'isbn' => '1234567890', 'year' => '2024', 'rack_id' => $rackId, 'category_id' => $categoryId]);
        (new BookStockModel())->insert(['book_id' => $id, 'quantity' => $stock]);

        return (new BookModel())->find($id);
    }

    private function createLoan(string $dueDate, int $quantity = 1, ?string $returnDate = null): array
    {
        $id = (new LoanModel())->insert(['uid' => bin2hex(random_bytes(20)), 'book_id' => $this->book['id'], 'member_id' => $this->member['id'], 'quantity' => $quantity, 'loan_date' => '2025-01-01 08:00:00', 'due_date' => $dueDate, 'return_date' => $returnDate]);

        return (new LoanModel())->find($id);
    }

    private function send(string $method, string $path, array $data = []): TestResponse
    {
        // Validasi PUT membaca body mentah, sama seperti form dengan _method.
        if ($method === 'PUT') {
            $this->withBody(http_build_query($data));
            service('superglobals')->setRequestArray($data);
        }

        return $this->actingAs($this->user)->call($method, $path, $data);
    }

    private function borrow(int $quantity): TestResponse
    {
        return $this->send('POST', 'admin/loans', [
            'member_uid'        => $this->member['uid'],
            'slugs'             => ['buku-uji'],
            'quantity-buku-uji' => $quantity,
            'duration-buku-uji' => 7,
        ]);
    }

    public function testLoanCannotExceedRemainingStock(): void
    {
        $this->borrow(2);
        $this->assertSame(2, (new LoanModel())->borrowedQuantity($this->book['id']));

        $response = $this->borrow(2);
        $response->assertSee('Stok tidak mencukupi. Tersisa: 1');
        $this->assertSame(2, (new LoanModel())->borrowedQuantity($this->book['id']));

        $this->borrow(1);
        $this->assertSame(3, (new LoanModel())->borrowedQuantity($this->book['id']));
    }

    public function testConfirmationPageShowsRemainingStock(): void
    {
        $this->createLoan('2099-01-01', 2);

        $this->send('POST', 'admin/loans/new', ['member_uid' => $this->member['uid'], 'slugs' => ['buku-uji']])
            ->assertSee('Stok: 1');
    }

    public function testDaysLateCountsCalendarDays(): void
    {
        $this->assertSame(0, LoanModel::daysLate('2025-01-10', '2025-01-09 10:00:00'));
        $this->assertSame(0, LoanModel::daysLate('2025-01-10', '2025-01-10 23:59:59'));
        $this->assertSame(1, LoanModel::daysLate('2025-01-10', '2025-01-11 00:00:01'));
        $this->assertSame(31, LoanModel::daysLate('2025-01-10', '2025-02-10 08:00:00'));
    }

    public function testReturnOnDueDateHasNoFine(): void
    {
        $loan = $this->createLoan(date('Y-m-d'));
        $this->send('POST', 'admin/returns', ['loan_uid' => $loan['uid']]);

        $this->assertNotNull((new LoanModel())->find($loan['id'])['return_date']);
        $this->assertSame(0, (new FineModel())->countAllResults());
    }

    public function testLateReturnIgnoresClientDateAndFinesOnce(): void
    {
        $loan = $this->createLoan(date('Y-m-d', strtotime('-3 days')), 2);
        $data = ['loan_uid' => $loan['uid'], 'date' => '2020-01-01 00:00:00'];
        $this->send('POST', 'admin/returns', $data);

        try {
            $this->send('POST', 'admin/returns', $data);
            $this->fail('Pengembalian kedua seharusnya ditolak');
        } catch (PageNotFoundException) {
        }

        $fines = (new FineModel())->findAll();
        $this->assertCount(1, $fines);
        $this->assertSame(6000, (int) $fines[0]['fine_amount']);
        $this->assertStringStartsWith(date('Y-m-d'), (new LoanModel())->find($loan['id'])['return_date']);
    }

    public function testCancellingReturnRemovesFine(): void
    {
        $loan = $this->createLoan(date('Y-m-d', strtotime('-3 days')));
        $this->send('POST', 'admin/returns', ['loan_uid' => $loan['uid']]);
        $this->send('DELETE', 'admin/returns/' . $loan['uid']);

        $this->assertNull((new LoanModel())->find($loan['id'])['return_date']);
        $this->assertSame(0, (new FineModel())->countAllResults());
    }

    public function testListsFilterBeforePaginating(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->createLoan('2025-01-10', 1, '2025-01-09 10:00:00');
        }
        $active = $this->createLoan('2099-01-01');

        // Halaman pertama harus memuat pinjaman aktif walau 20 baris pertama sudah kembali.
        $this->send('GET', 'admin/loans')->assertSee($active['uid']);
        $this->send('GET', 'admin/loans', ['search' => 'Budi'])->assertSee($active['uid']);
        $this->send('GET', 'admin/returns')->assertDontSee($active['uid']);
        $this->send('GET', 'admin/returns', ['search' => 'Budi'])->assertDontSee($active['uid']);
    }

    public function testFinesListSeparatesPaidAndUnpaid(): void
    {
        $unpaid = $this->createLoan('2025-01-10', 1, '2025-01-12 10:00:00');
        $paid   = $this->createLoan('2025-01-10', 1, '2025-01-12 10:00:00');
        $zero   = $this->createLoan('2025-01-10', 1, '2025-01-10 10:00:00');
        (new FineModel())->insert(['loan_id' => $unpaid['id'], 'fine_amount' => 2000]);
        (new FineModel())->insert(['loan_id' => $paid['id'], 'fine_amount' => 2000, 'amount_paid' => 2000, 'paid_at' => '2025-01-12 10:00:00']);
        (new FineModel())->insert(['loan_id' => $zero['id'], 'fine_amount' => 0]);

        $list = $this->send('GET', 'admin/fines', ['search' => 'Budi']);
        $list->assertSee($unpaid['uid']);
        $list->assertDontSee($paid['uid']);
        $list->assertDontSee($zero['uid']);

        $this->send('GET', 'admin/fines', ['paid-off' => 'true'])->assertSee($paid['uid']);
        $this->send('GET', 'admin/returns/' . $unpaid['uid'])->assertSee('Menunggak');
    }

    public function testEditingMemberKeepsUid(): void
    {
        $this->send('PUT', 'admin/members/' . $this->member['uid'], ['first_name' => 'Badu', 'last_name' => 'Uji', 'email' => 'baru@example.com', 'phone' => '08999999', 'address' => 'Jalan Uji', 'date_of_birth' => '2000-01-01', 'gender' => '1']);

        $member = (new MemberModel())->find($this->member['id']);
        $this->assertSame('Badu', $member['first_name']);
        $this->assertSame($this->member['uid'], $member['uid']);
    }

    public function testCannotDeleteBookOrMemberWithActiveLoan(): void
    {
        $loan = $this->createLoan('2099-01-01');
        $this->send('DELETE', 'admin/books/buku-uji');
        $this->send('DELETE', 'admin/members/' . $this->member['uid']);
        $this->assertNotNull((new BookModel())->find($this->book['id']));
        $this->assertNotNull((new MemberModel())->find($this->member['id']));

        (new LoanModel())->update($loan['id'], ['return_date' => '2025-01-02 10:00:00']);
        $this->send('GET', 'admin/members/' . $this->member['uid'])->assertStatus(200);
        $this->send('DELETE', 'admin/books/buku-uji');
        $this->send('DELETE', 'admin/members/' . $this->member['uid']);
        $this->assertNull((new BookModel())->find($this->book['id']));
        $this->assertNull((new MemberModel())->find($this->member['id']));
    }
}
