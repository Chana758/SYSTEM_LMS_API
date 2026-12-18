# Smart Nexus LMS: Library Management REST API

REST API for **Smart Nexus**, a bilingual (Khmer / English) library management system for a university or school library.
It runs the front of the library: the door, the desk and the cash box, as well as the catalogue, members, loans, reservations, fines and reports.

Built with **Laravel 13**, **PostgreSQL**, **Sanctum** and **Laravel Reverb**. Case study: a university library in Phnom Penh (practicum by Sam Channa and Vyza).

- **Live API:** [smart-nexus-api.onrender.com/api/public/books](https://smart-nexus-api.onrender.com/api/public/books) (public catalogue, sample data). It runs on a free server that sleeps when nobody uses it: the first request can take about a minute.
- Frontend (Vue 3): [Chana758/SYSTEM_LMS](https://github.com/Chana758/SYSTEM_LMS)

---

## Features

**Accounts and security**
- Register, log in, activate, forgot / reset password. Sanctum tokens expire by role (30 days for members, 8 hours for staff).
- Roles `admin`, `librarian`, `member`, checked on every route; policies check ownership.
- Staff invites, forced password change, PIN with lockout (5 wrong tries → 15 minutes), login log.

**Catalogue and members**
- Books, categories, copies, barcode labels, reviews (only by members who borrowed the book).
- Public catalogue without login (`/api/public/*`, safe fields only, rate limited).
- Membership types (loan limit, deposit), member import from Excel, self sign-up from a QR poster, card approval and batch card printing.

**Circulation**
- One `LoanPolicy` for every place a book is lent: desk, scanner and self-checkout.
- An overdue book blocks new loans and reservations. Renewal is blocked when someone is waiting.
- Reservation queue; a ready book is kept for 3 days, then passes to the next member.
- Overdue fines are charged daily while the book is still out (amount per day set in Settings).

**Door and self-service**
- Tablet kiosk at the door: check-in / check-out, people inside, free seats.
- The kiosk is paired with a one-time 6-digit code (10 minutes); no shared password.
- Member card QR changes every 60 seconds; the student card can also be used.
- Self-checkout with card + PIN. ESP32 door lock notes in `docs/hardware/`.

**Money**
- Fines, deposits and desk sales paid by **KHQR** (Riel or Dollar) or cash; daily cash closing.
- The KHQR is built from the library's bank QR (`BAKONG_KHQR_TEMPLATE`) with the exact amount, a bill number and a 10-minute expiry.
- A payment is marked paid only when Bakong confirms it (`check_transaction_by_md5`). Amount and currency must match; a payment is applied once (row lock).
- A same-bank transfer (e.g. ACLEDA app → ACLEDA account) never reaches Bakong: staff confirm it with the bank reference, which is logged and sent to the admins.

**Notifications**
- In-app bell for everyone (Reverb, real time).
- E-mail to members for 4 events: due soon, overdue, reservation ready, fine. Subject prefix `[Smart Nexus]`.
- Telegram is for the **staff group only**: payments, daily cash closing, new members, daily summary.
- Staff can message members by app, e-mail or both.

**Reports and admin**
- Dashboard and reports (loans, fines, members, stock, revenue in ៛/$, visits by hour), export PDF / Excel.
- Settings, backup / restore, demo mode.

**AI book recommendations** (✅ done · 🚧 in progress · 📋 planned)

A hybrid recommender. The engine is written in the app (no outside model decides which books to show); Groq only phrases the answer.

| Part | How it works | Status |
|---|---|---|
| Collaborative filtering | Item-based: cosine similarity between books, from who borrowed, reserved, rated or read them. Stored in `book_similarities` | 📋 |
| Content similarity | Character n-gram TF-IDF on title, author, category and description; works for Khmer, which has no spaces between words | 📋 |
| Hybrid score | `0.5 × collaborative + 0.3 × content + 0.2 × popular in the member's major and year` | 🚧 first version ranks by borrowed categories |
| Cold start | New members: content + popular in their major and year | 📋 |
| Rules | Skip books already borrowed, on loan or marked 👎; books on the shelf first | 📋 |
| Reasons in Khmer | Taken from the part that scored highest ("because you borrowed …") | 📋 |
| Course reading lists | `courses` and `course_books`; books for the member's courses rank first | 📋 |
| Thesis helper | Topic in Khmer or English → books and past theses | 📋 |
| Ask AI | Chatbot with tools (`search_books`, `recommend_books`) that answer only from the catalogue | 🚧 prototype with `search_books` |
| Books to buy | High demand, few copies, and searches with no result (`search_logs`) | 📋 |
| Evaluation | Leave-one-out Hit Rate@10 and Precision@5 against random, most popular and same-category baselines; clicks per suggestion | 📋 |
| Privacy | Members can turn recommendations off | 📋 |

Results are cached per member for 6 hours (the free server sleeps, so nothing runs at night) and can be rebuilt from the admin page.

**E-books and theses**

| Part | Status |
|---|---|
| Upload, read, progress, favourites | ✅ first version |
| One policy for list, show, stream and download: `public`, `member_only`, `in_library` (library network), `abstract_only` | 🚧 the list filters; show and stream checks come next |
| Signed stream links (short-lived), watermark data (name, ID, time), downloads off by default, reading log | 🚧 signed links |
| Bookmarks and "continue reading" | 🚧 progress is saved |
| Thesis repository (`theses`): student, supervisor, year, faculty, major, abstract, keywords | 📋 |
| Files in cloud storage (Cloudflare R2), so they survive restarts | 📋 |

---

## Tech stack

| Area | Tools |
|---|---|
| Language and framework | PHP 8.4, Laravel 13 |
| Database | PostgreSQL (Neon in development) |
| Auth | Laravel Sanctum |
| Real time | Laravel Reverb |
| Payments | Bakong Open API (KHQR), ABA PayWay driver (optional) |
| Messaging | SMTP mail, Telegram Bot API |
| PDF and Excel | barryvdh/laravel-dompdf, maatwebsite/excel |
| AI | Groq API via the Laravel HTTP client |

---

## API overview

All routes are in `routes/api.php` and start with `/api`. Almost every route needs `Authorization: Bearer <token>`. "Staff" means `admin` or `librarian`.

| Area | Prefix | Who |
|---|---|---|
| Auth | `/auth`, `/me`, `/profile`, `/pin` | Guest, then logged in |
| Public catalogue | `/public` | Anyone |
| Books, categories, copies, labels | `/books`, `/categories`, `/book-copies`, `/labels` | Everyone reads, staff edit |
| Loans and reservations | `/borrows`, `/reservations`, `/self` | Staff; members (own) |
| Members and staff | `/members`, `/membership-types`, `/staff-invites`, `/import` | Staff, admin |
| Door and kiosk | `/door`, `/kiosk`, `/kiosk-devices`, `/visits`, `/visit-settings` | Kiosk device, staff |
| Fines and payments | `/fines`, `/fine-rules`, `/payments`, `/cash`, `/cash-closings`, `/my-payments` | Staff; members (own) |
| E-books and theses | `/ebooks`, `/my-list`, `/theses` (planned) | Everyone reads (by access level), staff edit |
| Dashboard and reports | `/dashboard`, `/reports`, `/login-logs` | Staff, admin |
| Notifications | `/notifications`, `/telegram` | Everyone; staff send |
| AI | `/chatbot`, `/recommendations`, `/books/{book}/similar`, `/courses`, `/ai/*` (planned) | Logged in; `/admin/ai/*` for admin |
| Settings, backup | `/settings`, `/backup`, `/branding` | Admin |

---

## Getting started

### Requirements
- PHP 8.4 and Composer
- PostgreSQL 14+ (local, or a Neon branch)

### Install

```bash
git clone https://github.com/Chana758/SYSTEM_LMS_API.git
cd SYSTEM_LMS_API
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan storage:link
```

### `.env`

| Variable | What to put |
|---|---|
| `DB_*` | Your PostgreSQL connection |
| `ADMIN_NAME`, `ADMIN_EMAIL`, `ADMIN_PASSWORD` | The first admin account, created by the seeder |
| `FRONTEND_URL` | The frontend address, for CORS and links |
| `REVERB_APP_*` | Any values; the frontend needs the same app key |
| `MAIL_*` | SMTP account (e.g. a Gmail app password, one per project) |
| `MAIL_NOTIFY_TYPES` | Optional; default `due_soon,overdue,reservation,fine` |
| `PAYMENT_DRIVER` | `bakong`, `payway` or `fake` (no real money) |
| `BAKONG_TOKEN`, `BAKONG_KHQR_TEMPLATE` | Bakong API token and the text of the library's bank KHQR |
| `TELEGRAM_BOT_TOKEN`, `TELEGRAM_STAFF_CHAT_ID` | Bot and staff group; `TELEGRAM_FOR_MEMBERS=false` keeps it staff-only |
| `GROQ_API_KEY` | Optional, only for the AI assistant |

Never commit `.env`. Bakong answers only from a Cambodian IP, so deploy the API on a server in Cambodia.

### Run (four terminals)

```bash
php artisan serve              # API on http://127.0.0.1:8000
php artisan reverb:start       # real time on port 8080
php artisan schedule:work      # scheduled jobs (needed for KHQR payments)
php artisan telegram:poll      # staff Telegram bot (run only one)
```

---

## Deployment (portfolio demo)

The demo API runs on **Render** (free plan, Docker) with a separate **Neon** PostgreSQL database that holds only sample data.

| File | What it does |
|---|---|
| `render.yaml` | Render Blueprint: service, region and environment variables (secrets are typed in Render, never in Git) |
| `Dockerfile` | Builds the server: PHP 8.4, Apache, extensions, Composer packages |
| `deploy/render/start.sh` | On every start: cache config and routes, run migrations, load the demo data, start Apache |
| `deploy/render/apache.conf`, `php.ini` | Web server and PHP limits for a 512 MB server |

`DEMO_MODE=true` makes the demo accounts read-only and turns off sign-up and password reset. The demo seeder runs only on the database named in `DEMO_DATABASE_NAME`.
Not active on the free demo: real-time events (Reverb), scheduled jobs, e-mail, Telegram and real KHQR payments.

---

## Scheduled jobs

`schedule:work` (or a cron calling `schedule:run`) runs these:

| Command | When | What it does |
|---|---|---|
| `payments:sweep-khqr` | every minute | Ask Bakong about recent unpaid KHQR payments, so a payment counts even if the payer closed the screen |
| `visits:close-forgotten` | every 15 minutes | Close visits of people who forgot to scan out |
| `reservations:expire` | 00:05 | Expire reservations and pass the book to the next member |
| `members:expire` | 00:10 | Expire memberships past their end date |
| `fines:accrue-overdue` | 00:15 | Add the daily overdue fine |
| `notifications:overdue` | 08:00 | Overdue reminders and the staff summary |
| `payments:check-bakong-token` | 08:30 | Warn staff before the Bakong token expires |

## Check commands

| Command | What it does |
|---|---|
| `php artisan mail:test you@example.com` | Send a test e-mail |
| `php artisan telegram:test` | Send a test message to the staff group |
| `php artisan payments:khqr-check` | Check the KHQR template (Riel and Dollar) |
| `php artisan payments:khqr-debug` | Ask Bakong about the latest payments |
| `php artisan door:simulate {device}` | Simulate door scans for a kiosk |
| `php artisan demo:test-kit` | Create four test people |

---

## Tests

`tests/Feature/KhqrPaymentFlowTest.php` runs the whole KHQR flow with Bakong and Telegram faked (no real money): valid QR, not paid, paid once with one alert, payer closed the screen, late payment, wrong amount, wrong currency, same-bank staff confirm, double payment.

It runs only on a database whose name ends in `_test`:

```bash
DB_DATABASE=lms_test php artisan test --filter=KhqrPaymentFlowTest
```

---

## Team

- **Sam Channa**: backend and frontend (auth, fines and KHQR, door and kiosk, loans, notifications)
- **Vyza**: members and catalogue (MEM1, MEM2, CAT1, CAT2), testing

ITE students at the Royal University of Phnom Penh · GitHub [@Chana758](https://github.com/Chana758) · csam26176@gmail.com
