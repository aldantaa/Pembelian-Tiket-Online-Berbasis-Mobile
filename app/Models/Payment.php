<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class Payment extends Model
{
    protected $fillable = [
        'booking_code',
        'user_id',
        'method',
        'amount',
        'status',
        'reference',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'paid_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class, 'booking_code', 'booking_code');
    }

    // Pembayaran berhasil: booking menjadi paid dan e-ticket diterbitkan.
    public function markAsPaid(): void
    {
        DB::transaction(function () {
            $payment = static::whereKey($this->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($payment->status !== 'pending') {
                return;
            }

            $bookings = Booking::where('booking_code', $payment->booking_code)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if (
                $bookings->isEmpty() ||
                $bookings->contains(fn ($booking) => $booking->status !== 'pending')
            ) {
                return;
            }

            // Pastikan nominal pembayaran sama dengan total seluruh booking.
            $bookingTotal = (int) $bookings->sum('price');

            if (
                $bookingTotal <= 0 ||
                $bookingTotal !== (int) $payment->amount
            ) {
                return;
            }

            // Pastikan seluruh booking masih dalam masa pembayaran.
            if ($bookings->contains(
                fn ($booking) => $booking->expires_at === null ||
                    $booking->expires_at->lte(now())
            )) {
                return;
            }

            $payment->update([
                'status' => 'success',
                'paid_at' => now(),
            ]);

            foreach ($bookings as $booking) {
                $booking->update([
                    'status' => 'paid',
                    'expires_at' => null,
                ]);

                Ticket::firstOrCreate(
                    ['booking_id' => $booking->id],
                    [
                        'payment_id' => $payment->id,
                        'ticket_code' => 'TKT' . strtoupper(Str::random(10)),
                        'issued_at' => now(),
                    ]
                );
            }

            Alert::create([
                'user_id' => $payment->user_id,
                'booking_code' => $payment->booking_code,
                'type' => 'payment',
                'title' => 'Pembayaran berhasil',
                'message' => 'Pembayaran untuk pesanan ' .
                    $payment->booking_code .
                    ' berhasil. E-ticket sudah terbit.',
            ]);
        });

        $this->refresh();
    }

    // Pembayaran gagal/kedaluwarsa: booking dibatalkan dan kursi dibuka.
    public function markAsFailed(string $status = 'failed'): void
    {
        if (! in_array($status, ['failed', 'expired'], true)) {
            throw new InvalidArgumentException('Status pembayaran tidak valid.');
        }

        DB::transaction(function () use ($status) {
            $payment = static::whereKey($this->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($payment->status !== 'pending') {
                return;
            }

            $bookings = Booking::where('booking_code', $payment->booking_code)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if (
                $bookings->isEmpty() ||
                $bookings->contains(fn ($booking) => $booking->status !== 'pending')
            ) {
                return;
            }

            // Kunci kursi dengan urutan ID yang konsisten.
            $seatIds = $bookings->pluck('seat_id')
                ->unique()
                ->sort()
                ->values();

            $seats = Seat::whereIn('id', $seatIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $payment->update([
                'status' => $status,
            ]);

            foreach ($bookings as $booking) {
                $booking->update([
                    'status' => $status === 'expired' ? 'expired' : 'cancelled',
                    'expires_at' => null,
                ]);
            }

            // Jangan membuka kursi jika masih ada booking aktif lainnya.
            foreach ($seats as $seat) {
                $activeBooking = Booking::where('seat_id', $seat->id)
                    ->where(function ($query) {
                        $query->where('status', 'paid')
                            ->orWhere(function ($query) {
                                $query->where('status', 'pending')
                                    ->where('expires_at', '>', now());
                            });
                    })
                    ->exists();

                if (! $activeBooking) {
                    $seat->update(['is_booked' => false]);
                }
            }

            Alert::create([
                'user_id' => $payment->user_id,
                'booking_code' => $payment->booking_code,
                'type' => 'payment',
                'title' => $status === 'expired'
                    ? 'Pembayaran kedaluwarsa'
                    : 'Pembayaran gagal',
                'message' => 'Pembayaran untuk pesanan ' .
                    $payment->booking_code .
                    ' tidak berhasil. Silakan pesan ulang.',
            ]);
        });

        $this->refresh();
    }
}
