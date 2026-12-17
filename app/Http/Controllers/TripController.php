<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Trip;
use App\Services\BookingService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class TripController extends Controller
{
    public function __construct(private readonly BookingService $bookingService)
    {
    }

    public function index(): View
    {
        $trips = Trip::query()
            ->where('status', 'scheduled')
            ->withCount(['reservations as confirmed_seats' => function ($query): void {
                $query->where('status', 'confirmed');
            }])
            ->orderBy('departure_at')
            ->get()
            ->map(function (Trip $trip): Trip {
                $confirmed = (int) ($trip->confirmed_seats ?? 0);
                $trip->setAttribute('remaining_seats', max(0, $trip->total_seats - $confirmed));
                return $trip;
            });

        return view('trips.index', compact('trips'));
    }

    public function show(Trip $trip): View
    {
        $trip->load(['evaluations.customer']);
        $remainingSeats = $this->bookingService->getRemainingSeats((int) $trip->id);

        return view('trips.show', compact('trip', 'remainingSeats'));
    }

    public function storeEvaluation(Request $request, Trip $trip): RedirectResponse
    {
        $validated = $request->validate([
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->bookingService->submitEvaluation(
                (int) $trip->id,
                (int) $validated['customer_id'],
                (int) $validated['rating'],
                (string) ($validated['comment'] ?? '')
            );
        } catch (DomainException|InvalidArgumentException $e) {
            return back()->withErrors(['evaluation' => $e->getMessage()])->withInput();
        }

        return back()->with('status', 'Evaluation recorded.');
    }
}
