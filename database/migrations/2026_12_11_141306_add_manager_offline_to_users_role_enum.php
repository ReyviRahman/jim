<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE users MODIFY COLUMN role ENUM('admin','pt','member','kasir_gym','sales','kasir_minum','head_coach','cleaning_service','manager_offline') NOT NULL DEFAULT 'member'");
    }

    public function down(): void
    {
        DB::table('users')->where('role', 'manager_offline')->update(['role' => 'kasir_gym']);

        DB::statement("ALTER TABLE users MODIFY COLUMN role ENUM('admin','pt','member','kasir_gym','sales','kasir_minum','head_coach','cleaning_service') NOT NULL DEFAULT 'member'");
    }
};
