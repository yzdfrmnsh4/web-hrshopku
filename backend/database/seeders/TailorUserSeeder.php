<?php
namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

class TailorUserSeeder extends Seeder
{
    public function run()
    {
        User::updateOrCreate(
            ['email' => 'tailor@hrshopku.test'],
            [
                'name' => 'Penjahit',
                'password' => Hash::make('password'),
                'is_admin' => false,
                'role' => 'tailor',
            ]
        );
    }
}
