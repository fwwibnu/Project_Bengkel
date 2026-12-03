<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Halaman di luar panel (nota, laporan cetak) yang butuh login → ke halaman login panel
        $middleware->redirectGuestsTo(fn () => route('filament.app.auth.login'));

        // Notifikasi Midtrans datang dari server Midtrans, bukan dari form web → tanpa token CSRF
        $middleware->validateCsrfTokens(except: ['midtrans/notification']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
