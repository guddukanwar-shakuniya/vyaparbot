<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AdminUserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * @return void
     */
    public function run()
    {
        if (!User::where('email', 'admin@vyaparbot.in')->exists()) {
            User::create([
                'name' => 'Super Admin',
                'email' => 'admin@vyaparbot.in',
                'password' => Hash::make('password'), // Default password
                'type' => 'admin',
                'email_verified_at' => now(),
                'webhookurl' => env('API_HOST') . 'api/inbox/webhook/' . Str::random(32),
            ]);
            $this->command->info('Admin user created successfully.');
        } else {
            $this->command->info('Admin user already exists.');
        }
    }
}
