<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class SdsAdminSeeder extends Seeder
{
    /**
     * Seed the SDS Administrator account.
     */
    public function run(): void
    {
        if (User::where('role', User::ROLE_SDS_ADMIN)->exists()) {
            return;
        }

        $email = config('auth.bootstrap_admin_email');
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \RuntimeException('Set SDS_ADMIN_EMAIL to the administrator mailbox before seeding.');
        }

        User::firstOrCreate(
            [
                'username' => '12345',
                'role' => User::ROLE_SDS_ADMIN,
            ],
            [
                'name' => '',
                'email' => $email,
                'password' => Hash::make(\Illuminate\Support\Str::random(64)),
                'must_change_password' => true,
                'is_active' => true,
                'email_verified_at' => now(),
            ]
        );
    }
}