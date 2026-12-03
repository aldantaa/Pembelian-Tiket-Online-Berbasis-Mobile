<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Bus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BusController extends Controller
{
    /**
     * Menampilkan seluruh data armada.
     */
    public function index()
    {
        $buses = Bus::withCount('schedules')
            ->orderBy('nama_bus')
            ->get();

        return response()->json([
            'message' => 'Data armada berhasil diambil.',
            'data' => $buses,
        ]);
    }

    /**
     * Mengambil atribut bus yang aman untuk audit.
     */
    private function busSnapshot(Bus $bus): array
    {
        return [
            'nama_bus' => $bus->nama_bus,
            'nomor_polisi' => $bus->nomor_polisi,
            'kapasitas' => $bus->kapasitas,
            'status' => $bus->status,
        ];
    }

    /**
     * Menambahkan armada baru.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'nama_bus' => ['required', 'string', 'max:100', 'unique:buses,nama_bus'],
            'nomor_polisi' => ['nullable', 'string', 'max:20', 'unique:buses,nomor_polisi'],
            'kapasitas' => ['required', 'integer', 'in:40'],
            'status' => ['required', Rule::in(['aktif', 'nonaktif'])],
        ]);

        $bus = DB::transaction(function () use ($validated) {
            $bus = Bus::create($validated);

            AuditLog::record(
                'bus.created',
                'Bus',
                $bus->id,
                'Admin menambahkan armada ' . $bus->nama_bus . '.',
                null,
                $this->busSnapshot($bus)
            );

            return $bus;
        });

        return response()->json([
            'message' => 'Armada berhasil ditambahkan.',
            'data' => $bus,
        ], 201);
    }

    /**
     * Memperbarui data armada.
     */
    public function update(Request $request, int $id)
    {
        $bus = Bus::findOrFail($id);

        $validated = $request->validate([
            'nama_bus' => [
                'required',
                'string',
                'max:100',
                Rule::unique('buses', 'nama_bus')->ignore($bus->id),
            ],
            'nomor_polisi' => [
                'nullable',
                'string',
                'max:20',
                Rule::unique('buses', 'nomor_polisi')->ignore($bus->id),
            ],
            'kapasitas' => ['required', 'integer', 'in:40'],
            'status' => ['required', Rule::in(['aktif', 'nonaktif'])],
        ]);

        $bus = DB::transaction(function () use ($id, $validated) {
            $bus = Bus::whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();

            $oldValues = $this->busSnapshot($bus);

            $bus->update($validated);
            $bus->refresh();

            $newValues = $this->busSnapshot($bus);

            if ($oldValues !== $newValues) {
                AuditLog::record(
                    'bus.updated',
                    'Bus',
                    $bus->id,
                    'Admin memperbarui data armada ' . $bus->nama_bus . '.',
                    $oldValues,
                    $newValues
                );
            }

            return $bus;
        });

        return response()->json([
            'message' => 'Data armada berhasil diperbarui.',
            'data' => $bus,
        ]);
    }

    /**
     * Menghapus armada yang belum digunakan jadwal.
     */
    public function destroy(int $id)
    {
        $deleted = DB::transaction(function () use ($id) {
            $bus = Bus::whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($bus->schedules()->exists()) {
                return false;
            }

            $oldValues = $this->busSnapshot($bus);
            $busName = $bus->nama_bus;

            $bus->delete();

            AuditLog::record(
                'bus.deleted',
                'Bus',
                $bus->id,
                'Admin menghapus armada ' . $busName . '.',
                $oldValues,
                null
            );

            return true;
        });

        if (!$deleted) {
            return response()->json([
                'message' => 'Armada tidak dapat dihapus karena masih digunakan oleh jadwal.',
            ], 409);
        }

        return response()->json([
            'message' => 'Armada berhasil dihapus.',
        ]);
    }
}
