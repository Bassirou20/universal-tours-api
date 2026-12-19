<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Une demande reçue du site peut être une demande de démo : lien personnel vers la vidéo, envoyé par e-mail. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('access_requests', function (Blueprint $t) {
            $t->string('type', 10)->default('acces')->after('id')->index();
            $t->char('demo_token_hash', 64)->nullable()->unique();
            $t->timestamp('demo_expire_le')->nullable();
            $t->timestamp('demo_envoyee_le')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('access_requests', function (Blueprint $t) {
            $t->dropUnique(['demo_token_hash']);
            $t->dropIndex(['type']);
            $t->dropColumn(['type', 'demo_token_hash', 'demo_expire_le', 'demo_envoyee_le']);
        });
    }
};
