<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table): void {
            $table->id();
            $table->string('full_name', 120);
            $table->string('phone', 40);
            $table->string('email', 160)->nullable();
            $table->timestamps();

            // Prevents duplicate customer rows across future bookings while allowing
            // family members (e.g., children under 16) to share a guardian's phone/email.
            $table->unique(['full_name', 'phone']);
        });

        Schema::create('trips', function (Blueprint $table): void {
            $table->id();
            $table->string('route_code', 32)->unique();
            $table->string('origin', 100);
            $table->string('destination', 100);
            $table->dateTime('departure_at');
            $table->unsignedInteger('total_seats');
            $table->decimal('fare_usd', 8, 2);
            $table->enum('status', ['scheduled', 'completed', 'cancelled'])->default('scheduled');
            $table->timestamps();

            $table->index(['origin', 'destination', 'departure_at']);
        });

        // One reservation row = one reserved seat for one identified customer on a trip.
        Schema::create('reservations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('trip_id')->constrained('trips')->cascadeOnDelete();
            $table->unsignedSmallInteger('seat_number')->nullable();
            $table->enum('status', ['confirmed', 'cancelled'])->default('confirmed');
            $table->timestamps();

            $table->index(['trip_id', 'status']);
            $table->index(['customer_id', 'trip_id', 'status']);
            $table->index(['trip_id', 'seat_number']);
        });

        Schema::create('attendances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('reservation_id')->unique()->constrained('reservations')->cascadeOnDelete();
            $table->enum('check_in_status', ['present', 'absent']);
            $table->dateTime('checked_in_at')->nullable();
            $table->timestamps();
        });

        Schema::create('evaluations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('trip_id')->constrained('trips')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->unsignedTinyInteger('rating');
            $table->text('comment')->nullable();
            $table->timestamps();

            $table->unique(['trip_id', 'customer_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('evaluations');
        Schema::dropIfExists('attendances');
        Schema::dropIfExists('reservations');
        Schema::dropIfExists('trips');
        Schema::dropIfExists('customers');
    }
};
