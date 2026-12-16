<?php

namespace Database\Seeders;

use App\Models\JobType;
use Illuminate\Database\Seeder;

class JobTypesSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $values = [
            'QAI',
            'Surveyor',
            'Assessor',
        ];

        foreach ($values as $value) {
            JobType::create([
                'type' => $value,
            ]);
        }
    }
}
