<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Schedule;
use App\Models\Seat;
use App\Models\Booking;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use RefreshDatabase;

    private function createBooking(): array
    {
        $user = User::factory()->create();

        $schedule = Schedule::create([
            'nama_bus' => 'Bus Test',
            'kota_asal' => 'Madiun',
            'kota_tujuan' => 'Surabaya',
            'waktu_keberangkatan' => now()->addDay(),
            'waktu_tiba' => now()->addDay()->addHours(3),
            'harga' => 75000,
        ]);

        $seat = Seat::create([
            'schedule_id' => $schedule->id,
            'seat_number' => 'A1',
            'is_booked' => true,
        ]);

        $booking = Booking::create([
            'booking_code' => 'BKTEST001',
            'user_id' => $user->id,
            'schedule_id' => $schedule->id,
            'seat_id' => $seat->id,
            'price' => 75000,
            'status' => 'pending',
            'expires_at' => now()->addMinutes(30),
        ]);

        return compact('user', 'schedule', 'seat', 'booking');
    }

    public function test_user_can_open_payment_page(): void
    {
        $data = $this->createBooking();

        $response = $this->actingAs($data['user'])
            ->get(route('payment.show', 'BKTEST001'));

        $response->assertStatus(200);
    }

    public function test_user_can_choose_payment_method(): void
    {
        $data = $this->createBooking();

        $response = $this->actingAs($data['user'])
            ->post(route('payment.pay', 'BKTEST001'), [
                'method' => 'qris',
            ]);

        $response->assertRedirect(route('payment.show', 'BKTEST001'));

        $this->assertDatabaseHas('payments', [
            'booking_code' => 'BKTEST001',
            'user_id' => $data['user']->id,
            'method' => 'qris',
            'amount' => 75000,
            'status' => 'pending',
        ]);
    }

    public function test_payment_method_must_be_valid(): void
    {
        $data = $this->createBooking();

        $response = $this->actingAs($data['user'])
            ->post(route('payment.pay', 'BKTEST001'), [
                'method' => 'metode_tidak_valid',
            ]);

        $response->assertSessionHasErrors('method');
    }

    public function test_user_cannot_access_another_users_payment(): void
    {
        $this->createBooking();

        $otherUser = User::factory()->create();

        $response = $this->actingAs($otherUser)
            ->get(route('payment.show', 'BKTEST001'));

        $response->assertNotFound();
    }

    public function test_successful_payment_creates_ticket(): void
    {
        $data = $this->createBooking();

        $payment = Payment::create([
            'booking_code' => 'BKTEST001',
            'user_id' => $data['user']->id,
            'method' => 'qris',
            'amount' => 75000,
            'status' => 'pending',
            'reference' => 'PAYTEST001',
        ]);

        $payment->markAsPaid();

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'success',
        ]);

        $this->assertDatabaseHas('bookings', [
            'id' => $data['booking']->id,
            'status' => 'paid',
        ]);

        $this->assertDatabaseHas('tickets', [
            'booking_id' => $data['booking']->id,
            'payment_id' => $payment->id,
        ]);

        $this->assertDatabaseHas('alerts', [
            'user_id' => $data['user']->id,
            'booking_code' => 'BKTEST001',
        ]);
    }

    public function test_repeated_payment_does_not_create_duplicate_tickets(): void
    {
        $data = $this->createBooking();

        $payment = Payment::create([
            'booking_code' => 'BKTEST001',
            'user_id' => $data['user']->id,
            'method' => 'qris',
            'amount' => 75000,
            'status' => 'pending',
            'reference' => 'PAYTEST002',
        ]);

        $payment->markAsPaid();
        $payment->markAsPaid();

        $this->assertDatabaseCount('tickets', 1);
    }

    public function test_failed_payment_cancels_booking_and_releases_seat(): void
    {
        $data = $this->createBooking();

        $payment = Payment::create([
            'booking_code' => 'BKTEST001',
            'user_id' => $data['user']->id,
            'method' => 'qris',
            'amount' => 75000,
            'status' => 'pending',
            'reference' => 'PAYTEST003',
        ]);

        $payment->markAsFailed('failed');

        $this->assertDatabaseHas('bookings', [
            'id' => $data['booking']->id,
            'status' => 'cancelled',
        ]);

        $this->assertDatabaseHas('seats', [
            'id' => $data['seat']->id,
            'is_booked' => false,
        ]);
    }

    public function test_expired_payment_expires_booking_and_releases_seat(): void
    {
        $data = $this->createBooking();

        $payment = Payment::create([
            'booking_code' => 'BKTEST001',
            'user_id' => $data['user']->id,
            'method' => 'qris',
            'amount' => 75000,
            'status' => 'pending',
            'reference' => 'PAYTEST004',
        ]);

        $payment->markAsFailed('expired');

        $this->assertDatabaseHas('bookings', [
            'id' => $data['booking']->id,
            'status' => 'expired',
        ]);

        $this->assertDatabaseHas('seats', [
            'id' => $data['seat']->id,
            'is_booked' => false,
        ]);
    }


    public function test_callback_rejects_wrong_payment_amount(): void
    {
        config(['services.payment.callback_token' => 'secret-test-token']);

        $data = $this->createBooking();

        Payment::create([
            'booking_code' => 'BKTEST001',
            'user_id' => $data['user']->id,
            'method' => 'qris',
            'amount' => 75000,
            'status' => 'pending',
            'reference' => 'CALLBACK_WRONG_AMOUNT',
        ]);

        $response = $this->postJson(route('payment.callback'), [
            'reference' => 'CALLBACK_WRONG_AMOUNT',
            'status' => 'success',
            'amount' => 10000,
        ], [
            'X-Callback-Token' => 'secret-test-token',
        ]);

        $response->assertStatus(422);

        $this->assertDatabaseHas('payments', [
            'reference' => 'CALLBACK_WRONG_AMOUNT',
            'status' => 'pending',
        ]);

        $this->assertDatabaseCount('tickets', 0);
    }


    public function test_callback_rejects_invalid_token(): void
    {
        config(['services.payment.callback_token' => 'secret-test-token']);

        $response = $this->postJson(route('payment.callback'), [
            'reference' => 'UNKNOWN001',
            'status' => 'success',
            'amount' => 75000,
        ], [
            'X-Callback-Token' => 'wrong-token',
        ]);

        $response->assertForbidden();
    }

    public function test_callback_can_confirm_successful_payment(): void
    {
        config(['services.payment.callback_token' => 'secret-test-token']);

        $data = $this->createBooking();

        Payment::create([
            'booking_code' => 'BKTEST001',
            'user_id' => $data['user']->id,
            'method' => 'qris',
            'amount' => 75000,
            'status' => 'pending',
            'reference' => 'CALLBACK001',
        ]);

        $response = $this->postJson(route('payment.callback'), [
            'reference' => 'CALLBACK001',
            'status' => 'success',
            'amount' => 75000,
        ], [
            'X-Callback-Token' => 'secret-test-token',
        ]);

        $response->assertOk();

        $this->assertDatabaseHas('payments', [
            'reference' => 'CALLBACK001',
            'status' => 'success',
        ]);

        $this->assertDatabaseCount('tickets', 1);
    }

    public function test_callback_cannot_change_successful_payment_to_failed(): void
    {
        config(['services.payment.callback_token' => 'secret-test-token']);

        $data = $this->createBooking();

        $payment = Payment::create([
            'booking_code' => 'BKTEST001',
            'user_id' => $data['user']->id,
            'method' => 'qris',
            'amount' => 75000,
            'status' => 'pending',
            'reference' => 'CALLBACK002',
        ]);

        $payment->markAsPaid();

        $this->postJson(route('payment.callback'), [
            'reference' => 'CALLBACK002',
            'status' => 'failed',
            'amount' => 75000,
        ], [
            'X-Callback-Token' => 'secret-test-token',
        ])->assertStatus(409);

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'success',
        ]);

        $this->assertDatabaseCount('tickets', 1);
    }

    public function test_callback_returns_not_found_for_unknown_reference(): void
    {
        config(['services.payment.callback_token' => 'secret-test-token']);

        $response = $this->postJson(route('payment.callback'), [
            'reference' => 'REFERENCE_NOT_FOUND',
            'status' => 'success',
            'amount' => 75000,
        ], [
            'X-Callback-Token' => 'secret-test-token',
        ]);

        $response->assertNotFound();
    }
    public function test_releasing_expired_booking_also_expires_payment(): void
    {
        $data = $this->createBooking();

        // Buat pembayaran yang masih pending.
        Payment::create([
            'booking_code' => 'BKTEST001',
            'user_id' => $data['user']->id,
            'method' => 'qris',
            'amount' => 75000,
            'status' => 'pending',
            'reference' => 'PAY_EXPIRED_TEST',
        ]);

        // Ubah waktu kedaluwarsa booking menjadi masa lalu.
        $data['booking']->update([
            'expires_at' => now()->subMinute(),
        ]);

        // Jalankan proses pelepasan booking kedaluwarsa.
        Booking::releaseExpired();

        $this->assertDatabaseHas('bookings', [
            'id' => $data['booking']->id,
            'status' => 'expired',
        ]);

        $this->assertDatabaseHas('payments', [
            'booking_code' => 'BKTEST001',
            'status' => 'expired',
        ]);

        $this->assertDatabaseHas('seats', [
            'id' => $data['seat']->id,
            'is_booked' => false,
        ]);

        $this->assertDatabaseHas('alerts', [
            'user_id' => $data['user']->id,
            'booking_code' => 'BKTEST001',
            'title' => 'Pembayaran kedaluwarsa',
        ]);
    }
    public function test_releasing_expired_booking_keeps_seat_booked_if_another_paid_booking_exists(): void
    {
        $data = $this->createBooking();

        // Buat booking lain yang sudah berhasil dibayar pada kursi yang sama.
        $paidBooking = Booking::create([
            'booking_code' => 'BKPAIDTEST001',
            'user_id' => $data['user']->id,
            'schedule_id' => $data['schedule']->id,
            'seat_id' => $data['seat']->id,
            'price' => 75000,
            'status' => 'paid',
            'expires_at' => null,
        ]);

        // Kedaluwarsakan booking pertama.
        $data['booking']->update([
            'expires_at' => now()->subMinute(),
        ]);

        // Jalankan proses kedaluwarsa.
        Booking::releaseExpired();

        // Booking pertama harus kedaluwarsa.
        $this->assertDatabaseHas('bookings', [
            'id' => $data['booking']->id,
            'status' => 'expired',
        ]);

        // Booking kedua harus tetap paid.
        $this->assertDatabaseHas('bookings', [
            'id' => $paidBooking->id,
            'status' => 'paid',
        ]);

        // Kursi tidak boleh dilepaskan.
        $this->assertDatabaseHas('seats', [
            'id' => $data['seat']->id,
            'is_booked' => true,
        ]);
    }
    public function test_callback_rejects_amount_that_does_not_match_booking_total(): void
    {
        config(['services.payment.callback_token' => 'secret-test-token']);

        $data = $this->createBooking();

        Payment::create([
            'booking_code' => 'BKTEST001',
            'user_id' => $data['user']->id,
            'method' => 'qris',
            'amount' => 70000,
            'status' => 'pending',
            'reference' => 'CALLBACK_AMOUNT_MISMATCH',
        ]);

        $response = $this->postJson(route('payment.callback'), [
            'reference' => 'CALLBACK_AMOUNT_MISMATCH',
            'status' => 'success',
            'amount' => 70000,
        ], [
            'X-Callback-Token' => 'secret-test-token',
        ]);

        $response->assertStatus(422);

        $this->assertDatabaseHas('payments', [
            'reference' => 'CALLBACK_AMOUNT_MISMATCH',
            'status' => 'pending',
        ]);

        $this->assertDatabaseCount('tickets', 0);
    }
public function test_late_success_callback_cannot_pay_expired_booking(): void
{
    config(['services.payment.callback_token' => 'secret-test-token']);

    $data = $this->createBooking();

    Payment::create([
        'booking_code' => 'BKTEST001',
        'user_id' => $data['user']->id,
        'method' => 'qris',
        'amount' => 75000,
        'status' => 'pending',
        'reference' => 'CALLBACK_LATE_SUCCESS',
    ]);

    $data['booking']->update([
        'expires_at' => now()->subMinute(),
    ]);

    $response = $this->postJson(route('payment.callback'), [
        'reference' => 'CALLBACK_LATE_SUCCESS',
        'status' => 'success',
        'amount' => 75000,
    ], [
        'X-Callback-Token' => 'secret-test-token',
    ]);

    $response->assertStatus(409);

    $this->assertDatabaseHas('payments', [
        'reference' => 'CALLBACK_LATE_SUCCESS',
        'status' => 'expired',
    ]);

    $this->assertDatabaseHas('bookings', [
        'id' => $data['booking']->id,
        'status' => 'expired',
    ]);

    $this->assertDatabaseCount('tickets', 0);
}
    public function test_mark_as_paid_rejects_amount_that_does_not_match_booking_total(): void
    {
        $data = $this->createBooking();

        $payment = Payment::create([
            'booking_code' => 'BKTEST001',
            'user_id' => $data['user']->id,
            'method' => 'qris',
            'amount' => 70000,
            'status' => 'pending',
            'reference' => 'PAY_AMOUNT_MISMATCH',
        ]);

        $payment->markAsPaid();

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'pending',
        ]);

        $this->assertDatabaseHas('bookings', [
            'id' => $data['booking']->id,
            'status' => 'pending',
        ]);

        $this->assertDatabaseCount('tickets', 0);
    }

}
