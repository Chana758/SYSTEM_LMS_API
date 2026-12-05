<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A kiosk tablet joins with a 6-digit code from the admin (10 minutes, one use),
 * so nobody types a kiosk password at the door.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kiosk_devices', function (Blueprint $table) {
            $table->string('pair_code_hash', 64)->nullable()->index();
            $table->timestamp('pair_code_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('kiosk_devices', function (Blueprint $table) {
            $table->dropIndex(['pair_code_hash']);
            $table->dropColumn(['pair_code_hash', 'pair_code_expires_at']);
        });
    }
};
