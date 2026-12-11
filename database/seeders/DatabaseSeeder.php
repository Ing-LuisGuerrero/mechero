<?php

namespace Database\Seeders;

use App\Actions\Teams\CreateTeam;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $owner = User::factory()->make([
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);
        $owner->save();
        app(CreateTeam::class)->handle($owner, 'Test restaurant');
    }
}
