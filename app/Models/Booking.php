<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

class Booking extends Model
{
    protected $fillable = [
        'booking_code',
        'user_id',
        'schedule_id',
        'seat_id',
        'price',
        'status',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(Schedule::class);
    }

    public function seat(): BelongsTo
    {
        return $this->belongsTo(Seat::class);
    }

    public function passenger(): HasOne
    {
        return $this->hasOne(Passenger::class);
    }

    public function ticket(): HasOne
    {
        return $this->hasOne(Ticket::class);
    }

    // Booking pending yang melewati batas waktu akan kedaluwarsa.

    public static function releaseExpired(): void
        {
        // Cari kode pesanan yang memiliki booking kedaluwarsa.
        $bookingCodes = static::where('status', 'pending')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->distinct()
            ->pluck('booking_code');

        foreach ($bookingCodes as $bookingCode) {
            DB::transaction(function () use ($bookingCode) {
                // Urutan penguncian: Payment -> Booking -> Seat.
                // Urutan ini mengikuti proses konfirmasi pembayaran.
                $payment = Payment::where('booking_code', $bookingCode)
                    ->lockForUpdate()
                    ->first();

                $bookings = static::where('booking_code', $bookingCode)
                    ->where('status', 'pending')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($bookings->isEmpty()) {
                    return;
                }

                // Jangan kedaluwarsakan pesanan yang sudah berhasil dibayar.
                if ($payment && $payment->status === 'success') {
                    return;
                }

                $now = now();

                $hasExpired = $bookings->contains(
                    fn ($booking) => $booking->expires_at !== null
                        && $booking->expires_at->lte($now)
                );

                if (! $hasExpired) {
                    return;
                }

                $seatIds = $bookings->pluck('seat_id')
                    ->unique()
                    ->sort()
                    ->values();

                $seats = Seat::whereIn('id', $seatIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                // Kedaluwarsakan seluruh kursi dalam satu kode pesanan.
                foreach ($bookings as $booking) {
                    $booking->update([
                        'status' => 'expired',
                        'expires_at' => null,
                    ]);
                }

                // Lepaskan kursi yang tidak memiliki booking aktif lain.
                foreach ($seats as $seat) {
                    $activeBooking = static::where('seat_id', $seat->id)
                        ->where(function ($query) use ($now) {
                            $query->where('status', 'paid')
                                ->orWhere(function ($query) use ($now) {
                                    $query->where('status', 'pending')
                                        ->where('expires_at', '>', $now);
                                });
                        })
                        ->exists();

                    if (! $activeBooking) {
                        $seat->update([
                            'is_booked' => false,
                        ]);
                    }
                }

                // Sinkronkan status pembayaran dan buat notifikasi.
                if ($payment && $payment->status === 'pending') {
                    $payment->update([
                        'status' => 'expired',
                    ]);

                    Alert::create([
                        'user_id' => $payment->user_id,
                        'booking_code' => $bookingCode,
                        'type' => 'payment',
                        'title' => 'Pembayaran kedaluwarsa',
                        'message' => 'Pesanan ' . $bookingCode .
                            ' telah kedaluwarsa. Silakan pesan ulang.',
                    ]);
                }
            });
        }
    }

}
