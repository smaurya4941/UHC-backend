<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    /**
     * Seeds FICTIONAL demo data for local and staging only (RULE-GEN-02).
     */
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Demo seeders must never run in production.');
        }

        $this->call([
            DemoUserSeeder::class,
            DoctorSeeder::class,
            RentalSeeder::class,
            TestimonialSeeder::class,
        ]);
    }
}
