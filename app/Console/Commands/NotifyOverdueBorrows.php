<?php

namespace App\Console\Commands;

use App\Models\BorrowTransaction;
use App\Models\Notification;
use Illuminate\Console\Command;

class NotifyOverdueBorrows extends Command
{
    protected $signature = 'notifications:overdue';
    protected $description = 'Send overdue reminder notifications to members with overdue books';

    public function handle(): int
    {
        $overdue = BorrowTransaction::with(['member.user', 'bookCopy.book'])
            ->where('status', 'borrowed')
            ->where('due_date', '<', now())
            ->get();

        $sent = 0;
        foreach ($overdue as $borrow) {
            $alreadyNotifiedToday = Notification::where('user_id', $borrow->member->user_id)
                ->where('type', 'overdue')
                ->where('message', 'like', "%{$borrow->bookCopy->book->title}%")
                ->whereDate('created_at', now()->toDateString())
                ->exists();

            if ($alreadyNotifiedToday) {
                continue;
            }

            Notification::create([
                'user_id' => $borrow->member->user_id,
                'title'   => 'Overdue book reminder',
                'message' => "\"{$borrow->bookCopy->book->title}\" was due on " . $borrow->due_date->format('M d, Y') . '. Please return it as soon as possible.',
                'type'    => 'overdue',
                'link'    => '/my-borrows',
                'is_read' => false,
                'sent_at' => now(),
            ]);
            $sent++;
        }

        // Due tomorrow: one friendly reminder the day before (also sent to Telegram / e-mail)
        $soon = BorrowTransaction::with(['member.user', 'bookCopy.book'])
            ->where('status', 'borrowed')
            ->whereDate('due_date', now()->addDay()->toDateString())
            ->get();

        $reminded = 0;
        foreach ($soon as $borrow) {
            if (! $borrow->member?->user_id) {
                continue;
            }
            $title = $borrow->bookCopy?->book?->title ?? '';
            $already = Notification::where('user_id', $borrow->member->user_id)
                ->where('type', 'due_soon')
                ->where('message', 'like', '%' . $title . '%')
                ->whereDate('created_at', now()->toDateString())
                ->exists();
            if ($already) {
                continue;
            }

            Notification::create([
                'user_id' => $borrow->member->user_id,
                'title'   => 'ថ្ងៃស្អែកត្រូវសងសៀវភៅ',
                'message' => "សូមសង «{$title}» នៅថ្ងៃស្អែក (" . $borrow->due_date->format('d/m/Y') . ') ឬបន្តពេលខ្ចីក្នុង App។',
                'type'    => 'due_soon',
                'link'    => '/my-borrows',
                'is_read' => false,
                'sent_at' => now(),
            ]);
            $reminded++;
        }

        $this->info("Sent {$sent} overdue reminder(s), {$reminded} due-tomorrow reminder(s).");
        return self::SUCCESS;
    }
}