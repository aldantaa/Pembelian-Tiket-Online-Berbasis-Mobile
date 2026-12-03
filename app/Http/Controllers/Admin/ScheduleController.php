<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Bus;
use App\Models\Alert;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;


class ScheduleController extends Controller
{
    /**
     * Menampilkan daftar jadwal dan formulir tambah/edit.
     */
    public function index()
    {
        $rows = DB::table('schedules')
            ->orderByDesc('waktu_keberangkatan')
            ->get();

        $schedules = $rows->map(function ($row) {
            return [
                'id' => $row->id,
                'bus' => $row->nama_bus,
                'from' => $row->kota_asal,
                'to' => $row->kota_tujuan,
                'depart' => $row->waktu_keberangkatan,
                'arrive' => $row->waktu_tiba,
                'price' => $row->harga,
            ];
        })->all();

        $editing = null;

        if (request()->filled('edit')) {
            $row = DB::table('schedules')
                ->where('id', (int) request('edit'))
                ->first();

            abort_if(!$row, 404, 'Jadwal tidak ditemukan.');

            $editing = [
                'id' => $row->id,
                'bus' => $row->nama_bus,
                'from' => $row->kota_asal,
                'to' => $row->kota_tujuan,
                'depart' => $row->waktu_keberangkatan,
                'arrive' => $row->waktu_tiba,
                'price' => $row->harga,
            ];

            $buses = Bus::where('status', 'aktif')
            ->orderBy('nama_bus')
            ->get();
        }

        return view('admin.schedules', compact('schedules', 'editing'));
    }

    /**
     * Aturan validasi jadwal.
     */
    private function scheduleRules(): array
    {
        return [
            'bus' => ['required', 'string', 'max:100'],
            'from' => ['required', 'string', 'max:255'],
            'to' => ['required', 'string', 'max:255', 'different:from'],
            'depart' => ['required', 'date'],
            'arrive' => ['required', 'date', 'after:depart'],
            'price' => ['required', 'numeric', 'min:0'],
        ];
    }

    /**
 * Mengambil bus yang sudah ada atau membuat bus baru.
 */
private function resolveBus(string $namaBus): Bus
{
    $namaBus = trim($namaBus);

    $bus = Bus::where('nama_bus', $namaBus)->first();

    if ($bus) {
        if ($bus->status !== 'aktif') {
            throw ValidationException::withMessages([
                'bus' => 'Bus tersebut tidak aktif.',
            ]);
        }

        return $bus;
    }

    return Bus::create([
        'nama_bus' => $namaBus,
        'kapasitas' => 40,
        'status' => 'aktif',
    ]);
}

    /**
     * Membuat daftar 40 kursi.
     */
    private function generateSeats(int $scheduleId): void
    {
        $existingSeats = DB::table('seats')
            ->where('schedule_id', $scheduleId)
            ->pluck('seat_number')
            ->all();

        $seats = [];
        $existingSeats = array_flip($existingSeats);

        foreach (range('A', 'J') as $row) {
            foreach (range(1, 4) as $number) {
                $seatNumber = $row . $number;

                if (isset($existingSeats[$seatNumber])) {
                    continue;
                }

                $seats[] = [
                    'schedule_id' => $scheduleId,
                    'seat_number' => $seatNumber,
                    'is_booked' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }

        if (!empty($seats)) {
            DB::table('seats')->insert($seats);
        }
    }
    /**
     * Mengambil atribut jadwal yang aman untuk audit.
     */
    private function scheduleSnapshot(object $schedule): array
    {
        return [
            'bus_id' => $schedule->bus_id,
            'nama_bus' => $schedule->nama_bus,
            'kota_asal' => $schedule->kota_asal,
            'kota_tujuan' => $schedule->kota_tujuan,
            'waktu_keberangkatan' => $schedule->waktu_keberangkatan,
            'waktu_tiba' => $schedule->waktu_tiba,
            'harga' => (float) $schedule->harga,
            'kapasitas' => $schedule->kapasitas,
            'kursi_tersedia' => $schedule->kursi_tersedia,
        ];
    }
    /**
     * Menyimpan jadwal baru beserta 40 kursinya.
     */
    public function store(Request $request)
    {
        $validated = $request->validate($this->scheduleRules());

        DB::transaction(function () use ($validated) {
            $bus = $this->resolveBus($validated['bus']);

            $scheduleId = DB::table('schedules')->insertGetId([
                'bus_id' => $bus->id,
                'nama_bus' => $bus->nama_bus,
                'kota_asal' => $validated['from'],
                'kota_tujuan' => $validated['to'],
                'waktu_keberangkatan' => $validated['depart'],
                'waktu_tiba' => $validated['arrive'],
                'harga' => $validated['price'],
                'kapasitas' => 40,
                'kursi_tersedia' => 40,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $schedule = DB::table('schedules')
    ->where('id', $scheduleId)
    ->first();

            AuditLog::record(
                'schedule.created',
                'Schedule',
                $scheduleId,
                'Admin menambahkan jadwal perjalanan '
                    . $schedule->kota_asal . ' - '
                    . $schedule->kota_tujuan . '.',
                null,
                $this->scheduleSnapshot($schedule)
            );
        });

        return redirect()
            ->route('admin.schedules')
            ->with('success', 'Jadwal berhasil ditambahkan.');
    }

    /**
     * Memperbarui jadwal tanpa menghapus kursi yang sudah dipesan.
     */
    public function update(Request $request, int $id)
    {
        $validated = $request->validate($this->scheduleRules());

        DB::transaction(function () use ($validated, $id) {
        $bus = $this->resolveBus($validated['bus']);
            $oldSchedule = DB::table('schedules')
                ->where('id', $id)
                ->lockForUpdate()
                ->first();

            abort_if(!$oldSchedule, 404, 'Jadwal tidak ditemukan.');
            $oldValues = $this->scheduleSnapshot($oldSchedule);
            // Bandingkan data jadwal lama dan baru.
            $changes = [];

            $fields = [
                'bus_id' => [
                    'label' => 'Bus',
                    'old' => $oldSchedule->bus_id,
                    'new' => $bus->id,
                ],
                'nama_bus' => [
                    'label' => 'Nama bus',
                    'old' => $oldSchedule->nama_bus,
                    'new' => $bus->nama_bus,
                ],
                'kota_asal' => [
                    'label' => 'Kota asal',
                    'old' => $oldSchedule->kota_asal,
                    'new' => $validated['from'],
                ],
                'kota_tujuan' => [
                    'label' => 'Kota tujuan',
                    'old' => $oldSchedule->kota_tujuan,
                    'new' => $validated['to'],
                ],
                'waktu_keberangkatan' => [
                    'label' => 'Waktu keberangkatan',
                    'old' => $oldSchedule->waktu_keberangkatan,
                    'new' => $validated['depart'],
                ],
                'waktu_tiba' => [
                    'label' => 'Waktu tiba',
                    'old' => $oldSchedule->waktu_tiba,
                    'new' => $validated['arrive'],
                ],
                'harga' => [
                    'label' => 'Harga tiket',
                    'old' => (float) $oldSchedule->harga,
                    'new' => (float) $validated['price'],
                ],
            ];

            foreach ($fields as $field) {
                if ((string) $field['old'] !== (string) $field['new']) {
                    $changes[] = $field['label']
                        . ': ' . $field['old']
                        . ' menjadi ' . $field['new'];
                }
            }

            // Pertahankan kursi yang sudah ada.
            $this->generateSeats($id);

            $availableSeats = DB::table('seats')
                ->where('schedule_id', $id)
                ->where('is_booked', false)
                ->count();

            // Simpan perubahan jadwal.
            DB::table('schedules')
                ->where('id', $id)
                ->update([
                    'bus_id' => $bus->id,
                    'nama_bus' => $bus->nama_bus,
                    'kota_asal' => $validated['from'],
                    'kota_tujuan' => $validated['to'],
                    'waktu_keberangkatan' => $validated['depart'],
                    'waktu_tiba' => $validated['arrive'],
                    'harga' => $validated['price'],
                    'kapasitas' => 40,
                    'kursi_tersedia' => $availableSeats,
                    'updated_at' => now(),
                ]);
                $newSchedule = DB::table('schedules')
                ->where('id', $id)
                ->first();

            $newValues = $this->scheduleSnapshot($newSchedule);

            if ($oldValues !== $newValues) {
                AuditLog::record(
                    'schedule.updated',
                    'Schedule',
                    $id,
                    'Admin memperbarui jadwal perjalanan '
                        . $newSchedule->kota_asal . ' - '
                        . $newSchedule->kota_tujuan . '.',
                    $oldValues,
                    $newValues
                );
            }

            // Kirim notifikasi jika memang ada perubahan.
            if (!empty($changes)) {
                $userIds = DB::table('bookings')
                    ->where('schedule_id', $id)
                    ->whereIn('status', ['pending', 'paid'])
                    ->distinct()
                    ->pluck('user_id');

                foreach ($userIds as $userId) {
                    Alert::create([
                        'user_id' => $userId,
                        'schedule_id' => $id,
                        'type' => 'schedule_change',
                        'title' => 'Perubahan jadwal perjalanan',
                        'message' => 'Jadwal perjalanan Anda mengalami perubahan. '
                            . implode('; ', $changes),
                    ]);
                }
            }
        });

        return redirect()
            ->route('admin.schedules')
            ->with('success', 'Jadwal berhasil diperbarui.');
    }
    /**
     * Menghapus jadwal yang belum memiliki pemesanan.
     */
    public function delete(int $id)
    {
        $deleted = DB::transaction(function () use ($id): bool {
            // Kunci jadwal agar tidak dihapus ketika proses booking berjalan.
            $schedule = DB::table('schedules')
                ->where('id', $id)
                ->lockForUpdate()
                ->first();

            abort_if(!$schedule, 404, 'Jadwal tidak ditemukan.');

            // Semua status booking tetap dianggap sebagai riwayat pemesanan.
            $hasBookings = DB::table('bookings')
                ->where('schedule_id', $id)
                ->exists();

            if ($hasBookings) {
                return false;
            }

            $oldValues = $this->scheduleSnapshot($schedule);

            $scheduleDescription = 'Admin menghapus jadwal perjalanan '
                . $schedule->kota_asal . ' - '
                . $schedule->kota_tujuan . '.';

            // Kursi yang terkait akan ikut terhapus melalui foreign key.
            DB::table('schedules')
                ->where('id', $id)
                ->delete();

            AuditLog::record(
                'schedule.deleted',
                'Schedule',
                $id,
                $scheduleDescription,
                $oldValues,
                null
            );

            return true;
        });

        if (!$deleted) {
            return redirect()
                ->route('admin.schedules')
                ->with(
                    'error',
                    'Jadwal tidak dapat dihapus karena sudah memiliki riwayat pemesanan.'
                );
        }

        return redirect()
            ->route('admin.schedules')
            ->with('success', 'Jadwal berhasil dihapus.');
    }
}
