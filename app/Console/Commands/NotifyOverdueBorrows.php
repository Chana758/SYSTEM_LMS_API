<?php

namespace App\Console\Commands;

use App\Models\BorrowTransaction;
use App\Models\Fine;
use App\Models\Notification;
use App\Services\StaffAlert;
use Illuminate\Console\Command;

/**
 * Every morning (08:00, see Kernel):
 *  - each member with a late book gets ONE reminder per book per day (bell + their Telegram/e-mail),
 *  - each member whose book is due tomorrow gets a friendly reminder,
 *  - staff get ONE summary of every late book (bell + staff Telegram group).
 * 05/12: late = still out ("borrowed" or "overdue") and past the due date; Khmer text.
 */
class NotifyOverdueBorrows extends Command
{
    protected $signature = 'notifications:overdue
        {--no-staff : do not send the staff summary}
        {--resend-staff : send the staff summary again today (e.g. to test the Telegram group)}';

    protected $description = 'Remind members of late / due-tomorrow books and send staff a summary of late books';

    public function handle(): int
    {
        $late = BorrowTransaction::with(['member.user', 'bookCopy.book'])->late()->orderBy('due_date')->get();

        $sent = 0;
        foreach ($late as $borrow) {
            $userId = $borrow->member?->user_id;
            if (! $userId) {
                continue;
            }
            $title = $borrow->bookCopy?->book?->title ?? '';
            $days = max(1, (int) $borrow->due_date->copy()->startOfDay()->diffInDays(now()->startOfDay()));
            $fine = (float) Fine::where('borrow_id', $borrow->id)->where('reason', 'overdue')->where('status', 'unpaid')->value('amount');

            $already = Notification::where('user_id', $userId)
                ->where('type', 'overdue')
                ->where('link', '/my-borrows?loan=' . $borrow->id)
                ->whereDate('created_at', now()->toDateString())
                ->exists();
            if ($already) {
                continue;
            }

            Notification::create([
                'user_id' => $userId,
                'title'   => '⏰ សៀវភៅហួសកំណត់ ' . $days . ' ថ្ងៃ',
                'message' => "«{$title}» ត្រូវសងថ្ងៃ " . $borrow->due_date->format('d/m/Y') . '។'
                    . ($fine > 0 ? ' ពិន័យឥឡូវ ' . number_format($fine) . '៛ (កើនរាល់ថ្ងៃ)។' : '')
                    . ' សូមយកមកសងឆាប់ៗ — ពេលហួសកំណត់ ខ្ចីថ្មីមិនបានទេ។',
                'type'    => 'overdue',
                'link'    => '/my-borrows?loan=' . $borrow->id,
                'is_read' => false,
                'sent_at' => now(),
            ]);
            $sent++;
        }

        // Due tomorrow: one friendly reminder the day before
        $soon = BorrowTransaction::with(['member.user', 'bookCopy.book'])
            ->out()
            ->whereDate('due_date', now()->addDay()->toDateString())
            ->get();

        $reminded = 0;
        foreach ($soon as $borrow) {
            $userId = $borrow->member?->user_id;
            if (! $userId) {
                continue;
            }
            $title = $borrow->bookCopy?->book?->title ?? '';
            $already = Notification::where('user_id', $userId)
                ->where('type', 'due_soon')
                ->where('link', '/my-borrows?loan=' . $borrow->id)
                ->whereDate('created_at', now()->toDateString())
                ->exists();
            if ($already) {
                continue;
            }

            Notification::create([
                'user_id' => $userId,
                'title'   => '📅 ថ្ងៃស្អែកត្រូវសងសៀវភៅ',
                'message' => "សូមសង «{$title}» នៅថ្ងៃស្អែក (" . $borrow->due_date->format('d/m/Y') . ') ឬបន្តពេលខ្ចីក្នុង App។',
                'type'    => 'due_soon',
                'link'    => '/my-borrows?loan=' . $borrow->id,
                'is_read' => false,
                'sent_at' => now(),
            ]);
            $reminded++;
        }

        // Staff: one summary a day (bell + staff Telegram group), only when something is late
        if (! $this->option('no-staff') && $late->isNotEmpty()) {
            $already = Notification::where('type', 'overdue')
                ->where('notes', StaffAlert::MARK)
                ->whereDate('created_at', now()->toDateString())
                ->exists();
            if (! $already || $this->option('resend-staff')) {
                $people = $late->pluck('member_id')->unique()->count();
                $fines = (float) Fine::where('reason', 'overdue')->where('status', 'unpaid')
                    ->whereIn('borrow_id', $late->pluck('id'))->sum('amount');
                $lines = $late->take(8)->map(fn ($b) => '• ' . ($b->member?->user?->name ?? '?') . ' — '
                    . ($b->bookCopy?->book?->title ?? '') . ' (' . max(1, (int) $b->due_date->copy()->startOfDay()->diffInDays(now()->startOfDay())) . ' ថ្ងៃ)')
                    ->implode("\n");

                StaffAlert::send(
                    '⏰ សៀវភៅហួសកំណត់ថ្ងៃនេះ: ' . $late->count() . ' ក្បាល',
                    $people . ' នាក់ · ពិន័យមិនទាន់បង់ ' . number_format($fines) . "៛\n" . $lines
                        . ($late->count() > 8 ? "\n… និង " . ($late->count() - 8) . ' ទៀត' : ''),
                    '/overdue',
                    'overdue',
                );
            }
        }

        $this->info("Sent {$sent} overdue reminder(s), {$reminded} due-tomorrow reminder(s), late books: {$late->count()}.");

        return self::SUCCESS;
    }
}
