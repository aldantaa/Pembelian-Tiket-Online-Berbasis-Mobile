<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminScheduleTest extends TestCase
{
    use RefreshDatabase;

    private function loginAdmin(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
        ]);

        $this->actingAs($admin);
    }

    private function createSchedule(): int
    {
        return DB::table('schedules')->insertGetId([
            'kota_asal' => 'Madiun',
            'kota_tujuan' => 'Surabaya',
            'waktu_keberangkatan' => '2026-12-10 08:00:00',
            'waktu_tiba' => '2026-12-10 11:00:00',
            'nama_bus' => 'Harapan Jaya',
            'harga' => 75000,
            'kapasitas' => 40,
            'kursi_tersedia' => 40,
            'fasilitas' => 'AC',
            'status' => 'scheduled',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createSeat(int $scheduleId): int
    {
        return DB::table('seats')->insertGetId([
            'schedule_id' => $scheduleId,
            'seat_number' => 'A1',
            'is_booked' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_admin_can_delete_schedule_without_bookings(): void
    {
        $this->loginAdmin();

        $scheduleId = $this->createSchedule();
        $seatId = $this->createSeat($scheduleId);

        $response = $this->delete(
            route('admin.schedules.delete', $scheduleId)
        );

        $response->assertRedirect(route('admin.schedules'));

        $this->assertDatabaseMissing('schedules', [
            'id' => $scheduleId,
        ]);

        $this->assertDatabaseMissing('seats', [
            'id' => $seatId,
        ]);
    }

    public function test_admin_cannot_delete_schedule_with_booking_history(): void
    {
        $this->loginAdmin();

        $user = User::factory()->create();

        foreach (['pending', 'paid', 'cancelled', 'expired'] as $status) {
            $scheduleId = $this->createSchedule();
            $seatId = $this->createSeat($scheduleId);

            $bookingId = DB::table('bookings')->insertGetId([
                'user_id' => $user->id,
                'schedule_id' => $scheduleId,
                'seat_id' => $seatId,
                'status' => $status,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $response = $this->delete(
                route('admin.schedules.delete', $scheduleId)
            );

            $response->assertRedirect(route('admin.schedules'));

            $response->assertSessionHas(
                'error',
                'Jadwal tidak dapat dihapus karena sudah memiliki riwayat pemesanan.'
            );

            $this->assertDatabaseHas('schedules', [
                'id' => $scheduleId,
            ]);

            $this->assertDatabaseHas('seats', [
                'id' => $seatId,
            ]);

            $this->assertDatabaseHas('bookings', [
                'id' => $bookingId,
                'schedule_id' => $scheduleId,
                'status' => $status,
            ]);
        }
    }

    public function test_admin_cannot_delete_nonexistent_schedule(): void
    {
        $this->loginAdmin();

        $this->delete(
            route('admin.schedules.delete', 999999)
        )->assertNotFound();
    }
}
