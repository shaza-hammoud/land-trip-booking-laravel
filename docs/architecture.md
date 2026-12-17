# System Architecture — Land Trip Booking System

## Entity-Relationship Diagram (5 Normalized Tables)

Each `RESERVATIONS` row represents **one reserved seat for one identified customer** on a trip. A user may submit multiple seats from the booking form (adding companions or children via the `+ Add Seat` UI), and each person is resolved against `CUSTOMERS` by composite `UNIQUE(full_name, phone)`—reusing existing customer records on future bookings without creating duplicates while allowing family members or minors under 16 to share a guardian's phone or email.

> **Composite & Single-Column Unique Constraints:**
> - `CUSTOMERS`: composite `UNIQUE(full_name, phone)` *(neither `full_name` nor `phone` is unique alone; `email` is nullable and non-unique)*.
> - `TRIPS`: `UNIQUE(route_code)`.
> - `ATTENDANCES`: `UNIQUE(reservation_id)` *(1-to-0..1 per seat reservation)*.
> - `EVALUATIONS`: composite `UNIQUE(trip_id, customer_id)` *(at most one review per customer per trip)*.

```mermaid
erDiagram
    CUSTOMERS ||--o{ RESERVATIONS : places
    TRIPS ||--o{ RESERVATIONS : receives
    RESERVATIONS ||--o| ATTENDANCES : tracks
    CUSTOMERS ||--o{ EVALUATIONS : submits
    TRIPS ||--o{ EVALUATIONS : receives

    CUSTOMERS {
        bigint id PK
        string full_name "Composite UK (full_name, phone)"
        string phone "Composite UK (full_name, phone)"
        string email "Nullable"
    }
    TRIPS {
        bigint id PK
        string route_code UK
        string origin
        string destination
        datetime departure_at
        int total_seats
        decimal fare_usd
        string status
    }
    RESERVATIONS {
        bigint id PK
        bigint customer_id FK
        bigint trip_id FK
        smallint seat_number
        string status
    }
    ATTENDANCES {
        bigint id PK
        bigint reservation_id FK,UK
        string check_in_status
        datetime checked_in_at
    }
    EVALUATIONS {
        bigint id PK
        bigint trip_id FK "Composite UK (trip_id, customer_id)"
        bigint customer_id FK "Composite UK (trip_id, customer_id)"
        tinyint rating
        text comment
    }
```

## MVC Request Lifecycle

```mermaid
sequenceDiagram
    actor User
    participant Routes as routes/web.php
    participant Controller as ReservationController
    participant Service as BookingService
    participant DB as MySQL (Eloquent)

    User->>Routes: POST /reservations (trip_id, passengers[])
    Routes->>Controller: store(Request)
    Controller->>Controller: Validate trip & each passenger's full_name, phone, optional email
    Controller->>Service: reserveSeats(tripId, passengers)
    Service->>DB: Begin DB::transaction() & lockForUpdate() on Trip
    Service->>DB: Check remaining capacity & seat numbers
    loop For each passenger in booking request (sorted deterministically)
        Service->>DB: Find & lock existing Customer by (full_name, phone) or create if new
        Service->>DB: Check no duplicate seat on same trip & no departure_at conflict on active trips
        Service->>DB: Insert 1 Reservation row (status=confirmed)
    end
    alt All passengers pass capacity, identity & schedule checks
        Service-->>Controller: Confirmed Reservation records
        Controller-->>User: 302 Redirect to /trips with confirmation status
    else Capacity exceeded, duplicate seat, or departure-time conflict
        Service-->>Controller: Rollback & throw DomainException
        Controller-->>User: 302 Redirect back with validation errors & old input
    end
```

## Primary Routes

| Method | URI | Action | Purpose |
|---|---|---|---|
| `GET` | `/trips` | `TripController@index` | List scheduled trips with real-time remaining seat counts |
| `GET` | `/trips/{trip}` | `TripController@show` | View trip details, `+ Add Seat` booking form, and evaluations |
| `POST` | `/reservations` | `ReservationController@store` | Reserve one or more seats atomically (find-or-create Customer per seat) |
| `PATCH` | `/reservations/{reservation}/cancel` | `ReservationController@cancel` | Cancel a seat reservation on a scheduled trip and release capacity |
| `POST` | `/reservations/{reservation}/attendance` | `ReservationController@markAttendance` | Record boarding attendance (`present`/`absent`) per seat on non-cancelled trips |
| `POST` | `/trips/{trip}/evaluations` | `TripController@storeEvaluation` | Submit rating for a completed trip by a verified `present` customer |
