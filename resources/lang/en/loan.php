<?php

return [
    'UNPAID_FINES'      => 'Unpaid fines of :amount៛. Please pay before borrowing more.',
    'MAX_BOOKS'         => 'Already borrowing :max books. Please return some first.',
    'MEMBER_NOT_FOUND'  => 'Member not found.',
    'NOT_A_MEMBER'      => 'This card does not belong to a member.',
    'COPY_NOT_AVAILABLE' => 'This copy is not on the shelf.',

    // Self-checkout kiosk (B4.16/17)
    'SELF_NOT_HERE'           => 'This kiosk is not set up for self-checkout.',
    'SELF_NOT_MEMBER'         => 'This is not a member card. Please go to the desk.',
    'SELF_NOT_ALLOWED'        => '":type" members cannot borrow alone. Please borrow at the desk.',
    'SELF_NO_PIN'             => 'You have no PIN yet. Set a 4-digit PIN in the app (Profile) first.',
    'SELF_PIN_WRONG'          => 'Wrong PIN. :left tries left.',
    'SELF_PIN_LOCKED'         => 'PIN locked for :minutes minutes after too many wrong tries. Please go to the desk.',
    'SELF_SESSION_EXPIRED'    => 'Time is up. Please scan your card again.',
    'SELF_BOOK_NOT_FOUND'     => 'Book not found. Please scan the barcode on the book again.',
    'SELF_COPY_NOT_AVAILABLE' => '":title" cannot be borrowed (already on loan or missing). Please go to the desk.',
    'SELF_ALREADY_HAS'        => 'You already have ":title".',
    'SELF_RESERVED'           => '":title" is held for another member.',
    'SELF_BORROWED'           => 'Borrowed ":title"',
    'SELF_DONE'               => ':count book(s) borrowed. Thank you!',
    'SELF_DONE_NONE'          => 'No books borrowed.',
    'OVERDUE_BOOK'            => 'Please return the overdue book first: “:title” (:days days late).',
    'EXTERNAL_NEEDS_APPROVAL_DEPOSIT' => 'External members must be approved and pay the deposit at the desk first.',
    'SELF_NOT_ALLOWED_EXTERNAL'       => 'External members, please borrow your books at the desk.',
    'SELF_NOT_CHECKED_IN'             => 'Please scan your card at the entrance first, then you can borrow by yourself.',

    // Desk borrow / renew / return (CIR2)
    'ALREADY_BORROWED'     => 'This member has already borrowed this book.',
    'OUT_OF_STOCK'         => 'This book is currently out of stock.',
    'RESERVED_FOR_OTHER'   => 'This copy is reserved for another member. Please fulfill the reservation queue first.',
    'BORROWED'             => 'Book borrowed successfully.',
    'RENEW_NOT_YOURS'      => 'You are not authorized to renew this borrow.',
    'RENEW_NOT_ACTIVE'     => 'Only active borrows can be renewed.',
    'RENEW_OVERDUE'        => 'Overdue books cannot be renewed. Please return and pay fines first.',
    'RENEW_MAX'            => 'Maximum renewal limit (:max) reached.',
    'RENEW_RESERVED'       => 'Cannot renew — another member is waiting for this book.',
    'RENEWED'              => 'Book renewed successfully.',
    'ALREADY_RETURNED'     => 'This book has already been returned.',
    'RETURNED'             => 'Book returned successfully.',
    'RETURNED_WITH_FINES'  => 'Book returned successfully (Total fines: :amount៛).',

    // Notifications sent to the member (in the member's own language)
    'NOTIFY_BORROWED_TITLE'   => 'Book borrowed',
    'NOTIFY_BORROWED_MESSAGE' => 'You borrowed ":title". Due date: :date.',
    'NOTIFY_FINE_TITLE'       => 'You have a new fine',
    'NOTIFY_FINE_MESSAGE'     => 'A fine of :amount៛ was applied for ":title".',


];
