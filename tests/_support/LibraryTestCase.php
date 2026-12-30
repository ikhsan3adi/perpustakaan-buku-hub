<?php

namespace Tests\Support;

use App\Models\BookModel;
use App\Models\BookStockModel;
use App\Models\CategoryModel;
use App\Models\LoanModel;
use App\Models\MemberModel;
use App\Models\RackModel;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserModel;
use CodeIgniter\Shield\Test\AuthenticationTesting;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;

/**
 * Data awal bersama: satu petugas, satu anggota, dan buku 'buku-uji' berstok 3.
 */
abstract class LibraryTestCase extends CIUnitTestCase
{
    use AuthenticationTesting;
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace;
    protected array $book;
    protected array $member;
    protected User $user;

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

    protected function createBook(string $slug, int $stock): array
    {
        $rackId     = (new RackModel())->insert(['name' => '1A', 'floor' => '1']);
        $categoryId = (new CategoryModel())->insert(['name' => 'Fiksi']);
        $id         = (new BookModel())->insert(['slug' => $slug, 'title' => $slug, 'author' => 'a', 'publisher' => 'p', 'isbn' => '1234567890', 'year' => '2024', 'rack_id' => $rackId, 'category_id' => $categoryId]);
        (new BookStockModel())->insert(['book_id' => $id, 'quantity' => $stock]);

        return (new BookModel())->find($id);
    }

    protected function createLoan(string $dueDate, int $quantity = 1, ?string $returnDate = null): array
    {
        $id = (new LoanModel())->insert(['uid' => bin2hex(random_bytes(20)), 'book_id' => $this->book['id'], 'member_id' => $this->member['id'], 'quantity' => $quantity, 'loan_date' => '2025-01-01 08:00:00', 'due_date' => $dueDate, 'return_date' => $returnDate]);

        return (new LoanModel())->find($id);
    }

    protected function send(string $method, string $path, array $data = []): TestResponse
    {
        // Validasi PUT membaca body mentah, sama seperti form dengan _method.
        if ($method === 'PUT') {
            $this->withBody(http_build_query($data));
            service('superglobals')->setRequestArray($data);
        }

        return $this->actingAs($this->user)->call($method, $path, $data);
    }
}
