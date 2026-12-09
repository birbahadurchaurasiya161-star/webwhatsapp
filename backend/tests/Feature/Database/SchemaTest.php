<?php

use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$tables = [
    'tenants', 'users', 'roles', 'permissions', 'role_permission', 'tenant_users',
    'subscription_plans', 'subscriptions', 'contacts', 'leads', 'lead_sources',
    'campaigns', 'campaign_recipients', 'whatsapp_accounts', 'whatsapp_numbers',
    'conversations', 'messages', 'teams', 'agents', 'agent_team',
    'integrations', 'webhook_events', 'audit_logs',
];

it('creates every table from the approved design', function () use ($tables) {
    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeTrue("Missing table: {$table}");
    }
});

it('has NOT NULL tenant_id on every tenant-owned table', function () {
    $tenantOwned = [
        'tenant_users', 'subscriptions', 'contacts', 'leads', 'lead_sources', 'campaigns',
        'campaign_recipients', 'whatsapp_accounts', 'whatsapp_numbers', 'conversations',
        'messages', 'teams', 'agents', 'integrations',
    ];

    foreach ($tenantOwned as $table) {
        $column = collect(Schema::getColumns($table))->firstWhere('name', 'tenant_id');
        expect($column)->not->toBeNull("{$table} has no tenant_id")
            ->and($column['nullable'])->toBeFalse("{$table}.tenant_id must be NOT NULL");
    }

    // Mixed tables: NULL allowed by design
    foreach (['roles', 'webhook_events', 'audit_logs'] as $table) {
        expect(collect(Schema::getColumns($table))->firstWhere('name', 'tenant_id')['nullable'])->toBeTrue();
    }
});

it('indexes tenant_id as the first column on every table that has it', function () {
    $missing = DB::select(<<<'SQL'
        SELECT DISTINCT c.table_name AS tbl FROM information_schema.columns c
        WHERE c.table_schema = DATABASE() AND c.column_name = 'tenant_id'
          AND NOT EXISTS (
            SELECT 1 FROM information_schema.statistics s
            WHERE s.table_schema = c.table_schema AND s.table_name = c.table_name
              AND s.column_name = 'tenant_id' AND s.seq_in_index = 1)
    SQL);

    expect($missing)->toBeEmpty();
});

it('seeds permissions, system roles and plans (no demo data outside local)', function () {
    $this->seed(DatabaseSeeder::class);

    expect(DB::table('permissions')->count())->toBe(52)
        ->and(DB::table('roles')->whereNull('tenant_id')->pluck('slug')->all())
        ->toEqualCanonicalizing(['owner', 'admin', 'manager', 'agent'])
        ->and(DB::table('subscription_plans')->pluck('slug')->all())
        ->toEqualCanonicalizing(['free', 'basic', 'pro', 'enterprise'])
        ->and(DB::table('tenants')->count())->toBe(0);   // DemoDataSeeder सिर्फ़ local में
});

it('can run the seeders twice without creating duplicates', function () {
    $this->seed(DatabaseSeeder::class);
    $this->seed(DatabaseSeeder::class);

    expect(DB::table('permissions')->count())->toBe(52)
        ->and(DB::table('roles')->count())->toBe(4)
        ->and(DB::table('subscription_plans')->count())->toBe(4);
});
