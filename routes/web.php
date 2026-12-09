
<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\PageController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\Admin\UserTransactionController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\ScheduleController;
use App\Http\Controllers\Admin\OrderHistoryController;
use App\Http\Controllers\Admin\AlertController;
use App\Http\Controllers\Admin\BusController;
use App\Http\Controllers\AlertController as UserAlertController;

/*
|--------------------------------------------------------------------------
| HALAMAN AWAL DAN AUTENTIKASI
|--------------------------------------------------------------------------
*/

Route::get('/', [PageController::class, 'login'])->name('home.login');

Route::get('/login', [PageController::class, 'login'])->name('login');
Route::post('/login', [AuthController::class, 'login']);

// Permintaan tautan reset password
Route::get('/forgotpassword', [
    PasswordResetController::class,
    'showLinkRequestForm',
])->name('password.request');

Route::post('/forgotpassword', [
    PasswordResetController::class,
    'sendResetLinkEmail',
])->name('password.email');

// Form password baru dari tautan email
Route::get('/reset-password/{token}', [
    PasswordResetController::class,
    'showResetForm',
])->name('password.reset');

Route::post('/reset-password', [
    PasswordResetController::class,
    'reset',
])->name('password.update');

Route::get('/register', [PageController::class, 'register'])->name('register');
Route::post('/register', [AuthController::class, 'register'])->name('register.post');



/*
|--------------------------------------------------------------------------
| ADMIN
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'admin'])->prefix('admin')->group(function () {

    // Dashboard dan laporan
    Route::get('/dashboard', [ReportController::class, 'dashboard'])
        ->name('admin.dashboard');

    Route::get('/export', [UserTransactionController::class, 'export'])
    ->name('admin.export');

        // Pengelolaan jadwal bus
    Route::get('/schedules', [ScheduleController::class, 'index'])
        ->name('admin.schedules');

    Route::post('/schedules', [ScheduleController::class, 'store'])
        ->name('admin.schedules.store');

    Route::put('/schedules/{id}', [ScheduleController::class, 'update'])
        ->whereNumber('id')
        ->name('admin.schedules.update');

    Route::delete('/schedules/{id}', [ScheduleController::class, 'delete'])
        ->whereNumber('id')
        ->name('admin.schedules.delete');

    // Pengelolaan pengguna
    Route::get('/users', [UserTransactionController::class, 'users'])
        ->name('admin.users');

    Route::get('/user', [UserTransactionController::class, 'users'])
        ->name('admin.user');

    Route::get('/users/{id}/edit', [UserTransactionController::class, 'editUser'])
        ->whereNumber('id')
        ->name('admin.users.edit');

    Route::put('/users/{id}', [UserTransactionController::class, 'updateUser'])
        ->whereNumber('id')
        ->name('admin.users.update');

    Route::delete('/users/{id}', [UserTransactionController::class, 'deleteUser'])
        ->whereNumber('id')
        ->name('admin.users.delete');

    // Riwayat pemesanan
    Route::get('/orders', [OrderHistoryController::class, 'index'])
        ->name('admin.orders');

    // Notifikasi dan peringatan
    Route::get('/alerts', [AlertController::class, 'index'])
        ->name('admin.alerts');

        // Riwayat transaksi (hanya menampilkan data)
    Route::get('/transactions', [UserTransactionController::class, 'transactions'])
        ->name('admin.transactions');

    // Pengelolaan armada bus
    Route::get('/buses', [BusController::class, 'index'])
        ->name('admin.buses');

    Route::post('/buses', [BusController::class, 'store'])
        ->name('admin.buses.store');

    Route::put('/buses/{id}', [BusController::class, 'update'])
        ->whereNumber('id')
        ->name('admin.buses.update');

    Route::delete('/buses/{id}', [BusController::class, 'destroy'])
        ->whereNumber('id')
        ->name('admin.buses.delete');
});


/*
|--------------------------------------------------------------------------
| JADWAL BUS UNTUK PENGGUNA
|--------------------------------------------------------------------------
*/

Route::middleware('not.admin')->group(function () {
Route::get('/schedules', [PageController::class, 'showSchedules'])
->name('schedules');

Route::get('/schedules/{schedule_id}/seats', [
PageController::class,
'showSeatsBySchedule',
])->whereNumber('schedule_id')->name('booking.seats');
});



/*
|--------------------------------------------------------------------------
| CALLBACK PEMBAYARAN
|--------------------------------------------------------------------------
*/

Route::post('/payment/callback', [PaymentController::class, 'callback'])
    ->name('payment.callback');


/*
|--------------------------------------------------------------------------
| FITUR PENGGUNA YANG MEMERLUKAN LOGIN
|--------------------------------------------------------------------------
*/

Route::middleware('auth')->group(function () {

    Route::get('/passenger', [BookingController::class, 'passenger'])
        ->name('passenger');

    Route::post('/bookings', [BookingController::class, 'store'])
        ->name('bookings.store');

    Route::get('/payment/{booking_code}', [PaymentController::class, 'show'])
        ->name('payment.show');

    Route::post('/payment/{booking_code}/pay', [PaymentController::class, 'pay'])
        ->name('payment.pay');

    Route::get('/payment/{booking_code}/confirmation', [
        PaymentController::class,
        'confirmation',
    ])->name('payment.confirmation');

    if (app()->environment('local')) {
        Route::post('/payment/{booking_code}/simulate', [
            PaymentController::class,
            'simulate',
        ])->name('payment.simulate');
    }

    Route::get('/orders', [OrderController::class, 'index'])
        ->name('orders.index');

    Route::get('/orders/{booking_code}', [OrderController::class, 'show'])
        ->name('orders.show');

    Route::get('/profile', [PageController::class, 'profile'])
        ->name('profile');

    Route::post('/profile', [PageController::class, 'updateProfile'])
    ->name('profile.update');

    Route::post('/logout', [PageController::class, 'logout'])
    ->name('logout');

    Route::get('/tickets', [PageController::class, 'tickets'])
        ->name('tickets.index');

    Route::get('/tickets/{booking_code}', [OrderController::class, 'show'])
    ->name('tickets.show');

    // Notifikasi pengguna
    Route::get('/alerts', [UserAlertController::class, 'index'])
        ->name('alerts.index');

    Route::patch('/alerts/{id}/read', [UserAlertController::class, 'markAsRead'])
        ->whereNumber('id')
        ->name('alerts.read');

    Route::patch('/alerts/read-all', [UserAlertController::class, 'markAllAsRead'])
        ->name('alerts.read-all');

});
