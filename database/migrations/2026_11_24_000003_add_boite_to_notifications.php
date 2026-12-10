<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Boîte de réception : notifications marquées importantes ou archivées. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->timestamp('important_at')->nullable()->after('read_at');
            $table->timestamp('archived_at')->nullable()->after('important_at');
            $table->index(['user_id', 'archived_at', 'created_at'], 'idx_notifications_boite');
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex('idx_notifications_boite');
            $table->dropColumn(['important_at', 'archived_at']);
        });
    }
};
