<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Bus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        return User::factory()->create([
            'role' => 'admin',
        ]);
    }

    private function createBus(array $attributes = []): Bus
    {
        return Bus::create(array_merge([
            'nama_bus' => 'Harapan Jaya',
            'nomor_polisi' => 'AE1234AB',
            'kapasitas' => 40,
            'status' => 'aktif',
        ], $attributes));
    }

    private function createSchedule(Bus $bus): int
    {
        return DB::table('schedules')->insertGetId([
            'bus_id' => $bus->id,
            'nama_bus' => $bus->nama_bus,
            'kota_asal' => 'Madiun',
            'kota_tujuan' => 'Surabaya',
            'waktu_keberangkatan' => '2026-12-10 08:00:00',
            'waktu_tiba' => '2026-12-10 11:00:00',
            'harga' => 75000,
            'kapasitas' => 40,
            'kursi_tersedia' => 40,
            'fasilitas' => 'AC',
            'status' => 'scheduled',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function assertAuditExists(
        string $action,
        string $type,
        int $id
    ): AuditLog {
        $this->assertDatabaseHas('audit_logs', [
            'action' => $action,
            'auditable_type' => $type,
            'auditable_id' => $id,
        ]);

        return AuditLog::where('action', $action)
            ->where('auditable_type', $type)
            ->where('auditable_id', $id)
            ->latest('id')
            ->firstOrFail();
    }

    public function test_bus_creation_is_recorded_in_audit_log(): void
    {
        $admin = $this->createAdmin();

        $response = $this->actingAs($admin)
            ->postJson(route('admin.buses.store'), [
                'nama_bus' => 'Harapan Jaya',
                'nomor_polisi' => 'AE1234AB',
                'kapasitas' => 40,
                'status' => 'aktif',
            ]);

        $response->assertCreated();

        $bus = Bus::where('nama_bus', 'Harapan Jaya')->firstOrFail();

        $audit = $this->assertAuditExists(
            'bus.created',
            'Bus',
            $bus->id
        );

        $this->assertNull($audit->old_values);
        $this->assertSame(
            'Harapan Jaya',
            $audit->new_values['nama_bus']
        );
        $this->assertSame($admin->id, $audit->user_id);
    }

    public function test_bus_update_is_recorded_in_audit_log(): void
    {
        $admin = $this->createAdmin();
        $bus = $this->createBus();

        $response = $this->actingAs($admin)
            ->putJson(route('admin.buses.update', $bus->id), [
                'nama_bus' => 'Bus Baru',
                'nomor_polisi' => 'AE5678CD',
                'kapasitas' => 40,
                'status' => 'nonaktif',
            ]);

        $response->assertOk();

        $audit = $this->assertAuditExists(
            'bus.updated',
            'Bus',
            $bus->id
        );

        $this->assertSame(
            'Harapan Jaya',
            $audit->old_values['nama_bus']
        );

        $this->assertSame(
            'Bus Baru',
            $audit->new_values['nama_bus']
        );
    }

    public function test_bus_deletion_is_recorded_in_audit_log(): void
    {
        $this->actingAs($this->createAdmin());

        $bus = $this->createBus();

        $response = $this->deleteJson(
            route('admin.buses.delete', $bus->id)
        );

        $response->assertOk();

        $this->assertDatabaseMissing('buses', [
            'id' => $bus->id,
        ]);

        $audit = $this->assertAuditExists(
            'bus.deleted',
            'Bus',
            $bus->id
        );

        $this->assertSame(
            'Harapan Jaya',
            $audit->old_values['nama_bus']
        );

        $this->assertNull($audit->new_values);
    }

    public function test_bus_deletion_blocked_by_schedule_does_not_create_audit(): void
    {
        $this->actingAs($this->createAdmin());

        $bus = $this->createBus();

        $this->createSchedule($bus);

        $response = $this->deleteJson(
            route('admin.buses.delete', $bus->id)
        );

        $response->assertStatus(409);

        $this->assertDatabaseHas('buses', [
            'id' => $bus->id,
        ]);

        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'bus.deleted',
            'auditable_type' => 'Bus',
            'auditable_id' => $bus->id,
        ]);
    }

    public function test_schedule_creation_is_recorded_in_audit_log(): void
    {
        $admin = $this->createAdmin();

        $response = $this->actingAs($admin)
            ->post(route('admin.schedules.store'), [
                'bus' => 'Harapan Jaya',
                'from' => 'Madiun',
                'to' => 'Surabaya',
                'depart' => '2026-12-10 08:00:00',
                'arrive' => '2026-12-10 11:00:00',
                'price' => 75000,
            ]);

        $response->assertRedirect(route('admin.schedules'));

        $schedule = DB::table('schedules')
            ->where('kota_asal', 'Madiun')
            ->where('kota_tujuan', 'Surabaya')
            ->first();

        $this->assertNotNull($schedule);

        $audit = $this->assertAuditExists(
            'schedule.created',
            'Schedule',
            $schedule->id
        );

        $this->assertSame(
            'Madiun',
            $audit->new_values['kota_asal']
        );

        $this->assertSame(
            'Surabaya',
            $audit->new_values['kota_tujuan']
        );

        $this->assertNull($audit->old_values);
    }

    public function test_schedule_update_is_recorded_in_audit_log(): void
    {
        $this->actingAs($this->createAdmin());

        $bus = $this->createBus();
        $scheduleId = $this->createSchedule($bus);

        $response = $this->put(
            route('admin.schedules.update', $scheduleId),
            [
                'bus' => 'Harapan Jaya',
                'from' => 'Madiun',
                'to' => 'Malang',
                'depart' => '2026-12-10 09:00:00',
                'arrive' => '2026-12-10 12:00:00',
                'price' => 90000,
            ]
        );

        $response->assertRedirect(route('admin.schedules'));

        $audit = $this->assertAuditExists(
            'schedule.updated',
            'Schedule',
            $scheduleId
        );

        $this->assertSame(
            'Surabaya',
            $audit->old_values['kota_tujuan']
        );

        $this->assertSame(
            'Malang',
            $audit->new_values['kota_tujuan']
        );
    }

    public function test_schedule_deletion_is_recorded_in_audit_log(): void
    {
        $this->actingAs($this->createAdmin());

        $bus = $this->createBus();
        $scheduleId = $this->createSchedule($bus);

        $response = $this->delete(
            route('admin.schedules.delete', $scheduleId)
        );

        $response->assertRedirect(route('admin.schedules'));

        $this->assertDatabaseMissing('schedules', [
            'id' => $scheduleId,
        ]);

        $audit = $this->assertAuditExists(
            'schedule.deleted',
            'Schedule',
            $scheduleId
        );

        $this->assertSame(
            'Madiun',
            $audit->old_values['kota_asal']
        );

        $this->assertNull($audit->new_values);
    }

    public function test_schedule_deletion_blocked_by_booking_does_not_create_audit(): void
    {
        $this->actingAs($this->createAdmin());

        $bus = $this->createBus();
        $scheduleId = $this->createSchedule($bus);

        $user = User::factory()->create();

        $seatId = DB::table('seats')->insertGetId([
            'schedule_id' => $scheduleId,
            'seat_number' => 'A1',
            'is_booked' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('bookings')->insert([
            'user_id' => $user->id,
            'schedule_id' => $scheduleId,
            'seat_id' => $seatId,
            'status' => 'paid',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->delete(
            route('admin.schedules.delete', $scheduleId)
        );

        $response->assertRedirect(route('admin.schedules'));

        $this->assertDatabaseHas('schedules', [
            'id' => $scheduleId,
        ]);

        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'schedule.deleted',
            'auditable_type' => 'Schedule',
            'auditable_id' => $scheduleId,
        ]);
    }

    public function test_user_update_is_recorded_without_storing_password_or_hash(): void
    {
        $admin = $this->createAdmin();

        $user = User::factory()->create([
            'name' => 'Pengguna Lama',
            'role' => 'user',
        ]);

        $plainPassword = 'PasswordBaru123';

        $response = $this->actingAs($admin)
            ->put(route('admin.users.update', $user->id), [
                'name' => 'Pengguna Baru',
                'email' => 'penggunabaru@example.com',
                'role' => 'user',
                'password' => $plainPassword,
            ]);

        $response->assertRedirect(route('admin.users'));

        $updatedUser = User::findOrFail($user->id);

        $this->assertTrue(
            Hash::check($plainPassword, $updatedUser->password)
        );

        $audit = $this->assertAuditExists(
            'user.updated',
            'User',
            $user->id
        );

        $this->assertSame(
            'Pengguna Lama',
            $audit->old_values['name']
        );

        $this->assertSame(
            'Pengguna Baru',
            $audit->new_values['name']
        );

        $this->assertTrue(
            $audit->new_values['password_changed']
        );

        $auditJson = json_encode([
            $audit->old_values,
            $audit->new_values,
            $audit->description,
        ]);

        $this->assertStringNotContainsString(
            $plainPassword,
            $auditJson
        );

        $this->assertStringNotContainsString(
            $updatedUser->password,
            $auditJson
        );
    }

    public function test_user_deletion_is_recorded_in_audit_log(): void
    {
        $this->actingAs($this->createAdmin());

        $user = User::factory()->create([
            'name' => 'Pengguna Dihapus',
            'role' => 'user',
        ]);

        $response = $this->delete(
            route('admin.users.delete', $user->id)
        );

        $response->assertRedirect(route('admin.users'));

        $this->assertDatabaseMissing('users', [
            'id' => $user->id,
        ]);

        $audit = $this->assertAuditExists(
            'user.deleted',
            'User',
            $user->id
        );

        $this->assertSame(
            'Pengguna Dihapus',
            $audit->old_values['name']
        );

        $this->assertNull($audit->new_values);
    }

    public function test_regular_user_cannot_access_admin_endpoints(): void
    {
        $user = User::factory()->create([
            'role' => 'user',
        ]);

        $this->actingAs($user)
            ->getJson(route('admin.buses'))
            ->assertForbidden();

        $this->get(route('admin.schedules'))
            ->assertForbidden();

        $this->get(route('admin.users'))
            ->assertForbidden();

        $this->assertDatabaseCount('audit_logs', 0);
    }
}
