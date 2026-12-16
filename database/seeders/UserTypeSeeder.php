<?php

namespace Database\Seeders;

use App\Models\UserType;
use Illuminate\Database\Seeder;

class UserTypeSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $values = [
            'Agility Eco',
            'Third-Party',
            'Installer',
            'Property Inspector',
            'Client',
            'TalkOne',
        ];

        foreach ($values as $value) {
            UserType::create([
                'name' => $value,
            ]);
        }
    }
}
