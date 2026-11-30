<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class DirectAdminMailService
{
    protected string $host;
    protected string $daUser;
    protected string $daKey;
    protected string $domain;
    protected int $quota;
    protected int $dailyLimit;

    /**
     * Daftar username resmi/sistem yang tidak boleh diklaim user biasa
     */
    protected array $reservedUsernames = [
        'admin', 'administrator', 'root', 'support', 'cs', 'help',
        'billing', 'finance', 'accounting', 'info', 'contact', 'kontak',
        'noreply', 'no-reply', 'mailer-daemon', 'postmaster', 'webmaster',
        'hostmaster', 'abuse', 'security', 'official', 'sancaka',
        'tokosancaka', 'sancakaexpress', 'hrd', 'legal', 'ceo', 'direktur',
        'owner', 'staff', 'operator', 'marketing', 'sales', 'order',
    ];

    public function __construct()
    {
        $this->host       = rtrim((string) config('services.directadmin.host', env('DA_HOST', 'https://server4.hostdata.id:2222')), '/');
        $this->daUser     = (string) config('services.directadmin.username', env('DA_USERNAME', ''));
        $this->daKey      = (string) config('services.directadmin.login_key', env('DA_LOGIN_KEY', ''));
        $this->domain     = (string) config('services.directadmin.mail_domain', env('DA_MAIL_DOMAIN', 'tokosancaka.com'));
        $this->quota      = (int) config('services.directadmin.mail_quota', env('DA_MAIL_QUOTA', 500));
        $this->dailyLimit = (int) config('services.directadmin.mail_limit', env('DA_MAIL_LIMIT', 50));
    }

    /**
     * Normalisasi dan validasi format username email
     */
    public function normalizeAndValidateUsername(string $rawUsername): array
    {
        // Jika user mengetik "budi@tokosancaka.com", ambil bagian sebelum "@"
        $username = strtolower(trim($rawUsername));
        if (str_contains($username, '@')) {
            $username = explode('@', $username)[0];
        }

        // Hanya izinkan huruf kecil, angka, titik, underscore, strip
        $cleanUser = preg_replace('/[^a-z0-9._-]/', '', $username);

        // Hapus titik/strip di awal atau akhir serta titik ganda (..)
        $cleanUser = trim($cleanUser, '._-');
        $cleanUser = preg_replace('/\.{2,}/', '.', $cleanUser);

        if (strlen($cleanUser) < 3 || strlen($cleanUser) > 32) {
            return [
                'valid'    => false,
                'username' => $cleanUser,
                'message'  => 'Username email harus terdiri dari 3 hingga 32 karakter.',
            ];
        }

        if (!preg_match('/^[a-z0-9][a-z0-9._-]*[a-z0-9]$/', $cleanUser)) {
            return [
                'valid'    => false,
                'username' => $cleanUser,
                'message'  => 'Username harus diawali dan diakhiri huruf atau angka.',
            ];
        }

        if (in_array($cleanUser, $this->reservedUsernames, true)) {
            return [
                'valid'    => false,
                'username' => $cleanUser,
                'message'  => 'Nama email tersebut dilindungi oleh sistem. Silakan pilih nama lain.',
            ];
        }

        return [
            'valid'    => true,
            'username' => $cleanUser,
            'email'    => "{$cleanUser}@{$this->domain}",
        ];
    }

    /**
     * Cek apakah username tersedia (belum dipakai di DB maupun di DirectAdmin)
     */
    public function checkUsernameAvailability(string $desiredUsername): array
    {
        $check = $this->normalizeAndValidateUsername($desiredUsername);
        if (!$check['valid']) {
            return [
                'available' => false,
                'message'   => $check['message'],
            ];
        }

        $fullEmail = $check['email'];

        // 1. Cek di tabel Pengguna lokal
        if (User::where('webmail_email', $fullEmail)->exists()) {
            return [
                'available' => false,
                'email'     => $fullEmail,
                'message'   => "Alamat {$fullEmail} sudah digunakan pengguna lain.",
            ];
        }

        // 2. Cek langsung ke daftar akun POP di DirectAdmin
        $listResponse = $this->requestDirectAdmin([
            'action' => 'list',
            'domain' => $this->domain,
        ]);

        if ($listResponse['success'] && isset($listResponse['data']['list']) && is_array($listResponse['data']['list'])) {
            $existingUsers = array_map('strtolower', $listResponse['data']['list']);
            if (in_array($check['username'], $existingUsers, true)) {
                return [
                    'available' => false,
                    'email'     => $fullEmail,
                    'message'   => "Alamat {$fullEmail} sudah terdaftar di server.",
                ];
            }
        }

        return [
            'available' => true,
            'username'  => $check['username'],
            'email'     => $fullEmail,
            'message'   => "Alamat {$fullEmail} tersedia!",
        ];
    }

    /**
     * Membuat akun mailbox baru di DirectAdmin via CMD_API_POP (Method dasar)
     */
    public function createMailbox(string $username, string $password): array
    {
        $check = $this->normalizeAndValidateUsername($username);
        if (!$check['valid']) {
            return [
                'success' => false,
                'message' => $check['message'],
            ];
        }

        $cleanUser = $check['username'];
        $fullEmail = $check['email'];

        if (strlen($password) < 8) {
            return [
                'success' => false,
                'message' => 'Password mailbox minimal 8 karakter dengan kombinasi huruf besar, huruf kecil, dan angka.',
            ];
        }

        $apiResult = $this->requestDirectAdmin([
            'action'  => 'create',
            'domain'  => $this->domain,
            'user'    => $cleanUser,
            'passwd'  => $password,
            'passwd2' => $password,
            'quota'   => $this->quota,
            'limit'   => $this->dailyLimit,
        ]);

        if ($apiResult['success']) {
            Log::info("LOG LOG: [DIRECTADMIN MAIL] Sukses membuat mailbox {$fullEmail}");
            return [
                'success'  => true,
                'username' => $cleanUser,
                'email'    => $fullEmail,
                'quota'    => $this->quota,
                'message'  => "Alamat email {$fullEmail} berhasil dibuat!",
            ];
        }

        Log::error('LOG LOG: [DIRECTADMIN MAIL GAGAL]', [
            'username' => $cleanUser,
            'response' => $apiResult['data'] ?? [],
        ]);

        return [
            'success' => false,
            'message' => $apiResult['message'],
        ];
    }

    /**
     * Membuat mailbox sekaligus mengikatnya ke akun User (SSO Sancaka Mail ala Gmail)
     */
    public function createMailboxForUser(User $user, string $desiredUsername, ?string $customPassword = null): array
    {
        if (!empty($user->webmail_email)) {
            return [
                'success' => false,
                'message' => "Akun Anda sudah memiliki alamat email aktif ({$user->webmail_email}).",
            ];
        }

        $availability = $this->checkUsernameAvailability($desiredUsername);
        if (!$availability['available']) {
            return [
                'success' => false,
                'message' => $availability['message'],
            ];
        }

        // Generate password kuat otomatis (huruf besar, huruf kecil, angka) jika user tidak mengisi manual
        $rawPassword = $customPassword ?: ('ScK' . Str::random(10) . random_int(10, 99));

        $created = $this->createMailbox($availability['username'], $rawPassword);
        if (!$created['success']) {
            return $created;
        }

        // Simpan ke tabel Pengguna dalam bentuk terenkripsi
        $user->webmail_email    = $created['email'];
        $user->webmail_password = Crypt::encryptString($rawPassword);
        $user->save();

        Log::info('LOG LOG: [DIRECTADMIN MAIL USER LINKED]', [
            'user_id' => $user->id_pengguna ?? $user->id,
            'email'   => $created['email'],
        ]);

        return [
            'success' => true,
            'email'   => $created['email'],
            'quota'   => $this->quota,
            'message' => "Selamat! Alamat email {$created['email']} siap digunakan.",
        ];
    }

    /**
     * Reset / sinkronisasi ulang password mailbox user antara DirectAdmin & DB
     */
    public function syncOrResetUserPassword(User $user, ?string $newPassword = null): array
    {
        if (empty($user->webmail_email)) {
            return [
                'success' => false,
                'message' => 'User belum memiliki alamat webmail.',
            ];
        }

        $username = explode('@', $user->webmail_email)[0];
        $rawPassword = $newPassword ?: ('ScK' . Str::random(10) . random_int(10, 99));

        $apiResult = $this->requestDirectAdmin([
            'action'  => 'modify',
            'domain'  => $this->domain,
            'user'    => $username,
            'passwd'  => $rawPassword,
            'passwd2' => $rawPassword,
            'quota'   => $this->quota,
            'limit'   => $this->dailyLimit,
        ]);

        if (!$apiResult['success']) {
            Log::error('LOG LOG: [DIRECTADMIN MAIL RESET PASSWORD GAGAL]', [
                'email'    => $user->webmail_email,
                'response' => $apiResult['data'] ?? [],
            ]);

            return [
                'success' => false,
                'message' => $apiResult['message'],
            ];
        }

        $user->webmail_password = Crypt::encryptString($rawPassword);
        $user->save();

        Log::info("LOG LOG: [DIRECTADMIN MAIL] Password mailbox {$user->webmail_email} berhasil disinkronkan.");

        return [
            'success' => true,
            'message' => 'Kredensial mailbox berhasil diperbarui.',
        ];
    }

    /**
     * Mengambil pemakaian kuota storage mailbox (dalam MB) untuk ditampilkan di UI
     */
    public function getMailboxUsage(string $emailOrUsername): array
    {
        $username = strtolower(trim(explode('@', $emailOrUsername)[0]));

        $apiResult = $this->requestDirectAdmin([
            'action' => 'list',
            'domain' => $this->domain,
            'type'   => 'quota',
        ]);

        if ($apiResult['success'] && isset($apiResult['data'][$username])) {
            parse_str($apiResult['data'][$username], $quotaInfo);
            $usedMb  = round((float) ($quotaInfo['usage'] ?? 0), 2);
            $limitMb = (int) ($quotaInfo['quota'] ?? $this->quota);

            return [
                'success' => true,
                'used_mb' => $usedMb,
                'quota_mb'=> $limitMb,
                'percent' => $limitMb > 0 ? min(100, round(($usedMb / $limitMb) * 100, 1)) : 0,
            ];
        }

        return [
            'success'  => false,
            'used_mb'  => 0,
            'quota_mb' => $this->quota,
            'percent'  => 0,
        ];
    }

    /**
     * Menghapus akun mailbox dari server DirectAdmin
     */
    public function deleteMailbox(string $emailOrUsername): array
    {
        $username = strtolower(trim(explode('@', $emailOrUsername)[0]));

        $apiResult = $this->requestDirectAdmin([
            'action' => 'delete',
            'domain' => $this->domain,
            'user'   => $username,
        ]);

        if ($apiResult['success']) {
            Log::info("LOG LOG: [DIRECTADMIN MAIL] Mailbox {$username}@{$this->domain} dihapus.");
            return [
                'success' => true,
                'message' => "Mailbox {$username}@{$this->domain} berhasil dihapus.",
            ];
        }

        Log::error('LOG LOG: [DIRECTADMIN MAIL DELETE GAGAL]', [
            'username' => $username,
            'response' => $apiResult['data'] ?? [],
        ]);

        return [
            'success' => false,
            'message' => $apiResult['message'],
        ];
    }

    /**
     * Helper terpusat untuk eksekusi request ke API DirectAdmin CMD_API_POP
     */
    protected function requestDirectAdmin(array $payload): array
    {
        if (empty($this->daUser) || empty($this->daKey)) {
            Log::error('LOG LOG: [DIRECTADMIN MAIL] DA_USERNAME atau DA_LOGIN_KEY belum diatur di .env');
            return [
                'success' => false,
                'message' => 'Konfigurasi server mail belum lengkap. Hubungi administrator.',
            ];
        }

        try {
            $response = Http::withBasicAuth($this->daUser, $this->daKey)
                ->asForm()
                ->timeout(15)
                ->post("{$this->host}/CMD_API_POP", $payload);

            $rawBody = $response->body();
            parse_str($rawBody, $result);

            // Deteksi jika DirectAdmin mengembalikan halaman HTML login (tanda Login Key salah / expired)
            if (str_contains($rawBody, '<html') || str_contains($rawBody, '<!DOCTYPE')) {
                Log::error('LOG LOG: [DIRECTADMIN MAIL AUTH ERROR] Login Key ditolak atau tidak memiliki izin CMD_API_POP.');
                return [
                    'success' => false,
                    'message' => 'Autentikasi ke server mail ditolak. Periksa DA_LOGIN_KEY.',
                ];
            }

            if ($response->successful() && (($result['error'] ?? '1') === '0' || !isset($result['error']))) {
                return [
                    'success' => true,
                    'data'    => $result,
                    'message' => $result['text'] ?? 'OK',
                ];
            }

            $errorDetail = trim(strip_tags((string) ($result['details'] ?? $result['text'] ?? 'Gagal memproses permintaan ke mail server.')));

            return [
                'success' => false,
                'data'    => $result,
                'message' => $errorDetail,
            ];
        } catch (\Throwable $e) {
            Log::error('LOG LOG: [DIRECTADMIN MAIL EXCEPTION] ' . $e->getMessage());
            return [
                'success' => false,
                'message' => 'Tidak dapat terhubung ke mail server. Silakan coba lagi.',
            ];
        }
    }
}
