<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The 6-digit code that confirms a new member's e-mail. */
class EmailCodeMail extends Mailable
{
    public function __construct(public string $code, public string $name) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'លេខកូដបញ្ជាក់ Email: ' . $this->code);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.notification', with: [
            'title' => 'លេខកូដបញ្ជាក់ Email របស់អ្នក',
            'body'  => 'លេខកូដ៖ ' . $this->code . ' — ប្រើបានក្នុង 15 នាទី។ បើអ្នកមិនបានចុះឈ្មោះទេ សូមមិនអើពើសារនេះ។',
            'name'  => $this->name,
            'url'   => null,
            'site'  => config('app.name', 'Smart Nexus'),
        ]);
    }
}
