<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 05/12: the notifications "type" only allowed overdue/reservation/fine/system/announcement,
 * but staff alerts (staff, payment, review) and due-soon reminders use other types, so the
 * insert failed (e.g. sign-up returned a server error). Allow those types.
 */
return new class extends Migration
{
    private const TYPES = ['overdue', 'reservation', 'fine', 'system', 'announcement', 'staff', 'payment', 'review', 'due_soon', 'deposit'];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement('ALTER TABLE notifications DROP CONSTRAINT IF EXISTS notifications_type_check');
        DB::statement("ALTER TABLE notifications ADD CONSTRAINT notifications_type_check CHECK (type IN ('" . implode("','", self::TYPES) . "'))");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement('ALTER TABLE notifications DROP CONSTRAINT IF EXISTS notifications_type_check');
        DB::statement("ALTER TABLE notifications ADD CONSTRAINT notifications_type_check CHECK (type IN ('overdue','reservation','fine','system','announcement'))");
    }
};
