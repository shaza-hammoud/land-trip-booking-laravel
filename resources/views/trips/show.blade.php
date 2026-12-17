<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Trip {{ $trip->route_code }} — Details</title>
</head>
<body>
    <main>
        <p><a href="{{ route('trips.index') }}">&larr; Back to Available Trips</a></p>

        <h1>{{ $trip->origin }} &rarr; {{ $trip->destination }} ({{ $trip->route_code }})</h1>
        <ul>
            <li><strong>Departure:</strong> {{ $trip->departure_at }}</li>
            <li><strong>Remaining Seats:</strong> {{ $remainingSeats }} / {{ $trip->total_seats }}</li>
            <li><strong>Fare:</strong> ${{ number_format((float) $trip->fare_usd, 2) }}</li>
            <li><strong>Status:</strong> {{ ucfirst($trip->status) }}</li>
        </ul>

        @if ($errors->any())
            <div role="alert">
                <ul>
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if (session('status'))
            <p role="status">{{ session('status') }}</p>
        @endif

        @if ($trip->status === 'scheduled' && $remainingSeats > 0)
            @php
                $oldPassengers = old('passengers');
                if (!is_array($oldPassengers) || $oldPassengers === []) {
                    $oldPassengers = [[]];
                } else {
                    $oldPassengers = array_values($oldPassengers);
                }
            @endphp
            <section>
                <h2>Reserve Seats</h2>
                <form method="POST" action="{{ route('reservations.store') }}" id="booking-form" data-max-seats="{{ min($remainingSeats, 10) }}" data-total-seats="{{ $trip->total_seats }}">
                    @csrf
                    <input type="hidden" name="trip_id" value="{{ $trip->id }}">

                    <div id="passengers-container">
                        @foreach ($oldPassengers as $idx => $passenger)
                            <fieldset class="passenger-row">
                                <legend>Passenger #{{ $idx + 1 }}</legend>
                                <label>Full Name <input type="text" name="passengers[{{ $idx }}][full_name]" value="{{ $passenger['full_name'] ?? '' }}" required maxlength="120"></label>
                                <label>Phone <input type="text" name="passengers[{{ $idx }}][phone]" value="{{ $passenger['phone'] ?? '' }}" required maxlength="40"></label>
                                <label>Email (optional) <input type="email" name="passengers[{{ $idx }}][email]" value="{{ $passenger['email'] ?? '' }}" maxlength="160"></label>
                                <label>Seat # (optional) <input type="number" name="passengers[{{ $idx }}][seat_number]" value="{{ $passenger['seat_number'] ?? '' }}" min="1" max="{{ $trip->total_seats }}"></label>
                                @if ($idx > 0)
                                    <button type="button" class="remove-seat-btn">Remove</button>
                                @endif
                            </fieldset>
                        @endforeach
                    </div>

                    <button type="button" id="add-seat-btn">+ Add Seat</button>
                    <button type="submit">Confirm Reservation</button>
                </form>
            </section>
        @elseif ($trip->status === 'scheduled')
            <p><strong>This trip is currently sold out.</strong></p>
        @endif

        @if ($trip->status === 'completed')
            <section>
                <h2>Submit Post-Trip Evaluation</h2>
                <form method="POST" action="{{ route('trips.evaluations.store', $trip) }}">
                    @csrf
                    <label>Customer ID <input type="number" name="customer_id" value="{{ old('customer_id') }}" required min="1"></label>
                    <label>Rating (1–5) <input type="number" name="rating" value="{{ old('rating') }}" required min="1" max="5"></label>
                    <label>Comment (optional) <textarea name="comment" maxlength="1000">{{ old('comment') }}</textarea></label>
                    <button type="submit">Submit Evaluation</button>
                </form>
            </section>
        @endif

        <section>
            <h2>Passenger Evaluations</h2>
            @forelse ($trip->evaluations as $evaluation)
                <article>
                    <p><strong>{{ $evaluation->customer->full_name }}</strong> — Rating: {{ $evaluation->rating }}/5</p>
                    @if ($evaluation->comment)
                        <p>{{ $evaluation->comment }}</p>
                    @endif
                </article>
            @empty
                <p>No evaluations submitted for this trip yet.</p>
            @endforelse
        </section>
    </main>

    <script>
        (function () {
            const form = document.getElementById('booking-form');
            const container = document.getElementById('passengers-container');
            const addBtn = document.getElementById('add-seat-btn');
            if (!form || !container || !addBtn) return;

            const maxSeats = parseInt(form.getAttribute('data-max-seats') || '1', 10);
            const totalSeats = parseInt(form.getAttribute('data-total-seats') || '1', 10);

            function reindexRows() {
                const rows = container.querySelectorAll('.passenger-row');
                rows.forEach(function (row, idx) {
                    const legend = row.querySelector('legend');
                    if (legend) legend.textContent = 'Passenger #' + (idx + 1);
                    row.querySelectorAll('input[name]').forEach(function (input) {
                        input.name = input.name.replace(/passengers\[\d+\]/, 'passengers[' + idx + ']');
                    });
                });
                addBtn.disabled = rows.length >= maxSeats;
            }
            reindexRows();

            container.addEventListener('click', function (event) {
                if (event.target && event.target.classList.contains('remove-seat-btn')) {
                    const row = event.target.closest('.passenger-row');
                    if (row && container.querySelectorAll('.passenger-row').length > 1) {
                        row.remove();
                        reindexRows();
                    }
                }
            });

            addBtn.addEventListener('click', function () {
                const count = container.querySelectorAll('.passenger-row').length;
                if (count >= maxSeats) return;
                const fieldset = document.createElement('fieldset');
                fieldset.className = 'passenger-row';
                fieldset.innerHTML =
                    '<legend>Passenger #' + (count + 1) + '</legend>' +
                    '<label>Full Name <input type="text" name="passengers[' + count + '][full_name]" required maxlength="120"></label> ' +
                    '<label>Phone <input type="text" name="passengers[' + count + '][phone]" required maxlength="40"></label> ' +
                    '<label>Email (optional) <input type="email" name="passengers[' + count + '][email]" maxlength="160"></label> ' +
                    '<label>Seat # (optional) <input type="number" name="passengers[' + count + '][seat_number]" min="1" max="' + totalSeats + '"></label> ' +
                    '<button type="button" class="remove-seat-btn">Remove</button>';
                container.appendChild(fieldset);
                reindexRows();
            });
        })();
    </script>
</body>
</html>
