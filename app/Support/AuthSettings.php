<?php

namespace App\Support;

use App\Models\Setting;

/** Login/Register settings (B3.1) with safe defaults when a row is missing. */
class AuthSettings
{
    public static function registrationEnabled(): bool
    {
        return (bool) Setting::get('registration_enabled', true);
    }

    public static function registrationRequiresApproval(): bool
    {
        return (bool) Setting::get('registration_requires_approval', true);
    }

    public static function activationEnabled(): bool
    {
        return (bool) Setting::get('activation_enabled', true);
    }

    public static function sessionMemberDays(): int
    {
        return max(1, (int) Setting::get('session_member_days', 30));
    }

    public static function sessionStaffHours(): int
    {
        return max(1, (int) Setting::get('session_staff_hours', 8));
    }

    public static function idleLockMinutes(): int
    {
        return max(0, (int) Setting::get('idle_lock_minutes', 15));
    }

    /** School e-mail domains: a confirmed e-mail there = member of this school (K2). */
    public static function schoolStudentDomains(): array
    {
        return self::domains((string) Setting::get('school_student_domains', ''));
    }

    public static function schoolStaffDomains(): array
    {
        return self::domains((string) Setting::get('school_staff_domains', ''));
    }

    /** "student" / "teacher" when the e-mail is on a school domain, otherwise null. */
    public static function schoolTypeForEmail(string $email): ?string
    {
        $domain = strtolower(trim(substr(strrchr($email, '@') ?: '', 1)));
        if ($domain === '') {
            return null;
        }
        // Check students first: "student.school.edu.kh" also ends with "school.edu.kh"
        foreach (['student' => self::schoolStudentDomains(), 'teacher' => self::schoolStaffDomains()] as $type => $list) {
            if (in_array($domain, $list, true)) {
                return $type;
            }
        }

        return null;
    }

    private static function domains(string $value): array
    {
        return array_values(array_filter(array_map(
            fn ($d) => strtolower(trim(ltrim(trim($d), '@'))),
            explode(',', $value)
        )));
    }

    /** Public values the Login page and the staff screen lock need. */
    public static function publicConfig(): array
    {
        return [
            'registration_enabled' => self::registrationEnabled(),
            'activation_enabled'   => self::activationEnabled(),
            'idle_lock_minutes'    => self::idleLockMinutes(),
            'school_email_domains' => array_values(array_unique(array_merge(self::schoolStudentDomains(), self::schoolStaffDomains()))),
        ];
    }
}
