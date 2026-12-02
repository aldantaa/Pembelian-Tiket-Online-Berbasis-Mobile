<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use App\Models\User;
use Illuminate\Validation\Rule;

class AuthController extends Controller
{

    public function login(Request $request)
    {
        $validated = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ]);

        $login = trim($validated['login']);

        // Membuat kunci berdasarkan identitas login dan alamat IP.
        $throttleKey = Str::lower($login) . '|' . $request->ip();

        // Maksimal 3 percobaan gagal.
        if (RateLimiter::tooManyAttempts($throttleKey, 3)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            return back()
                ->withErrors([
                    'login' => "Terlalu banyak percobaan login. Silakan coba lagi dalam {$seconds} detik.",
                ])
                ->onlyInput('login');
        }

        // Mendeteksi email atau nomor telepon.
        $field = filter_var($login, FILTER_VALIDATE_EMAIL)
            ? 'email'
            : 'phone';

        $credentials = [
            $field => $login,
            'password' => $validated['password'],
        ];

        // Memeriksa autentikasi pengguna.
        if (Auth::attempt($credentials)) {

            // Menghapus hitungan kegagalan login.
            RateLimiter::clear($throttleKey);

            // Memperbarui session setelah login.
            $request->session()->regenerate();

            $user = Auth::user();

            // Redirect berdasarkan role.
            if ($user->role === 'admin') {
                return redirect('/admin/dashboard');
            }

            return redirect()->intended('/schedules');
        }

        // Mencatat kegagalan selama 300 detik (5 menit).
        RateLimiter::hit($throttleKey, 300);

        return back()
            ->withErrors([
                'login' => 'Email/nomor telepon atau password salah.',
            ])
            ->onlyInput('login');
    }


    public function register(Request $request)
    {
        $validatedData = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                'unique:users,email',
            ],
            'phone' => [
                'required',
                'string',
                'max:20',
                'unique:users,phone',
            ],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        User::create([
            'name' => $validatedData['name'],
            'email' => $validatedData['email'],
            'phone' => $validatedData['phone'],
            'password' => Hash::make($validatedData['password']),
            'role' => 'user',
        ]);

        return redirect('/login')
            ->with('success', 'Registrasi berhasil! Silakan masuk.');
    }
}
