<?php

namespace App\Console\Commands;

use App\Mail\LibraryNotificationMail;
use App\Models\Notification;
use App\Services\NotificationDelivery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/** 05/12: send one sample library e-mail to check the Gmail SMTP settings. Nothing is saved. */
class MailTest extends Command
{
    protected $signature = 'mail:test {email : where to send the test}';

    protected $description = 'Send one test library e-mail (checks MAIL_* in .env)';

    public function handle(): int
    {
        if (! NotificationDelivery::mailReady()) {
            $this->error('MAIL_MAILER is "' . config('mail.default') . '" — set MAIL_MAILER=smtp then php artisan config:clear');

            return self::FAILURE;
        }
        $n = new Notification([
            'type' => 'due_soon',
            'title' => 'តេស្ត Email ពីបណ្ណាល័យ',
            'message' => 'បើអ្នកឃើញសារនេះ Email ដំណើរការហើយ ✅ (Test e-mail)',
            'link' => '/my-borrows',
        ]);
        try {
            Mail::to($this->argument('email'))->send(new LibraryNotificationMail($n, 'Test'));
        } catch (\Throwable $e) {
            $this->error('Failed: ' . $e->getMessage());
            $this->line('Gmail: use an App Password (not your normal password), MAIL_PORT=587, then php artisan config:clear');

            return self::FAILURE;
        }
        $this->info('Sent to ' . $this->argument('email') . ' from ' . config('mail.from.address') . ' — check Inbox / Spam.');
        $this->line('Member e-mails go out only for: ' . implode(', ', (array) config('mail.notify_types')));

        return self::SUCCESS;
    }
}
