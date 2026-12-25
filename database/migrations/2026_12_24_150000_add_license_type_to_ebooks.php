<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * B8.1 + EB1: who owns the rights to an e-book decides whether it may be downloaded.
 *  - public_domain : free, may be downloaded
 *  - school        : the school's own material, free, may be downloaded
 *  - licensed      : an author's book under agreement (paid later, B8.2/B8.3); read online only
 *
 * New e-books are no longer downloadable unless staff tick the box.
 * Existing rows become "school" and keep their current download setting.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ebooks', function (Blueprint $table) {
            $table->enum('license_type', ['public_domain', 'school', 'licensed'])
                  ->default('school')
                  ->after('access_type')
                  ->index();
        });

        Schema::table('ebooks', function (Blueprint $table) {
            $table->boolean('is_downloadable')->default(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('ebooks', function (Blueprint $table) {
            $table->boolean('is_downloadable')->default(true)->change();
        });

        Schema::table('ebooks', function (Blueprint $table) {
            $table->dropIndex(['license_type']);
            $table->dropColumn('license_type');
        });
    }
};
