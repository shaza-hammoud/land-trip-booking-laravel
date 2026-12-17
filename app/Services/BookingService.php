<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Attendance;
use App\Models\Customer;
use App\Models\Evaluation;
use App\Models\Reservation;
use App\Models\Trip;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Core domain service encapsulating Land Trip Booking business rules
 * backed directly by MySQL via Laravel Eloquent ORM and database transactions.
 *
 * Each Reservation row represents one seat assigned to one identified Customer.
 * Returning customers are matched by (full_name, phone) using the composite unique
 * index and reused automatically without inserting duplicate rows into customers.
 */
class BookingService
{
    public function getRemainingSeats(int $tripId): int
    {
        $trip = Trip::query()->find($tripId);
        if ($trip === null) {
            throw new DomainException("Trip #{$tripId} not found.");
        }

        $confirmedCount = Reservation::query()
            ->where('trip_id', $tripId)
            ->where('status', 'confirmed')
            ->count();

        return max(0, $trip->total_seats - $confirmedCount);
    }

    /**
     * Reserve one or more seats atomically from a multi-seat booking form.
     * Each entry creates/reuses an existing Customer and inserts one seat Reservation.
     *
     * @param  array<int, array{full_name: string, phone: string, email?: string|null, seat_number?: int|null}>  $passengers
     * @return array<int, Reservation>
     */
    public function reserveSeats(int $tripId, array $passengers): array
    {
        if ($passengers === []) {
            throw new InvalidArgumentException('At least one passenger with full name and phone is required.');
        }

        $normalized = $this->validateAndNormalizePassengers($passengers);
        // Deterministic ordering avoids deadlocks when locking customer rows across concurrent requests
        usort($normalized, static fn (array $a, array $b): int => strcmp($a['identity_key'], $b['identity_key']));
        $requestedSeats = count($normalized);

        return DB::transaction(function () use ($tripId, $normalized, $requestedSeats): array {
            // Lock the trip row inside the transaction to prevent concurrent overbooking
            $trip = Trip::query()->whereKey($tripId)->lockForUpdate()->first();
            if ($trip === null) {
                throw new DomainException("Trip #{$tripId} not found.");
            }
            if ($trip->status !== 'scheduled') {
                throw new DomainException("Trip #{$tripId} is not open for reservations.");
            }

            $confirmedCount = Reservation::query()
                ->where('trip_id', $tripId)
                ->where('status', 'confirmed')
                ->count();

            $remaining = max(0, $trip->total_seats - $confirmedCount);
            if ($requestedSeats > $remaining) {
                throw new DomainException(
                    "Insufficient seats: requested {$requestedSeats}, available {$remaining}."
                );
            }

            // Validate optional seat numbers before persisting
            $requestedSeatNumbers = [];
            foreach ($normalized as $entry) {
                if ($entry['seat_number'] !== null) {
                    $seatNo = $entry['seat_number'];
                    if ($seatNo < 1 || $seatNo > $trip->total_seats) {
                        throw new InvalidArgumentException(
                            "Seat number {$seatNo} is outside valid range 1..{$trip->total_seats}."
                        );
                    }
                    if (in_array($seatNo, $requestedSeatNumbers, true)) {
                        throw new DomainException("Seat number {$seatNo} cannot be assigned twice in the same booking.");
                    }
                    $requestedSeatNumbers[] = $seatNo;
                }
            }

            if ($requestedSeatNumbers !== []) {
                $takenSeats = Reservation::query()
                    ->where('trip_id', $tripId)
                    ->where('status', 'confirmed')
                    ->whereIn('seat_number', $requestedSeatNumbers)
                    ->pluck('seat_number')
                    ->all();

                if ($takenSeats !== []) {
                    $seatList = implode(', ', $takenSeats);
                    throw new DomainException("Requested seat number(s) already taken on this trip: {$seatList}.");
                }
            }

            $createdReservations = [];

            foreach ($normalized as $entry) {
                // Find and lock existing customer row (using composite index on full_name + phone) or create if new
                $customer = $this->findOrCreateLockedCustomer(
                    $entry['full_name'],
                    $entry['phone'],
                    $entry['email']
                );

                // Rule A: Same customer cannot hold two confirmed seats on the same trip
                // Use sharedLock() so REPEATABLE READ sees committed/locked rows instead of a stale snapshot
                $alreadyOnSameTrip = Reservation::query()
                    ->where('customer_id', $customer->id)
                    ->where('trip_id', $tripId)
                    ->where('status', 'confirmed')
                    ->sharedLock()
                    ->exists();

                if ($alreadyOnSameTrip) {
                    throw new DomainException(
                        "Duplicate reservation: {$customer->full_name} already holds a confirmed seat on trip #{$tripId}."
                    );
                }

                // Rule B: Same customer cannot hold confirmed seats on two DIFFERENT non-cancelled trips
                // departing at the exact same date & time
                $hasScheduleConflict = Reservation::query()
                    ->where('customer_id', $customer->id)
                    ->where('status', 'confirmed')
                    ->where('trip_id', '!=', $tripId)
                    ->whereHas('trip', function ($query) use ($trip): void {
                        $query->where('departure_at', $trip->departure_at)
                            ->where('status', '!=', 'cancelled');
                    })
                    ->sharedLock()
                    ->exists();

                if ($hasScheduleConflict) {
                    throw new DomainException(
                        "Schedule conflict: {$customer->full_name} already holds a confirmed seat on another active trip departing at {$trip->departure_at}."
                    );
                }

                $createdReservations[] = Reservation::query()->create([
                    'customer_id' => $customer->id,
                    'trip_id' => $tripId,
                    'seat_number' => $entry['seat_number'],
                    'status' => 'confirmed',
                ]);
            }

            return $createdReservations;
        });
    }

    public function cancelReservation(int $reservationId): Reservation
    {
        return DB::transaction(function () use ($reservationId): Reservation {
            $reservation = Reservation::query()
                ->with(['trip', 'attendance'])
                ->whereKey($reservationId)
                ->lockForUpdate()
                ->first();

            if ($reservation === null) {
                throw new DomainException("Reservation #{$reservationId} not found.");
            }
            if ($reservation->status === 'cancelled') {
                throw new DomainException("Reservation #{$reservationId} is already cancelled.");
            }
            if ($reservation->trip !== null && $reservation->trip->status !== 'scheduled') {
                throw new DomainException(
                    "Cannot cancel reservation #{$reservationId} because trip #{$reservation->trip_id} is {$reservation->trip->status}."
                );
            }
            if ($reservation->attendance !== null) {
                if ($reservation->attendance->check_in_status === 'present') {
                    throw new DomainException(
                        "Cannot cancel reservation #{$reservationId} after the passenger has already checked in as present."
                    );
                }
                // Remove any prior 'absent' attendance marker so cancelled reservations never retain stale attendance rows
                $reservation->attendance->delete();
            }

            $reservation->status = 'cancelled';
            $reservation->save();

            return $reservation;
        });
    }

    public function markAttendance(int $reservationId, string $status): Attendance
    {
        if (!in_array($status, ['present', 'absent'], true)) {
            throw new InvalidArgumentException('Attendance status must be present or absent.');
        }

        return DB::transaction(function () use ($reservationId, $status): Attendance {
            $reservation = Reservation::query()
                ->with('trip')
                ->whereKey($reservationId)
                ->lockForUpdate()
                ->first();

            if ($reservation === null) {
                throw new DomainException("Reservation #{$reservationId} not found.");
            }
            if ($reservation->status !== 'confirmed') {
                throw new DomainException('Cannot record attendance for a cancelled reservation.');
            }
            if ($reservation->trip !== null && $reservation->trip->status === 'cancelled') {
                throw new DomainException("Cannot record attendance for cancelled trip #{$reservation->trip_id}.");
            }

            return Attendance::query()->updateOrCreate(
                ['reservation_id' => $reservation->id],
                [
                    'check_in_status' => $status,
                    'checked_in_at' => now(),
                ]
            );
        });
    }

    public function submitEvaluation(int $tripId, int $customerId, int $rating, string $comment = ''): Evaluation
    {
        if ($rating < 1 || $rating > 5) {
            throw new InvalidArgumentException('Evaluation rating must be between 1 and 5.');
        }

        return DB::transaction(function () use ($tripId, $customerId, $rating, $comment): Evaluation {
            $trip = Trip::query()->find($tripId);
            if ($trip === null) {
                throw new DomainException("Trip #{$tripId} not found.");
            }
            if ($trip->status !== 'completed') {
                throw new DomainException('Evaluations can only be submitted after the trip is completed.');
            }

            $attended = Reservation::query()
                ->where('trip_id', $tripId)
                ->where('customer_id', $customerId)
                ->where('status', 'confirmed')
                ->whereHas('attendance', function ($query): void {
                    $query->where('check_in_status', 'present');
                })
                ->exists();

            if (!$attended) {
                throw new DomainException('Only passengers verified as present may submit a trip evaluation.');
            }

            $alreadyEvaluated = Evaluation::query()
                ->where('trip_id', $tripId)
                ->where('customer_id', $customerId)
                ->exists();

            if ($alreadyEvaluated) {
                throw new DomainException('Customer has already evaluated this trip.');
            }

            $trimmedComment = trim($comment);

            try {
                return Evaluation::query()->create([
                    'trip_id' => $tripId,
                    'customer_id' => $customerId,
                    'rating' => $rating,
                    'comment' => $trimmedComment !== '' ? $trimmedComment : null,
                ]);
            } catch (QueryException $e) {
                if ($this->isUniqueConstraintViolation($e)) {
                    throw new DomainException('Customer has already evaluated this trip.', 0, $e);
                }
                throw $e;
            }
        });
    }

    /**
     * Reuse and lock an existing Customer row using the composite index UNIQUE(full_name, phone)
     * (case-insensitive under default MySQL utf8mb4_*_ci collations), or create if new.
     */
    private function findOrCreateLockedCustomer(string $fullName, string $phone, ?string $email): Customer
    {
        $existing = Customer::query()
            ->where('full_name', $fullName)
            ->where('phone', $phone)
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            if ($existing->email === null && $email !== null) {
                $existing->email = $email;
                $existing->save();
            }
            return $existing;
        }

        try {
            return Customer::query()->create([
                'full_name' => $fullName,
                'phone' => $phone,
                'email' => $email,
            ]);
        } catch (QueryException $e) {
            if (!$this->isUniqueConstraintViolation($e)) {
                throw $e;
            }

            // Concurrent request created the same (full_name, phone) customer first; fetch and lock it
            $locked = Customer::query()
                ->where('full_name', $fullName)
                ->where('phone', $phone)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                throw $e;
            }

            if ($locked->email === null && $email !== null) {
                $locked->email = $email;
                $locked->save();
            }

            return $locked;
        }
    }

    private function isUniqueConstraintViolation(QueryException $e): bool
    {
        $sqlState = (string) $e->getCode();
        $infoState = isset($e->errorInfo[0]) ? (string) $e->errorInfo[0] : '';
        $driverCode = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;

        if ($sqlState === '23505' || $infoState === '23505') {
            return true;
        }

        if ($sqlState === '23000' || $infoState === '23000') {
            if ($driverCode === 1062) {
                return true;
            }
            if ($driverCode === 19 && stripos($e->getMessage(), 'UNIQUE') !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validate passenger entries from the booking form and reject duplicate identities in the same request.
     *
     * @param  array<int, array{full_name: string, phone: string, email?: string|null, seat_number?: int|null}>  $passengers
     * @return array<int, array{full_name: string, identity_key: string, phone: string, email: string|null, seat_number: int|null}>
     */
    private function validateAndNormalizePassengers(array $passengers): array
    {
        $normalized = [];
        $seenIdentities = [];

        foreach (array_values($passengers) as $index => $entry) {
            $rawName = isset($entry['full_name']) ? (string) $entry['full_name'] : '';
            $rawPhone = isset($entry['phone']) ? (string) $entry['phone'] : '';
            $rawEmail = isset($entry['email']) ? trim((string) $entry['email']) : '';

            $cleanName = trim((string) preg_replace('/\s+/', ' ', $rawName));
            $cleanPhone = trim((string) preg_replace('/[\s\-()]+/', '', $rawPhone));
            $cleanEmail = $rawEmail !== '' ? strtolower($rawEmail) : null;

            if ($cleanName === '' || $cleanPhone === '') {
                throw new InvalidArgumentException(
                    'Passenger #' . ($index + 1) . ' must include both full_name and phone.'
                );
            }

            $nameKey = function_exists('mb_strtolower')
                ? mb_strtolower($cleanName, 'UTF-8')
                : strtolower($cleanName);

            $identityKey = $nameKey . '|' . $cleanPhone;
            if (isset($seenIdentities[$identityKey])) {
                throw new DomainException(
                    "Duplicate passenger in request: {$cleanName} cannot reserve more than one seat on the same trip."
                );
            }
            $seenIdentities[$identityKey] = true;

            $seatNumber = array_key_exists('seat_number', $entry) && $entry['seat_number'] !== null && $entry['seat_number'] !== ''
                ? (int) $entry['seat_number']
                : null;

            $normalized[] = [
                'full_name' => $cleanName,
                'identity_key' => $identityKey,
                'phone' => $cleanPhone,
                'email' => $cleanEmail,
                'seat_number' => $seatNumber,
            ];
        }

        return $normalized;
    }
}
