<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * B8.3: a paid pass that opens every paid e-book.
 *  - ebooks.is_paid: default false, so every existing e-book stays free
 *  - ebook_plans: 1/3/6/12 months, a public price and a school price (whole Riel)
 *  - ebook_passes: one row per purchase (pending until the bank confirms, then active)
 *  - setting ebook_school_free (default on): verified students and teachers read paid books free
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ebooks', function (Blueprint $table) {
            $table->boolean('is_paid')->default(false)->after('license_type')->index();
        });

        // A public-domain book can never be sold (the app checks this too)
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE ebooks ADD CONSTRAINT ebooks_public_domain_not_paid CHECK (NOT (is_paid AND license_type = 'public_domain'))");
        }

        Schema::create('ebook_plans', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('months')->unique();
            $table->unsignedInteger('price_public_khr');
            $table->unsignedInteger('price_school_khr');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();
        DB::table('ebook_plans')->insert([
            ['months' => 1,  'price_public_khr' => 8000,  'price_school_khr' => 4000,  'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['months' => 3,  'price_public_khr' => 20000, 'price_school_khr' => 10000, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['months' => 6,  'price_public_khr' => 36000, 'price_school_khr' => 18000, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['months' => 12, 'price_public_khr' => 60000, 'price_school_khr' => 30000, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        Schema::create('ebook_passes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('ebook_plans');
            $table->unsignedSmallInteger('months');
            $table->unsignedInteger('amount_khr');
            $table->string('status', 10)->default('pending'); // pending | active
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'ends_at']);
        });

        if (! DB::table('settings')->where('key', 'ebook_school_free')->exists()) {
            DB::table('settings')->insert([
                'key'         => 'ebook_school_free',
                'value'       => 'true',
                'type'        => 'boolean',
                'group'       => 'ebook_settings',
                'description' => 'Verified students and teachers read paid e-books free',
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'ebook_school_free')->delete();

        Schema::dropIfExists('ebook_passes');
        Schema::dropIfExists('ebook_plans');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE ebooks DROP CONSTRAINT IF EXISTS ebooks_public_domain_not_paid');
        }

        Schema::table('ebooks', function (Blueprint $table) {
            $table->dropIndex(['is_paid']);
            $table->dropColumn('is_paid');
        });
    }
};
