<?php

use App\Http\Controllers\Api\{
    AccountController, AuthController, AvatarController, BackupController,
    BookController, BookReviewController, BorrowController, CategoryController,
    ChatbotController,
    DashboardController, EbookController, EbookFavoriteController, FineController, PaymentController, CashClosingController,
    DepositController, LibrarianController, MemberAccountController, MemberController, MembershipTypeController, NotificationController, PreferenceController,
    RecommendationController,
    ReportController,
    ReservationController, ScanController, SettingController,BookCopyController,UserRoleController,
    RemoteScanController,
    KioskController, DoorController, VisitController, KioskDeviceController, KioskPairController, LoginLogController,
    ScanMemberController, TelegramController};
use Illuminate\Support\Facades\Route;

/*
|---------------
| API Routes
|---------------
*/

// PUBLIC (No auth:sanctum required) - Needed for Login/Register pages
Route::get('branding', [SettingController::class, 'branding']);

// 1. AUTH
// 05/12: staff invite links (public part: open the link, set e-mail + password)
Route::get('staff-invites/{token}/check', [\App\Http\Controllers\Api\StaffInviteController::class, 'check'])->middleware('throttle:20,1');
Route::post('staff-invites/{token}/accept', [\App\Http\Controllers\Api\StaffInviteController::class, 'accept'])->middleware('throttle:5,1');
Route::middleware(['auth:sanctum', 'role:admin'])->prefix('staff-invites')->group(function () {
    Route::get('/', [\App\Http\Controllers\Api\StaffInviteController::class, 'index']);
    Route::post('/', [\App\Http\Controllers\Api\StaffInviteController::class, 'store']);
    Route::delete('{invite}', [\App\Http\Controllers\Api\StaffInviteController::class, 'destroy']);
});

Route::prefix('auth')->group(function () {
    // Throttled per IP to stop password guessing (brute force): N attempts per minute.
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:5,1');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::get('config', [AuthController::class, 'config']);
    Route::post('activate', [AuthController::class, 'activate'])->middleware('throttle:5,1');

    // Forgot / reset password (frontend calls /auth/forgot-password and /auth/reset-password)
    Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
    Route::post('reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::post('logout-all', [AuthController::class, 'logoutAll']);
        Route::post('verify-password', [AuthController::class, 'verifyPassword'])->middleware('throttle:10,1');
        Route::get('my-login-logs', [LoginLogController::class, 'mine']);
        Route::get('me', [AuthController::class, 'me']);
        // 05/12: confirm the e-mail of a new sign-up (needed before the door opens)
        Route::post('email/send-code', [AuthController::class, 'sendEmailCode'])->middleware('throttle:3,1');
        Route::post('email/verify', [AuthController::class, 'verifyEmailCode'])->middleware('throttle:10,1');
        Route::post('change-password', [AuthController::class, 'changePassword']);
        Route::post('pin', [AuthController::class, 'setPin'])->middleware('throttle:5,1');

        // Telegram bot link + test message on every channel
        Route::get('telegram', [TelegramController::class, 'status']);
        Route::post('telegram/link', [TelegramController::class, 'link'])->middleware('throttle:10,1');
        Route::delete('telegram', [TelegramController::class, 'unlink']);
        Route::post('notify-test', [TelegramController::class, 'test'])->middleware('throttle:5,1');
        Route::put('profile/account', [AccountController::class, 'update']);
        Route::post('profile/avatar', [AvatarController::class, 'update']);
        Route::delete('profile/avatar', [AvatarController::class, 'destroy']);

        Route::get('profile/preferences', [PreferenceController::class, 'show']);
        Route::put('profile/preferences', [PreferenceController::class, 'update']);

        Route::get('qr-token/status', [AuthController::class, 'qrCardStatus']);
        Route::post('qr-token/revoke', [AuthController::class, 'revokeQrToken']);

        Route::middleware('role:admin,librarian')->group(function () {
            Route::post('users/{user}/qr-token/generate', [AuthController::class, 'generateQrTokenFor']);
            Route::get('pending-cards', [AuthController::class, 'pendingCards']);
            Route::post('users/{user}/reset-credentials', [MemberAccountController::class, 'resetCredentials']);
        });

        Route::middleware('role:admin')->post('create-librarian', [AuthController::class, 'createLibrarian']);
    });
});

// B6.5 public catalogue (no login): search books + see what is on the shelf
Route::middleware('throttle:60,1')->prefix('public')->group(function () {
    Route::get('books', [\App\Http\Controllers\Api\PublicCatalogController::class, 'index']);
    Route::get('books/{id}', [\App\Http\Controllers\Api\PublicCatalogController::class, 'show'])->whereNumber('id');
    Route::get('categories', [\App\Http\Controllers\Api\PublicCatalogController::class, 'categories']);
});

// 2. CATALOG & REVIEWS
Route::middleware('auth:sanctum')->group(function () {
    Route::prefix('books')->group(function () {
        Route::get('popular', [BookController::class, 'popular']);
        Route::get('/', [BookController::class, 'index']);
        Route::get('{book}', [BookController::class, 'show']);

        Route::get('{book}/reviews', [BookReviewController::class, 'index']);
        Route::post('{book}/reviews', [BookReviewController::class, 'store']);
        Route::delete('/reviews/{review}', [BookReviewController::class, 'destroy']);

        Route::middleware('role:admin,librarian')->group(function () {
            Route::post('/', [BookController::class, 'store']);
            Route::put('{book}', [BookController::class, 'update']);
            Route::post('{book}/add-copies', [BookController::class, 'addCopies']);
        });
        // 05/12: deleting cannot be undone → admin only
        Route::middleware('role:admin')->delete('{book}', [BookController::class, 'destroy']);
    });

    Route::prefix('categories')->group(function () {
        Route::get('/', [CategoryController::class, 'index']);
        Route::middleware('role:admin,librarian')->group(function () {
            Route::post('/', [CategoryController::class, 'store']);
            Route::put('{category}', [CategoryController::class, 'update']);
            Route::delete('{category}', [CategoryController::class, 'destroy']);
        });
    });
    Route::prefix('book-copies')->middleware('role:admin,librarian')->group(function () {
        // 05/12: barcode sticker printing
        Route::get('labels', [BookCopyController::class, 'labels']);
        Route::post('labels/printed', [BookCopyController::class, 'markLabelsPrinted']);
        Route::patch('{copy}', [BookCopyController::class, 'update']);
        Route::delete('{copy}', [BookCopyController::class, 'destroy']);
    });
});

// 3. CIRCULATION: BORROWS
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/my-borrows', [BorrowController::class, 'myBorrows']);
    Route::post('/borrows/{borrow}/renew', [BorrowController::class, 'renew']);

    Route::middleware('role:admin,librarian')->prefix('borrows')->group(function () {
        Route::get('/', [BorrowController::class, 'index']);
        Route::post('/', [BorrowController::class, 'store']);
        Route::get('{borrow}', [BorrowController::class, 'show']);
        Route::post('{borrow}/return', [BorrowController::class, 'returnBook']);
    });
});

// 4. CIRCULATION: RESERVATIONS
// - static paths (my-list, stats) are declared BEFORE {reservation}
// - whereNumber() stops "stats" / "my-list" being captured as an id
// - members can open + cancel THEIR OWN reservation (ReservationPolicy checks ownership)
// - only staff can list everything, see stats and fulfill
Route::middleware('auth:sanctum')->prefix('reservations')->group(function () {
    // Any authenticated user
    Route::get('my-list', [ReservationController::class, 'myReservations']);
    Route::post('/', [ReservationController::class, 'store'])->middleware('throttle:20,1');

    // Staff only (declared BEFORE {reservation})
    Route::middleware('role:admin,librarian')->group(function () {
        Route::get('/', [ReservationController::class, 'index']);
        Route::get('stats', [ReservationController::class, 'stats']);
        Route::post('{reservation}/fulfill', [ReservationController::class, 'fulfill'])->whereNumber('reservation');
    });

    // Owner or staff (ReservationPolicy decides)
    Route::get('{reservation}', [ReservationController::class, 'show'])->whereNumber('reservation');
    Route::post('{reservation}/cancel', [ReservationController::class, 'cancel'])->whereNumber('reservation');
});

// 4.5. DIGITAL LIBRARY: EBOOKS
Route::middleware('auth:sanctum')->prefix('ebooks')->group(function () {
    Route::get('/', [EbookController::class, 'index']);
    Route::get('categories', [EbookController::class, 'categories']); // before {ebook}
    Route::get('{ebook}', [EbookController::class, 'show']);
    // Token-protected files, permission checked on every request (no shareable signed links)
    Route::get('{ebook}/file', [EbookController::class, 'file']);          // reader, inline only
    Route::post('{ebook}/download', [EbookController::class, 'download']); // save, only if downloadable
    Route::get('{ebook}/progress', [EbookController::class, 'getProgress']);
    Route::put('{ebook}/progress', [EbookController::class, 'updateProgress']);
    Route::post('{ebook}/favorite', [EbookFavoriteController::class, 'toggle']);

    Route::middleware('role:admin,librarian')->group(function () {
        Route::post('/', [EbookController::class, 'store']);
        Route::put('{ebook}', [EbookController::class, 'update']);
        Route::delete('{ebook}', [EbookController::class, 'destroy']);
    });
});

Route::middleware('auth:sanctum')->get('/my-favorites', [EbookFavoriteController::class, 'index']);

// B8.3: e-book pass (one pass opens every paid e-book)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('ebook-plans', [\App\Http\Controllers\Api\EbookPassController::class, 'plans']);
    Route::get('my-ebook-pass', [\App\Http\Controllers\Api\EbookPassController::class, 'mine']);
    Route::post('ebook-plans/{plan}/khqr', [\App\Http\Controllers\Api\EbookPassController::class, 'buy'])->middleware('throttle:10,1');

    Route::middleware('role:admin')->group(function () {
        Route::put('ebook-plans/{plan}', [\App\Http\Controllers\Api\EbookPassController::class, 'updatePlan']);
        Route::get('ebook-settings', [\App\Http\Controllers\Api\EbookPassController::class, 'settings']);
        Route::put('ebook-settings', [\App\Http\Controllers\Api\EbookPassController::class, 'updateSettings']);
    });
});

// 5. USER MANAGEMENT
Route::middleware(['auth:sanctum', 'role:admin,librarian'])->prefix('members')->group(function () {
    Route::get('/', [MemberController::class, 'index']);
    Route::post('/', [MemberController::class, 'store']);
    Route::get('{member}', [MemberController::class, 'show']);
    Route::put('{member}', [MemberController::class, 'update']);
    // 05/12: delete / restore a member → admin only
    Route::middleware('role:admin')->delete('{member}', [MemberController::class, 'destroy']);
    Route::middleware('role:admin')->post('{id}/restore', [MemberController::class, 'restore']);
});

// 5.1. MEMBER ACCOUNTS (block 1: approval, import)
Route::middleware(['auth:sanctum', 'role:admin,librarian'])->prefix('member-accounts')->group(function () {
    Route::get('pending', [MemberAccountController::class, 'pending']);
    Route::post('import', [MemberAccountController::class, 'import'])->middleware('throttle:10,1');
    Route::post('{member}/approve', [MemberAccountController::class, 'approve']);
    Route::post('{member}/school-card', [MemberAccountController::class, 'schoolCard']);
    Route::post('{member}/reject', [MemberAccountController::class, 'reject']);
    Route::get('{member}/id-document', [MemberAccountController::class, 'idDocument']);
});

Route::middleware('auth:sanctum')->get('/member/profile', [MemberController::class, 'myProfile']);

// 5.6. MEMBERSHIP TYPES
Route::middleware('auth:sanctum')->group(function () {
    Route::get('membership-types', [MembershipTypeController::class, 'index']);

    Route::middleware('role:admin')->group(function () {
        Route::post('membership-types', [MembershipTypeController::class, 'store']);
        Route::put('membership-types/{membershipType}', [MembershipTypeController::class, 'update']);
        Route::delete('membership-types/{membershipType}', [MembershipTypeController::class, 'destroy']);
    });
});

Route::middleware(['auth:sanctum', 'role:admin'])->prefix('librarians')->group(function () {
    Route::get('/', [LibrarianController::class, 'index']);
    Route::post('/', [LibrarianController::class, 'store']);
    Route::get('{librarian}', [LibrarianController::class, 'show']);
    Route::put('{librarian}', [LibrarianController::class, 'update']);
    Route::delete('{librarian}', [LibrarianController::class, 'destroy']);
});
Route::middleware(['auth:sanctum', 'role:admin'])->patch('users/{user}/role', [UserRoleController::class, 'update']);

// 6. FINES
Route::middleware(['auth:sanctum', 'role:admin,librarian'])->prefix('fines')->group(function () {
    Route::get('/', [FineController::class, 'index']);
    Route::get('summary', [FineController::class, 'summary']);
    Route::post('/', [FineController::class, 'store']);
    Route::get('{fine}', [FineController::class, 'show']);
    Route::post('{fine}/pay', [FineController::class, 'pay']);
    Route::post('{fine}/waive', [FineController::class, 'waive']);
});

Route::middleware('auth:sanctum')->get('/my-fines', [FineController::class, 'myFines']);

// 9.1. PAYMENTS (Sam: KHQR via ABA PayWay, B5.1-B5.4)
Route::middleware('auth:sanctum')->group(function () {
    // Owner of the fine, or staff at the desk. Amount comes from the database.
    Route::post('fines/{fine}/khqr', [PaymentController::class, 'payFine'])->middleware('throttle:10,1');
    Route::get('payments/{payment}/status', [PaymentController::class, 'status'])->middleware('throttle:60,1');
    Route::get('payments/{payment}/receipt', [PaymentController::class, 'receipt']);
    Route::get('my-payments', [PaymentController::class, 'mine']);
    Route::get('payment-config', [PaymentController::class, 'config']);

    Route::middleware('role:admin,librarian')->group(function () {
        // 05/12: fine rules (staff read them to fill amounts; admin edits)
        Route::get('fine-rules', [\App\Http\Controllers\Api\FineRuleController::class, 'index']);
        Route::put('fine-rules', [\App\Http\Controllers\Api\FineRuleController::class, 'update'])->middleware('role:admin');
        Route::get('payments', [PaymentController::class, 'index']);
        Route::post('payments/counter', [PaymentController::class, 'counter'])->middleware('throttle:20,1');
        Route::post('payments/counter-cash', [PaymentController::class, 'counterCash'])->middleware('throttle:30,1');
        Route::post('payments/{payment}/simulate-paid', [PaymentController::class, 'simulatePaid']);
        // 06/12: Bakong cannot see same-bank KHQR payments (ACLEDA app → ACLEDA account): staff confirm after checking the bank app
        Route::post('payments/{payment}/confirm-received', [PaymentController::class, 'confirmReceived'])->middleware('throttle:10,1');

        // End-of-day cash close (once per staff per day, never edited)
        Route::get('cash-closing', [CashClosingController::class, 'show']);
        Route::post('cash-closing', [CashClosingController::class, 'store'])->middleware('throttle:10,1');
        Route::get('cash-closings', [CashClosingController::class, 'index']);
    });
});

// 9.2. DEPOSITS (external members, B6.2/B6.4)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('my-deposit', [DepositController::class, 'mine']);
    Route::post('members/{member}/deposit/khqr', [DepositController::class, 'khqr'])->middleware('throttle:10,1');

    Route::middleware('role:admin,librarian')->prefix('members/{member}/deposit')->group(function () {
        Route::get('/', [DepositController::class, 'show']);
        Route::post('require', [DepositController::class, 'require']);
        Route::post('cash', [DepositController::class, 'cash']);
        // 05/12: money going out → admin only
        Route::post('refund', [DepositController::class, 'refund'])->middleware('role:admin');
    });
});

// Called by PayWay's server (no login). The body is not trusted; we re-check with the bank.
Route::post('payments/payway/callback', [PaymentController::class, 'paywayCallback'])
    ->middleware('throttle:60,1')
    ->name('payments.payway.callback');

// 6.5. SCANNER
Route::middleware('auth:sanctum')->prefix('scan')->group(function () {
    Route::post('/', [ScanController::class, 'store']);

    Route::middleware('role:admin,librarian')->group(function () {
        // B4.3: member card at the desk
        Route::post('member', [ScanMemberController::class, 'show'])->middleware('throttle:60,1');
        Route::get('history', [ScanController::class, 'index']);
        Route::get('summary', [ScanController::class, 'summary']);
    });
});

// 6.6. REMOTE SCAN — use a phone as a barcode scanner for the laptop's Scanner page.
// The laptop (staff, logged in) creates a session and shows it as a QR code.
// The phone opens that link WITHOUT logging in: the random session id (UUID, 15 min)
// is the permission. Each scan is pushed to the laptop over Reverb (WebSocket).
Route::middleware(['auth:sanctum', 'role:admin,librarian'])
    ->post('remote-scan/session', [RemoteScanController::class, 'createSession']);

Route::middleware('throttle:60,1')->prefix('remote-scan/{sessionId}')
    ->whereUuid('sessionId')
    ->group(function () {
        Route::get('status', [RemoteScanController::class, 'status']);
        Route::post('submit', [RemoteScanController::class, 'submitScan']);
    });

// 7. SETTINGS & MISC
Route::middleware('auth:sanctum')->prefix('settings')->group(function () {
    Route::middleware('role:admin,librarian')->group(function () {
        Route::get('/', [SettingController::class, 'index']);
        Route::get('backup/history', [BackupController::class, 'index']);
    });

    Route::middleware('role:admin')->group(function () {
        Route::post('branding', [SettingController::class, 'updateBranding']);

        Route::get('backup/create', [BackupController::class, 'create']);

        Route::post('/', [SettingController::class, 'store']);
        Route::put('{setting}', [SettingController::class, 'update']);
        Route::delete('{setting}', [SettingController::class, 'destroy']);
    });
});

// 8. DASHBOARD
Route::middleware(['auth:sanctum', 'role:admin,librarian'])->prefix('dashboard')->group(function () {
    Route::get('/', [DashboardController::class, 'index']);
    Route::get('recent-activities', [DashboardController::class, 'recentActivities']);
    Route::get('revenue-chart', [DashboardController::class, 'revenueChart']);
});

// 9. NOTIFICATIONS
Route::middleware('auth:sanctum')->prefix('notifications')->group(function () {
    Route::get('/', [NotificationController::class, 'index']);
    Route::get('unread-count', [NotificationController::class, 'unreadCount']);
    Route::post('mark-all-read', [NotificationController::class, 'markAllRead']);
    Route::get('{notification}', [NotificationController::class, 'show']);
    Route::post('{notification}/read', [NotificationController::class, 'markRead']);
    Route::delete('{notification}', [NotificationController::class, 'destroy']);

    Route::middleware('role:admin,librarian')->post('/', [NotificationController::class, 'store']);
});

// 10. AI CHATBOT (throttled: each message can trigger several OpenAI calls)
Route::middleware(['auth:sanctum', 'throttle:20,1'])->prefix('chatbot')->group(function () {
    Route::get('history', [ChatbotController::class, 'index']);
    Route::post('/', [ChatbotController::class, 'store']);
    Route::delete('history', [ChatbotController::class, 'clear']);
});

// 11. AI RECOMMENDATIONS
Route::middleware('auth:sanctum')->prefix('recommendations')->group(function () {
    Route::get('/', [RecommendationController::class, 'index']);
    Route::post('{book}/click', [RecommendationController::class, 'markClicked']);
});

// 12. ADMIN REPORTS
Route::middleware(['auth:sanctum'])
    ->prefix('admin/reports')
    ->group(function () {
        Route::middleware('role:admin,librarian')->group(function () {
            Route::get('/borrow',    [ReportController::class, 'borrow']);
            Route::get('/fine',      [ReportController::class, 'fine']);
            Route::get('/user',      [ReportController::class, 'user']);
            Route::get('/stock',     [ReportController::class, 'stock']);
            Route::get('/',          [ReportController::class, 'index']);
        });

        Route::middleware('role:admin')->group(function () {
            Route::post('/export',   [ReportController::class, 'export']);
            Route::delete('/{id}',   [ReportController::class, 'destroy']);
        });
    });

// 13. LIBRARY DOOR: kiosk check-in/out, visits, door controller, login logs (B4.4-B4.9)
// A tablet joins with the admin's 6-digit code; it never uses /auth/login.
Route::post('kiosk/pair', [KioskPairController::class, 'pair'])->middleware('throttle:10,1');

Route::middleware(['auth:sanctum', 'role:kiosk'])->prefix('kiosk')->group(function () {
    Route::get('me', [KioskController::class, 'me']);
    Route::post('sign-out', [KioskPairController::class, 'signOut'])->middleware('throttle:5,1');
    Route::post('scan', [KioskController::class, 'scan'])->middleware('throttle:60,1');
    Route::post('guest', [KioskController::class, 'guest'])->middleware('throttle:20,1');
    Route::get('guests', [KioskController::class, 'guests']);
    Route::post('guests/{visit}/out', [KioskController::class, 'guestOut']);

    // Self-checkout (B4.16/17): card + PIN, then books
    Route::post('self/start', [KioskController::class, 'selfStart'])->middleware('throttle:20,1');
    Route::post('self/borrow', [KioskController::class, 'selfBorrow'])->middleware('throttle:60,1');
    Route::post('self/finish', [KioskController::class, 'selfFinish']);
});

// Telegram bot webhook (production); checked with TELEGRAM_WEBHOOK_SECRET
Route::post('telegram/webhook', [TelegramController::class, 'webhook'])->middleware('throttle:120,1');

// Door controller (ESP32 + relay) polls with its own key; no user login.
Route::get('door/{device}/poll', [DoorController::class, 'poll'])
    ->whereNumber('device')
    ->middleware('throttle:120,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('my-card/code', [VisitController::class, 'myCardCode'])->middleware('throttle:30,1');
    Route::get('my-visits', [VisitController::class, 'mine']);

    Route::middleware('role:admin,librarian')->group(function () {
        Route::get('visits', [VisitController::class, 'index']);
        Route::get('visits/stats', [VisitController::class, 'stats']);
        Route::post('visits/check-in', [VisitController::class, 'checkIn']);
        Route::post('visits/{visit}/check-out', [VisitController::class, 'checkOut']);
    });

    Route::middleware('role:admin')->group(function () {
        Route::get('kiosk-devices', [KioskDeviceController::class, 'index']);
        Route::post('kiosk-devices', [KioskDeviceController::class, 'store']);
        Route::put('kiosk-devices/{kioskDevice}', [KioskDeviceController::class, 'update']);
        Route::delete('kiosk-devices/{kioskDevice}', [KioskDeviceController::class, 'destroy']);
        Route::post('kiosk-devices/{kioskDevice}/pair-code', [KioskDeviceController::class, 'pairCode']);
        Route::post('kiosk-devices/{kioskDevice}/unpair', [KioskDeviceController::class, 'unpair']);
        Route::post('kiosk-devices/{kioskDevice}/door-key', [KioskDeviceController::class, 'doorKey']);
        Route::post('kiosk-devices/{kioskDevice}/test-door', [KioskDeviceController::class, 'testDoor']);
        Route::get('visit-settings', [KioskDeviceController::class, 'settings']);
        Route::put('visit-settings', [KioskDeviceController::class, 'updateSettings']);

        // 05/12: where KHQR money goes (៛ / $ accounts) and the librarian waive limit
        Route::get('payment-accounts', [\App\Http\Controllers\Api\PaymentAccountController::class, 'index']);
        Route::put('payment-accounts', [\App\Http\Controllers\Api\PaymentAccountController::class, 'update']);
        Route::put('payment-accounts/waive-limit', [\App\Http\Controllers\Api\PaymentAccountController::class, 'waive']);
        Route::delete('payment-accounts/{currency}', [\App\Http\Controllers\Api\PaymentAccountController::class, 'destroy'])->where('currency', 'KHR|USD|khr|usd');

        Route::get('login-logs', [LoginLogController::class, 'index']);
        Route::get('login-logs/summary', [LoginLogController::class, 'summary']);
    });
});
