<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** Par défaut : données de référence uniquement. La démonstration se charge explicitement. */
    public function run(): void
    {
        $this->call(ReferenceDataSeeder::class);
    }
}
