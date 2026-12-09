<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserTransactionController extends Controller
{
    /**
     * KF-08: Daftar pengguna.
     */
    public function users()
    {
        $users = DB::table('users')
            ->orderByDesc('created_at')
            ->paginate(10);

        $editing = null;

        if (request()->filled('edit')) {
            $editing = DB::table('users')->find(
                (int) request('edit')
            );

            abort_if(!$editing, 404, 'Pengguna tidak ditemukan.');
        }

        return view('admin.users', compact('users', 'editing'));
    }

    /**
     * KF-08: Form edit pengguna.
     */
    public function editUser(int $id)
    {
        $user = DB::table('users')->find($id);

        abort_if(!$user, 404, 'Pengguna tidak ditemukan.');

        $users = DB::table('users')
            ->orderByDesc('created_at')
            ->paginate(10);

        return view('admin.users', [
            'users' => $users,
            'editing' => $user,
        ]);
    }

    /**
     * KF-08: Simpan perubahan pengguna.
     */
    public function updateUser(Request $request, int $id)
    {
    $validated = $request->validate([
        'name' => ['required', 'string', 'max:255'],
        'email' => [
            'required',
            'email',
            'max:255',
            Rule::unique('users', 'email')->ignore($id),
        ],
        'role' => ['required', Rule::in(['user', 'admin'])],
        'password' => ['nullable', 'string', 'min:8'],
    ]);

    // Admin tidak boleh menurunkan hak akses dirinya sendiri.
    if (
        auth()->id() === $id &&
        $validated['role'] !== 'admin'
    ) {
        return back()
            ->withInput()
            ->withErrors([
                'role' => 'Kamu tidak dapat menghapus hak admin sendiri.',
            ]);
    }

    DB::transaction(function () use ($id, $validated) {
        $user = DB::table('users')
            ->where('id', $id)
            ->lockForUpdate()
            ->first();

        abort_if(!$user, 404, 'Pengguna tidak ditemukan.');

        $oldValues = [
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
        ];

        $passwordChanged = !empty($validated['password']);

        $data = [
            'name' => $validated['name'],
            'email' => $validated['email'],
            'role' => $validated['role'],
            'updated_at' => now(),
        ];

        if ($passwordChanged) {
            $data['password'] = Hash::make($validated['password']);
        }

        DB::table('users')
            ->where('id', $id)
            ->update($data);

        $newValues = [
            'name' => $validated['name'],
            'email' => $validated['email'],
            'role' => $validated['role'],
            'password_changed' => $passwordChanged,
        ];

        if (
            $oldValues !== [
                'name' => $newValues['name'],
                'email' => $newValues['email'],
                'role' => $newValues['role'],
            ] || $passwordChanged
        ) {
            AuditLog::record(
                'user.updated',
                'User',
                $id,
                'Admin memperbarui data pengguna ' . $validated['name'] . '.',
                $oldValues,
                $newValues
            );
        }
    });

    return redirect()
        ->route('admin.users')
        ->with('success', 'Data pengguna berhasil diperbarui.');
    }

/**
 * KF-08: Hapus pengguna.
 */
    public function deleteUser(int $id)
    {
        if (auth()->id() === $id) {
            return back()->with(
                'error',
                'Kamu tidak dapat menghapus akun sendiri.'
            );
        }

        $deleted = DB::transaction(function () use ($id) {
            $user = DB::table('users')
                ->where('id', $id)
                ->lockForUpdate()
                ->first();

            abort_if(!$user, 404, 'Pengguna tidak ditemukan.');

            if ($user->role === 'admin') {
                return 'admin';
            }

            $hasBookings = DB::table('bookings')
                ->where('user_id', $id)
                ->exists();

            if ($hasBookings) {
                return 'bookings';
            }

            $oldValues = [
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
            ];

            DB::table('users')
                ->where('id', $id)
                ->delete();

            AuditLog::record(
                'user.deleted',
                'User',
                $id,
                'Admin menghapus pengguna ' . $user->name . '.',
                $oldValues,
                null
            );

            return 'deleted';
        });

        if ($deleted === 'admin') {
            return back()->with(
                'error',
                'Akun admin tidak dapat dihapus melalui fitur ini.'
            );
        }

        if ($deleted === 'bookings') {
            return back()->with(
                'error',
                'Pengguna memiliki riwayat pemesanan. Akun tidak dihapus agar riwayat transaksi tetap terjaga.'
            );
        }

        return redirect()
            ->route('admin.users')
            ->with('success', 'Pengguna berhasil dihapus.');
    }


/**
 * KF-08: Daftar transaksi.
 */
    public function transactions()
    {
        // Satu kode booking dapat memiliki beberapa kursi.
        // Kelompokkan status booking agar satu pembayaran
        // hanya menghasilkan satu baris transaksi.
        $bookingStatuses = DB::table('bookings')
            ->select(
                'booking_code',
                DB::raw('MAX(status) as booking_status')
            )
            ->groupBy('booking_code');

        $transactions = DB::table('payments')
            ->leftJoinSub(
                $bookingStatuses,
                'booking_statuses',
                function ($join) {
                    $join->on(
                        'payments.booking_code',
                        '=',
                        'booking_statuses.booking_code'
                    );
                }
            )
            ->leftJoin(
                'users',
                'payments.user_id',
                '=',
                'users.id'
            )
            ->select(
                'payments.id',
                'payments.booking_code',
                'payments.user_id',
                'users.name as user_name',
                'payments.method',
                'payments.amount',
                'payments.status as payment_status',
                'payments.reference',
                'payments.paid_at',
                'payments.created_at',
                'booking_statuses.booking_status'
            )
            ->orderByDesc('payments.created_at')
            ->paginate(10);

        return view('admin.transactions', compact('transactions'));
    }

public function export()
{
    // Satu kode booking hanya boleh memiliki satu jadwal.
    // Pengelompokan mencegah duplikasi baris transaksi.
    $bookingGroups = DB::table('bookings')
        ->where('status', 'paid')
        ->select(
            'booking_code',
            'schedule_id'
        )
        ->groupBy('booking_code', 'schedule_id');

    $payments = DB::table('payments')
        ->joinSub(
            $bookingGroups,
            'booking_groups',
            function ($join) {
                $join->on(
                    'payments.booking_code',
                    '=',
                    'booking_groups.booking_code'
                );
            }
        )
        ->join(
            'schedules',
            'booking_groups.schedule_id',
            '=',
            'schedules.id'
        )
        ->where('payments.status', 'success')
        ->select(
            'payments.booking_code',
            'payments.amount',
            'payments.paid_at',
            'schedules.kota_asal',
            'schedules.kota_tujuan'
        )
        ->orderByDesc('payments.paid_at')
        ->get();

    $filename = 'laporan-pendapatan-' . now()->format('Ymd-His') . '.csv';

    return response()->streamDownload(function () use ($payments) {
        $output = fopen('php://output', 'w');
        $safeText = static function ($value): string {
            $value = (string) $value;

            if (preg_match('/^[\x00-\x20]*[=+\-@]/', $value)) {
                return "'" . $value;
            }

            return $value;
        };

        // BOM agar karakter UTF-8 terbaca dengan baik di Excel.
        fwrite($output, "\xEF\xBB\xBF");

        fputcsv($output, [
            'Kode Booking',
            'Asal',
            'Tujuan',
            'Jumlah Pembayaran',
            'Tanggal Pembayaran',
        ], ';');

        foreach ($payments as $payment) {
            fputcsv($output, [
                $safeText($payment->booking_code),
                $safeText($payment->kota_asal),
                $safeText($payment->kota_tujuan),
                $payment->amount,
                $payment->paid_at,
            ], ';', '"', '');
        }

        fclose($output);
    }, $filename, [
        'Content-Type' => 'text/csv; charset=UTF-8',
    ]);
}

}
