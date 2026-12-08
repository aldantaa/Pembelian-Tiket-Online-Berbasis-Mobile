<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use App\Models\Schedule;
use App\Models\Seat;
use App\Models\Booking;

class PageController extends Controller
{
    // =====================================================
    // 1. AUTENTIKASI
    // =====================================================

    public function login()
    {
        return view('auth.login');
    }

    public function handleLogin(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        return redirect()->route('schedules');
    }

    public function register()
    {
        return view('auth.register');
    }

    public function handleRegister(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users',
            'password' => 'required|min:6|confirmed',
        ]);

        return redirect()->route('login')
            ->with('success', 'Akun berhasil dibuat, silakan login!');
    }

    public function forgotPasswordForm()
    {
        return view('auth.forgotpassword');
    }

    public function logout(Request $request)
    {
        auth()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    // =====================================================
    // 2. JADWAL DAN PEMILIHAN KURSI
    // =====================================================



    public function showSchedules(Request $request)
    {
    // Validasi input pencarian jadwal.
    $filters = $request->validate([
        'from' => ['nullable', 'string', 'max:100'],
        'to' => ['nullable', 'string', 'max:100'],
        'date' => ['nullable', 'date_format:Y-m-d'],
    ]);

    $query = Schedule::query();

    // Filter kota asal dengan parameter binding.
    if (!empty($filters['from'])) {
        $query->whereRaw(
            'LOWER(kota_asal) LIKE ?',
            ['%' . mb_strtolower(trim($filters['from'])) . '%']
        );
    }

    // Filter kota tujuan dengan parameter binding.
    if (!empty($filters['to'])) {
        $query->whereRaw(
            'LOWER(kota_tujuan) LIKE ?',
            ['%' . mb_strtolower(trim($filters['to'])) . '%']
        );
    }

    // Filter tanggal keberangkatan.
    if (!empty($filters['date'])) {
        $query->whereDate(
            'waktu_keberangkatan',
            $filters['date']
        );
    }

    $schedules = $query
        ->orderBy('waktu_keberangkatan')
        ->get();

    return view('booking.schedules', compact('schedules'));
}



    public function showSeatsBySchedule($schedule_id)
    {
    Booking::releaseExpired(); // baris baru: lepas kursi dari pesanan yang kedaluwarsa

    $schedule = Schedule::findOrFail($schedule_id);

    // Kursi diurutkan A1, A2, A3, A4, B1, dan seterusnya.
    $seats = Seat::where('schedule_id', $schedule->id)
    ->orderByRaw(
        'SUBSTR(seat_number, 1, 1) ASC'
    )
    ->orderByRaw(
        'CAST(SUBSTR(seat_number, 2) AS INTEGER) ASC'
    )
    ->get();

    // Hitung kondisi kursi dari tabel seats.
    $totalSeats = $seats->count();

    $availableSeats = $seats
        ->where('is_booked', false)
        ->count();

    return view('booking.seats', [
        'schedule' => $schedule,
        'seats' => $seats,
        'totalSeats' => $totalSeats,
        'availableSeats' => $availableSeats,
        ]);
    }

    public function passenger(Request $request)
    {
        // Pemrosesan data penumpang merupakan KF-05.
        return view('booking.passenger');
    }

    // =====================================================
    // 3. RIWAYAT TIKET DAN PROFIL
    // =====================================================


    public function tickets()
    {
        return redirect()->route('orders.index');
    }


    public function showTicket($id)
    {
        return view('tickets.show', compact('id'));
    }

    public function profile()
    {
        $user = Auth::user();

        return view('auth.profile', compact('user'));
    }

    public function updateProfile(Request $request)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            'phone' => [
                'nullable',
                'string',
                'max:20',
                Rule::unique('users', 'phone')->ignore($user->id),
            ],
        ]);

        $user->update($validated);

        return redirect()
            ->route('profile')
            ->with('success', 'Profil berhasil diperbarui.');
    }
}
