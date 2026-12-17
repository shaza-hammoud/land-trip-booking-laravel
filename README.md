# Land Trip Booking System (PHP / Laravel / MySQL)

A structured **PHP & Laravel MVC** application repository implementing overland passenger trip management backed by **MySQL & Laravel Eloquent ORM**: customer deduplication across repeat bookings, trip scheduling, per-seat reservations, cancellations, passenger boarding attendance, and post-trip evaluations.

## Key Capabilities & Business Rules

1. **One Seat = One Identified Customer (Zero Redundant Tables):** Every row in `reservations` represents one reserved seat for one real person (`full_name`, `phone`, optional `email`, optional `seat_number`). The frontend supports booking multiple seats in one submission (e.g., adding companions or children under 16 who may share a guardian's phone/email), and the backend persists all seats atomically inside a single `DB::transaction()`.
2. **Returning Customer Deduplication (`Find-or-Create`):** Before inserting a reservation, `BookingService` looks up the passenger in `customers` by normalized `(full_name, phone)`—backed by a composite `UNIQUE(full_name, phone)` index in MySQL. Existing customers booking future trips are reused automatically without creating duplicate customer rows, while family members with distinct names can share a phone number or email freely.
3. **No Duplicate Seat for the Same Person on One Trip:** A customer cannot hold two confirmed seats within the same booking request or across separate requests on the same trip.
4. **Schedule Conflict Guard:** No customer can hold confirmed seats on **two different trips departing at the exact same date and time (`departure_at`)**, enforced via Eloquent relational checks (`whereHas`).
5. **Concurrent Overbooking & Seat-Number Protection:** All seat allocations execute inside `DB::transaction()` with row-level `lockForUpdate()` on the target trip so concurrent requests cannot oversell remaining seats or double-assign a `seat_number`.
6. **Per-Seat Attendance & Verified Evaluations:** Because every reservation maps 1-to-1 to a seated passenger, `attendances` tracks each individual passenger's boarding status (`present`/`absent`) cleanly via `reservation_id` (`unique`). Post-trip ratings (1–5) are accepted only after the trip is `completed` and only from customers verified as `present`.

## Scope & Domain Assumptions

- **In Scope:** Core trip scheduling, customer deduplication, multi-seat atomic reservations, schedule-conflict protection, cancellation seat release, individual boarding attendance, and verified post-trip evaluations.
- **Out of Scope (Designed for Future Integration):** User authentication/login (`Authentication / Roles`) and online payment gateways (`Payments`) are intentionally outside this core booking domain module and can be integrated via Laravel Breeze/Sanctum and a dedicated `payments` ledger in production deployments.

## Repository Structure

- `docs/architecture.md` — 5-table Entity-Relationship Diagram (ERD), MVC Request Lifecycle Sequence Diagram, and REST routes table.
- `database/migrations/` — Normalized 5-table MySQL schema migration (`customers`, `trips`, `reservations`, `attendances`, `evaluations`).
- `app/Models/` — Eloquent ORM models (`Customer`, `Trip`, `Reservation`, `Attendance`, `Evaluation`) with typed relationships and casts.
- `app/Services/BookingService.php` — Eloquent-backed domain service enforcing customer deduplication, seat capacity, duplicate-seat prevention, schedule-conflict protection, cancellation, attendance, and evaluation rules inside database transactions.
- `app/Http/Controllers/` — Base `Controller` plus thin MVC controllers (`TripController`, `ReservationController`) handling HTTP validation and delegating business logic to `BookingService`.
- `routes/web.php` — Clean RESTful web routes.
- `resources/views/trips/` — Blade templates (`index.blade.php` listing scheduled trips with detail links, and `show.blade.php` with the capacity-capped `+ Add Seat` / `Remove` reservation form, validation `old()` input preservation, and post-trip evaluation form). Operational endpoints (`PATCH /reservations/{reservation}/cancel` and `POST /reservations/{reservation}/attendance`) are exposed in `routes/web.php` and `ReservationController` for staff/operator workflows.

## Integration Setup (Core Laravel MVC Module)

> **Module Note:** This repository intentionally contains the clean **Core MVC domain layer** (`app/`, `database/migrations/`, `routes/`, `resources/views/`, `docs/`) without framework boilerplate (`vendor/`, `bootstrap/`, `artisan`) so reviewers can inspect the domain architecture directly.

To run inside a full Laravel 10/11 application with MySQL:

```bash
composer create-project laravel/laravel trip-portal
# Copy app/, database/migrations/, routes/web.php, and resources/views/trips/ into trip-portal/
cd trip-portal
php artisan migrate
php artisan serve
```
