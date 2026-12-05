<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 05/12: fine rules set by the admin in Settings (damaged / lost book, and the library's own
 * list such as "lost card"). A fine from the list keeps its name in fines.title; its reason is "other".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fines', function (Blueprint $table) {
            $table->string('title', 120)->nullable()->after('reason');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE fines DROP CONSTRAINT IF EXISTS fines_reason_check');
            DB::statement("ALTER TABLE fines ADD CONSTRAINT fines_reason_check CHECK (reason IN ('overdue', 'damaged', 'lost', 'other'))");
        }

        // Same numbers the code used before, so nothing changes until the admin edits them
        DB::table('settings')->updateOrInsert(['key' => 'fine_rules'], [
            'value'       => json_encode([
                'damaged'        => 5000,
                'lost_default'   => 15000,
                'lost_use_price' => true,
                'lost_fee'       => 0,
                'others'         => [
                    ['label' => 'កាតបណ្ណាល័យបាត់', 'amount' => 2000],
                    ['label' => 'ធ្វើខូចស្លាកបាកូដ', 'amount' => 1000],
                ],
            ], JSON_UNESCAPED_UNICODE),
            'type'        => 'json',
            'group'       => 'payment_settings',
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'fine_rules')->delete();
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE fines DROP CONSTRAINT IF EXISTS fines_reason_check');
            DB::statement("ALTER TABLE fines ADD CONSTRAINT fines_reason_check CHECK (reason IN ('overdue', 'damaged', 'lost'))");
        }
        Schema::table('fines', function (Blueprint $table) {
            $table->dropColumn('title');
        });
    }
};
