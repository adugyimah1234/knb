<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $email = trim((string) config('retailpro.seed_admin.email'));
        $name = trim((string) config('retailpro.seed_admin.name'));
        $password = (string) config('retailpro.seed_admin.password');

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Set RETAILPRO_SEED_ADMIN_EMAIL to a valid administrator email address.');
        }

        if ($name === '') {
            throw new RuntimeException('Set RETAILPRO_SEED_ADMIN_NAME to the administrator name.');
        }

        if (strlen($password) < 16) {
            throw new RuntimeException('Set RETAILPRO_SEED_ADMIN_PASSWORD to a password of at least 16 characters.');
        }

        $this->call(RbacSeeder::class);
        $this->call(GhanaStandardTaxRatesSeeder::class);

        $admin = User::firstOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'role' => 'admin',
                'is_active' => true,
                'password' => $password,
            ],
        );

        if ($admin->role !== 'admin' || ! $admin->is_active) {
            throw new RuntimeException('The configured administrator account already exists but is not an active administrator.');
        }

        $this->command?->info("Administrator account is ready: {$email}");
    }
}
