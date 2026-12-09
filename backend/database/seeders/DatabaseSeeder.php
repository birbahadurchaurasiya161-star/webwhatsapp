<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * php artisan db:seed
 *
 * ध्यान दें: Laravel के default WithoutModelEvents trait को हटाया गया है —
 * हमारे models events पर निर्भर हैं (ULID बनाना, tenant_id भरना, default lead sources)।
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // हर environment में ज़रूरी (system data)
        $this->call([
            PermissionSeeder::class,
            RoleSeeder::class,
            SubscriptionPlanSeeder::class,
            AssetLibrarySeeder::class,
        ]);

        // सिर्फ़ local development में demo data
        if (app()->environment('local')) {
            $this->call(DemoDataSeeder::class);
        }
    }
}
