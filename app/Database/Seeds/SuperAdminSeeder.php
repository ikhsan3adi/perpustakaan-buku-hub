<?php

namespace App\Database\Seeds;

use CodeIgniter\CLI\CLI;
use CodeIgniter\Database\Seeder;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserModel;

class SuperAdminSeeder extends Seeder
{
    protected UserModel $userModel;

    public function __construct()
    {
        $this->userModel = new UserModel;
    }

    public function run()
    {
        $existing = $this->userModel->findByCredentials(['email' => 'superadmin@admin.com']);

        if ($existing !== null) {
            return;
        }

        $password  = (string) env('SUPERADMIN_PASSWORD', '');
        $generated = $password === '';

        if ($generated) {
            $password = bin2hex(random_bytes(12));
        }

        $superAdminUser = new User([
            'username' => 'superadmin',
            'email'    => 'superadmin@admin.com',
            'password' => $password,
        ]);

        $this->userModel->save($superAdminUser);

        // To get the complete user object with ID, we need to get from the database
        $user = $this->userModel->findById($this->userModel->getInsertID());

        // Add user to superadmin group
        $user->addGroup('superadmin');

        // Activate user
        $user->activate();

        if ($generated && is_cli() && ENVIRONMENT !== 'testing') {
            CLI::write("Password superadmin (hanya ditampilkan sekali): {$password}", 'yellow');
        }
    }
}
