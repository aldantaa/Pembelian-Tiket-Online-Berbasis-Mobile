<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PaymentController extends Controller
{
    public const METHODS = [
        'transfer_bank'   => 'Transfer Bank',
        'virtual_account' => 'Virtual Account',
        'e_wallet'        => 'E-Wallet',
        'qris'            => 'QRIS',
    ];

    // KF-06: Halaman pembayaran
    public function show(string $booking_code)
    {
        Booking::releaseExpired();

        $bookings = $this->ownBookings($booking_code);
        $first = $bookings->first();

        if ($first->status === 'paid') {
            return redirect()->route(
                'payment.confirmation',
                $booking_code
            );
        }

        return view('booking.payment', [
            'booking_code' => $booking_code,
            'bookings' => $bookings,
            'schedule' => $first->schedule,
            'total' => $bookings->sum('price'),
            'methods' => collect(self::METHODS)
                ->map(fn ($label, $key) => [$key, $label])
                ->values()
                ->all(),
        ]);
    }

    // KF-06: Proses pembayaran
    public function pay(Request $request, string $booking_code)
    {
        Booking::releaseExpired();

        $data = $request->validate([
            'method' => [
                'required',
                Rule::in(array_keys(self::METHODS)),
            ],
        ]);

        $result = DB::transaction(function () use (
            $request,
            $booking_code,
            $data
        ) {
            $payment = Payment::where('booking_code', $booking_code)
                ->lockForUpdate()
                ->first();

            $bookings = Booking::where('booking_code', $booking_code)
                ->where('user_id', $request->user()->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($bookings->isEmpty()) {
                abort(404);
            }

            $invalidBooking = $bookings->contains(
                fn ($booking) =>
                    $booking->status !== 'pending'
                    || $booking->expires_at === null
                    || $booking->expires_at->lte(now())
            );

            if ($invalidBooking) {
                return false;
            }

            if ($payment && $payment->status !== 'pending') {
                return false;
            }

            if ($payment && $payment->user_id !== $request->user()->id) {
                abort(404);
            }

            if (! $payment) {
                Payment::create([
                    'booking_code' => $booking_code,
                    'user_id' => $request->user()->id,
                    'method' => $data['method'],
                    'amount' => $bookings->sum('price'),
                    'status' => 'pending',
                    'reference' => 'PAY' . strtoupper(Str::random(10)),
                ]);
            } else {
                $payment->update([
                    'method' => $data['method'],
                    'amount' => $bookings->sum('price'),
                ]);

                if (empty($payment->reference)) {
                    $payment->update([
                        'reference' => 'PAY' . strtoupper(Str::random(10)),
                    ]);
                }
            }

            return true;
        });

        if (! $result) {
            return redirect()
                ->route('payment.show', $booking_code)
                ->with(
                    'error',
                    'Pembayaran tidak dapat diproses karena pesanan sudah dibayar, gagal, atau kedaluwarsa.'
                );
        }

        return redirect()
            ->route('payment.show', $booking_code)
            ->with(
                'success',
                'Metode pembayaran berhasil disimpan. Kamu dapat melanjutkan simulasi pembayaran lokal.'
            );
    }

    // KF-07: Halaman konfirmasi dan e-ticket
    public function confirmation(string $booking_code)
    {
        Booking::releaseExpired();

        $bookings = $this->ownBookings($booking_code);

        $payment = Payment::where('booking_code', $booking_code)
            ->where('user_id', Auth::id())
            ->first();

        if (! $payment || $payment->status !== 'success') {
            return redirect()
                ->route('payment.show', $booking_code)
                ->with(
                    'error',
                    'Pembayaran belum berhasil dikonfirmasi.'
                );
        }

        $schedule = $bookings->first()->schedule;

        return view('tickets.show', [
            'bus' => [
                'id' => $schedule->id,
                'name' => $schedule->nama_bus,
                'class' => 'Reguler',
                'depart' => $schedule->waktu_keberangkatan->format('H:i'),
                'arrive' => $schedule->waktu_tiba
                    ? $schedule->waktu_tiba->format('H:i')
                    : '-',
            ],
            'query' => [
                'from' => $schedule->kota_asal,
                'to' => $schedule->kota_tujuan,
                'date' => $schedule->waktu_keberangkatan->format('Y-m-d'),
            ],
            'seats' => $bookings->map(
                fn ($booking) => $booking->seat->seat_number
            )->all(),
            'code' => $booking_code,
            'status' => $payment->status,
            'total' => $bookings->sum('price'),
        ]);
    }

    // KF-07: Callback payment gateway


    public function callback(Request $request)
    {
        $token = (string) config('services.payment.callback_token');

        abort_unless(
            $token !== '' && hash_equals(
                $token,
                (string) $request->header('X-Callback-Token')
            ),
            403
        );

        $data = $request->validate([
            'reference' => ['required', 'string'],
            'status' => [
                'required',
                Rule::in(['success', 'failed', 'expired']),
            ],
            'amount' => ['required', 'integer', 'min:1'],
        ]);

        Booking::releaseExpired();

        $processed = DB::transaction(function () use ($data) {
            $payment = Payment::where('reference', $data['reference'])
                ->lockForUpdate()
                ->firstOrFail();

            $bookingAmount = (int) Booking::where(
                'booking_code',
                $payment->booking_code
            )->sum('price');

            abort_unless(
                $bookingAmount > 0
                    && (int) $data['amount'] === (int) $payment->amount
                    && (int) $data['amount'] === $bookingAmount,
                422,
                'Nominal pembayaran tidak sesuai.'
            );

            if ($payment->status !== 'pending') {
                abort_unless(
                    $payment->status === $data['status'],
                    409,
                    'Status pembayaran sudah berubah dan tidak dapat diproses ulang.'
                );

                return true;
            }

            if ($data['status'] === 'success') {
                $payment->markAsPaid();
            } else {
                $payment->markAsFailed($data['status']);
            }

            $payment->refresh();

            return $payment->status === $data['status'];
        });

        abort_unless(
            $processed,
            409,
            'Status pembayaran tidak dapat diproses karena pesanan sudah tidak aktif.'
        );

        return response()->json(['message' => 'OK']);
    }


    // KF-07: Simulasi pembayaran khusus local
    public function simulate(string $booking_code)
    {
        abort_unless(app()->environment('local'), 404);

        Booking::releaseExpired();

        $bookings = $this->ownBookings($booking_code);
        $first = $bookings->first();

        if ($first->status !== 'pending') {
            return redirect()
                ->route('payment.show', $booking_code)
                ->with('error', 'Pesanan sudah dibayar atau kedaluwarsa.');
        }

        $payment = Payment::where('booking_code', $booking_code)
            ->where('user_id', Auth::id())
            ->first();

        if (! $payment) {
            return redirect()
                ->route('payment.show', $booking_code)
                ->with(
                    'error',
                    'Data pembayaran belum ditemukan. Pilih metode pembayaran terlebih dahulu.'
                );
        }

        if ($payment->status !== 'pending') {
            return redirect()
                ->route('payment.show', $booking_code)
                ->with('error', 'Pembayaran tidak lagi berstatus pending.');
        }

        $payment->markAsPaid();

        $payment->refresh();

        if ($payment->status !== 'success') {
            return redirect()
                ->route('payment.show', $booking_code)
                ->with(
                    'error',
                    'Pembayaran gagal diproses. Pesanan mungkin sudah kedaluwarsa atau nominal tidak sesuai.'
                );
        }

        return redirect()->route('payment.confirmation', $booking_code);
    }

    // Hanya pemilik pesanan yang dapat mengakses pembayaran
    private function ownBookings(string $booking_code)
    {
        $bookings = Booking::with([
            'schedule',
            'seat',
            'passenger',
            'ticket',
        ])
            ->where('booking_code', $booking_code)
            ->where('user_id', Auth::id())
            ->get();

        abort_if($bookings->isEmpty(), 404);

        return $bookings;
    }
}
