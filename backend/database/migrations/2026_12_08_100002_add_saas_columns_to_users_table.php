<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * users 🌐 — Laravel की मौजूदा table में SaaS के लिए नए columns।
 * (tenant_id नहीं — एक user कई tenants में हो सकता है; जोड़ tenant_users से)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // पहले nullable, ताकि पुराने rows (अगर हों) पर migration fail न हो
            $table->ulid('ulid')->nullable()->after('id');
            $table->string('phone', 20)->nullable()->after('password');
            $table->string('avatar_path')->nullable()->after('phone');
            $table->boolean('is_super_admin')->default(false)->after('avatar_path');
            $table->foreignId('current_tenant_id')->nullable()->after('is_super_admin')
                ->constrained('tenants')->nullOnDelete();
            $table->string('status', 20)->default('active')->after('current_tenant_id');
            $table->text('two_factor_secret')->nullable()->after('status');
            $table->text('two_factor_recovery_codes')->nullable()->after('two_factor_secret');
            $table->timestamp('two_factor_confirmed_at')->nullable()->after('two_factor_recovery_codes');
            $table->timestamp('last_login_at')->nullable()->after('two_factor_confirmed_at');
            $table->string('last_login_ip', 45)->nullable()->after('last_login_at');
            $table->softDeletes();
        });

        // पुराने users को ULID देना, फिर column को NOT NULL + UNIQUE बनाना
        DB::table('users')->whereNull('ulid')->orderBy('id')->each(function ($user) {
            DB::table('users')->where('id', $user->id)->update(['ulid' => (string) Str::ulid()]);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->ulid('ulid')->nullable(false)->change();
            $table->unique('ulid');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('current_tenant_id');
            $table->dropUnique(['ulid']);
            $table->dropSoftDeletes();
            $table->dropColumn([
                'ulid', 'phone', 'avatar_path', 'is_super_admin', 'status',
                'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at',
                'last_login_at', 'last_login_ip',
            ]);
        });
    }
};
