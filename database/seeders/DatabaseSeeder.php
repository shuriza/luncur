<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

/**
 * Local development seed.
 *
 * Deliberately minimal: one verified account so `composer setup` produces a
 * login without inventing projects, plans, or audit history. Nothing here
 * belongs in production, so the seeder never runs itself outside the local
 * environment — `php artisan migrate --seed` on a real installation must not
 * create a known account.
 */
class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            $this->command->warn('DatabaseSeeder dilewati: hanya untuk lingkungan lokal/pengujian.');

            return;
        }

        User::factory()->create([
            'name' => 'Akun Lokal',
            'email' => 'test@example.com',
        ]);

        $this->command->info('Akun lokal test@example.com dibuat (kata sandi: password).');
    }
}
