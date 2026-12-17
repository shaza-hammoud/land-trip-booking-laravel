<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Scheduled Land Trips</title>
</head>
<body>
    <main>
        <h1>Available Land Trips</h1>
        @if (session('status'))
            <p role="status">{{ session('status') }}</p>
        @endif
        <table>
            <thead>
                <tr>
                    <th>Route Code</th>
                    <th>Origin</th>
                    <th>Destination</th>
                    <th>Departure</th>
                    <th>Remaining Seats</th>
                    <th>Fare (USD)</th>
                    <th>Status</th>
                    <th>Details</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($trips as $trip)
                    <tr>
                        <td>{{ $trip->route_code }}</td>
                        <td>{{ $trip->origin }}</td>
                        <td>{{ $trip->destination }}</td>
                        <td>{{ $trip->departure_at }}</td>
                        <td>{{ $trip->remaining_seats }} / {{ $trip->total_seats }}</td>
                        <td>${{ number_format((float) $trip->fare_usd, 2) }}</td>
                        <td>{{ ucfirst($trip->status) }}</td>
                        <td><a href="{{ route('trips.show', $trip) }}">View &amp; Book</a></td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8">No scheduled trips available.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </main>
</body>
</html>
