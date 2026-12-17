<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Reservation;
use App\Services\BookingService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class ReservationController extends Controller
{
    public function __construct(private readonly BookingService $bookingService)
    {
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'trip_id' => ['required', 'integer', 'exists:trips,id'],
            'passengers' => ['required', 'array', 'min:1', 'max:10'],
            'passengers.*.full_name' => ['required', 'string', 'max:120'],
            'passengers.*.phone' => ['required', 'string', 'max:40'],
            'passengers.*.email' => ['nullable', 'email', 'max:160'],
            'passengers.*.seat_number' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $reservations = $this->bookingService->reserveSeats(
                (int) $validated['trip_id'],
                $validated['passengers']
            );
        } catch (DomainException|InvalidArgumentException $e) {
            return back()->withErrors(['booking' => $e->getMessage()])->withInput();
        }

        $count = count($reservations);
        return redirect()->route('trips.index')->with('status', "{$count} seat reservation(s) confirmed.");
    }

    public function cancel(Reservation $reservation): RedirectResponse
    {
        try {
            $this->bookingService->cancelReservation((int) $reservation->id);
        } catch (DomainException $e) {
            return back()->withErrors(['booking' => $e->getMessage()]);
        }

        return back()->with('status', 'Reservation cancelled and seat released.');
    }

    public function markAttendance(Request $request, Reservation $reservation): RedirectResponse
    {
        $validated = $request->validate([
            'check_in_status' => ['required', 'in:present,absent'],
        ]);

        try {
            $this->bookingService->markAttendance(
                (int) $reservation->id,
                (string) $validated['check_in_status']
            );
        } catch (DomainException|InvalidArgumentException $e) {
            return back()->withErrors(['attendance' => $e->getMessage()]);
        }

        return back()->with('status', 'Passenger attendance updated.');
    }
}
