<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Akun demo untuk lokal. Semua password: "password".
 * Login bisa pakai username ATAU email.
 * Aman dijalankan berulang (pakai updateOrCreate berdasarkan username).
 */
class UserSeeder extends Seeder
{
    public function run(): void
    {
        $akun = [
            ['name' => 'Muhamad Ibnul Fida',        'nickname' => 'Ibnu', 'username' => 'admin',   'email' => 'admin@bengkel.test',    'role' => Role::Admin],
            ['name' => 'M. Al Ghifari',             'nickname' => 'Al Ghifari', 'username' => 'pemilik', 'email' => 'pemilik@bengkel.test',  'role' => Role::Pemilik],
            ['name' => 'Nur Inayah Yusrizal',       'nickname' => 'Nur Inayah', 'username' => 'kasir',   'email' => 'kasir@bengkel.test',    'role' => Role::Kasir],
            ['name' => 'Bayu Sardo Situmorang',     'nickname' => 'Bayu', 'username' => 'bayu',    'email' => 'mekanik1@bengkel.test', 'role' => Role::Mekanik],
            ['name' => 'Khoiril Chandra Kurniawan', 'nickname' => 'Khoiril', 'username' => 'khoiril', 'email' => 'mekanik2@bengkel.test', 'role' => Role::Mekanik],
            ['name' => 'Rudi Hartono',              'nickname' => null, 'username' => 'rudi',    'email' => 'mekanik3@bengkel.test', 'role' => Role::Mekanik],
            ['name' => 'Joko Susilo',               'nickname' => null, 'username' => 'joko',    'email' => 'mekanik4@bengkel.test', 'role' => Role::Mekanik],
        ];

        foreach ($akun as $data) {
            User::updateOrCreate(
                ['username' => $data['username']],
                [
                    'name' => $data['name'],
                    'nickname' => $data['nickname'],
                    'email' => $data['email'],
                    'role' => $data['role'],
                    'password' => 'password', // di-hash otomatis lewat cast di model User
                ],
            );
        }
    }
}
