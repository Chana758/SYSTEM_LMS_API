<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * New sign-up rules (04/12/2026):
 *  - signing up = enter the library at once (no staff approval), after confirming the e-mail
 *  - borrowing = a one-time check at the desk for people who signed up themselves
 *    (ID card or letter + deposit for externals). Imported / staff-created members are trusted.
 *  - an e-mail on a school domain (set in Settings) is trusted as "from this school" at once
 *  - loan limits: teacher 3, student 2, external 1; externals keep 1 reservation at a time
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->timestamp('borrow_verified_at')->nullable()->after('status');
            $table->foreignId('borrow_verified_by')->nullable()->after('borrow_verified_at')
                ->constrained('users')->nullOnDelete();
            // staff | school_email | legacy
            $table->string('borrow_verified_via', 20)->nullable()->after('borrow_verified_by');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('email_code', 64)->nullable()->after('email_verified_at');
            $table->timestamp('email_code_expires_at')->nullable()->after('email_code');
            $table->unsignedSmallInteger('email_code_attempts')->default(0)->after('email_code_expires_at');
        });

        Schema::table('membership_types', function (Blueprint $table) {
            // null = the library-wide limit (config library.reservation.max_active_per_member)
            $table->unsignedSmallInteger('max_reservations')->nullable()->after('max_books');
        });

        // Nobody loses what they can do today: existing members may keep borrowing,
        // existing e-mails count as confirmed. Only people still "pending" must be checked.
        $pendingUserIds = DB::table('users')->where('status', 'pending')->pluck('id');

        DB::table('members')->whereNotIn('user_id', $pendingUserIds)
            ->update(['borrow_verified_at' => now(), 'borrow_verified_via' => 'legacy']);

        DB::table('users')->whereNull('email_verified_at')->update(['email_verified_at' => now()]);

        // Pending sign-ups may now come in; borrowing still waits for the desk check.
        DB::table('users')->where('status', 'pending')->update(['status' => 'active']);

        DB::table('settings')->where('key', 'registration_requires_approval')->update([
            'value'       => 'false',
            'description' => 'New accounts wait for staff approval before they can even enter (off = enter at once; borrowing still needs the desk check)',
            'updated_at'  => now(),
        ]);

        $settings = [
            ['school_student_domains', 'student.school.edu.kh', 'string', 'School e-mail domains of students, comma separated (e-mail confirmed = student of this school)'],
            ['school_staff_domains',   'school.edu.kh',         'string', 'School e-mail domains of teachers and staff, comma separated'],
        ];
        foreach ($settings as [$key, $value, $type, $description]) {
            if (! DB::table('settings')->where('key', $key)->exists()) {
                DB::table('settings')->insert([
                    'key' => $key, 'value' => $value, 'type' => $type, 'group' => 'auth_settings',
                    'description' => $description, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        // Sam 05/12: teacher 3 books, student 2, external 1 (and 1 reservation, no self-checkout)
        DB::table('membership_types')->where('code', 'teacher')->update(['max_books' => 3, 'updated_at' => now()]);
        DB::table('membership_types')->where('code', 'student')->update(['max_books' => 2, 'updated_at' => now()]);
        DB::table('membership_types')->where('code', 'external')->update([
            'max_books' => 1, 'max_reservations' => 1, 'self_checkout' => false, 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::table('membership_types', fn (Blueprint $table) => $table->dropColumn('max_reservations'));

        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['email_code', 'email_code_expires_at', 'email_code_attempts']));

        Schema::table('members', function (Blueprint $table) {
            $table->dropConstrainedForeignId('borrow_verified_by');
            $table->dropColumn(['borrow_verified_at', 'borrow_verified_via']);
        });

        DB::table('settings')->whereIn('key', ['school_student_domains', 'school_staff_domains'])->delete();
    }
};
