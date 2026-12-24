<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CIR3: which librarian took the book back (librarian_id is who lent it).
 * Null for old loans, self-returns and returns by staff without a librarian profile.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('borrow_transactions', function (Blueprint $table) {
            $table->foreignId('returned_by')->nullable()->after('librarian_id')
                ->constrained('librarians')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('borrow_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('returned_by');
        });
    }
};
