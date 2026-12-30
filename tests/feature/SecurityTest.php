<?php

use App\Database\Seeds\SuperAdminSeeder;
use App\Models\BookModel;
use App\Models\CategoryModel;
use App\Models\RackModel;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Security\Exceptions\SecurityException;
use CodeIgniter\Shield\Models\UserModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * @internal
 */
final class SecurityTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace;

    protected function setUp(): void
    {
        parent::setUp();

        // Model aplikasi memakai grup 'default'; arahkan ke database tes
        // agar tes tidak pernah menyentuh database development. Harus setelah
        // parent::setUp() karena di sana config di-reset.
        $config          = config('Database');
        $config->default = $config->tests;
    }

    protected function tearDown(): void
    {
        unset($_ENV['SUPERADMIN_PASSWORD']);
        parent::tearDown();
    }

    public function testPublicRegistrationPageIsClosed(): void
    {
        $this->expectException(PageNotFoundException::class);
        $this->get('register');
    }

    public function testLoginPageStillRenders(): void
    {
        $this->get('login')->assertStatus(200);
    }

    public function testPostWithoutCsrfTokenIsRejected(): void
    {
        $this->expectException(SecurityException::class);
        $this->post('login', ['email' => 'a@b.test', 'password' => 'x']);
    }

    public function testPublicBookPageEscapesOutput(): void
    {
        $payload = '"><script>alert(1)</script>';

        $rackId     = (new RackModel())->insert(['name' => '1A', 'floor' => '1']);
        $categoryId = (new CategoryModel())->insert(['name' => 'Test']);
        (new BookModel())->insert([
            'slug'        => 'xss-1',
            'title'       => $payload,
            'author'      => 'a',
            'publisher'   => 'p',
            'isbn'        => '1234567890',
            'year'        => '2024',
            'rack_id'     => $rackId,
            'category_id' => $categoryId,
        ]);

        $body = $this->get('book', ['search' => $payload])->response()->getBody();

        // Muncul dua kali: isian pencarian dan judul buku.
        $this->assertStringNotContainsString($payload, $body);
        $this->assertSame(2, substr_count($body, esc($payload)));
    }

    public function testSeederUsesConfiguredPassword(): void
    {
        $_ENV['SUPERADMIN_PASSWORD'] = 'kata-sandi-uji-coba';
        $this->seed(SuperAdminSeeder::class);

        $this->assertTrue(password_verify('kata-sandi-uji-coba', $this->superAdminHash()));
    }

    public function testSeederNeverFallsBackToKnownPassword(): void
    {
        $_ENV['SUPERADMIN_PASSWORD'] = '';
        $this->seed(SuperAdminSeeder::class);

        $this->assertFalse(password_verify('superadmin', $this->superAdminHash()));
    }

    private function superAdminHash(): string
    {
        return (new UserModel())->findByCredentials(['email' => 'superadmin@admin.com'])->password_hash;
    }
}
