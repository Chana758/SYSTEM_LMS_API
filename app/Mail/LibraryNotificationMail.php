<?php

namespace App\Mail;

use App\Models\Notification;
use App\Services\NotificationDelivery;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class LibraryNotificationMail extends Mailable
{
    public function __construct(public Notification $notification, public string $name) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '[' . config('app.name', 'Smart Nexus') . '] ' . $this->notification->title);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.notification', with: [
            'title' => $this->notification->title,
            'body' => $this->notification->message,
            'name' => $this->name,
            'url' => $this->notification->link ? NotificationDelivery::appUrl($this->notification->link) : null,
            'site' => config('app.name', 'Smart Nexus'),
        ]);
    }
}
