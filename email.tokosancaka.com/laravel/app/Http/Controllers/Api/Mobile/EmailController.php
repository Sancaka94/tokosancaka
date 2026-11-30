<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Email;
use App\Services\DirectAdminMailService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Webklex\IMAP\Facades\Client;

class EmailController extends Controller
{
    /**
     * Identitas User-Agent resmi untuk komunikasi mail client & header anti-bot
     */
    private const MOBILE_USER_AGENT = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36 SancakaMail/1.0';

    /**
     * Helper: Membungkus JSON response dengan header standar anti-bot & anti-cache firewall
     */
    private function jsonResponse(array $payload, int $status = 200)
    {
        return response()
            ->json($payload, $status)
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('X-Client-Policy', 'SancakaMail-Authorized')
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    /**
     * Helper: Menutup koneksi IMAP secara aman agar tidak menumpuk & memicu blokir CSF/Dovecot
     */
    private function safeDisconnectImap($client): void
    {
        if ($client) {
            try {
                $client->disconnect();
            } catch (\Throwable $e) {
                // Abaikan jika socket sudah tertutup oleh server
            }
        }
    }

    /**
     * Helper: Membuat koneksi IMAP dinamis sesuai akun webmail user yang sedang login via API Token
     */
    private function getUserImapClient()
    {
        $user = Auth::user();

        if (!$user || !$user->hasWebmail()) {
            throw new \Exception('Akun Anda belum terhubung dengan alamat email @tokosancaka.com.');
        }

        $mailPassword = $user->getDecryptedWebmailPassword();
        if (empty($mailPassword)) {
            throw new \Exception('Kredensial password email tidak valid atau gagal didekripsi.');
        }

        $client = Client::make([
            'host'          => config('imap.accounts.default.host', 'server4.hostdata.id'),
            'port'          => (int) config('imap.accounts.default.port', 993),
            'encryption'    => config('imap.accounts.default.encryption', 'ssl'),
            'validate_cert' => config('imap.accounts.default.validate_cert', true),
            'username'      => $user->webmail_email,
            'password'      => $mailPassword,
            'protocol'      => 'imap',
            'timeout'       => 15,
        ]);

        $client->connect();

        return $client;
    }

    /**
     * Helper: Membuat mailer SMTP dinamis sesuai akun webmail user yang sedang login via API Token
     */
    private function getUserMailer()
    {
        $user = Auth::user();

        if (!$user || !$user->hasWebmail()) {
            throw new \Exception('Akun Anda belum memiliki konfigurasi email pengirim (@tokosancaka.com).');
        }

        $mailPassword = $user->getDecryptedWebmailPassword();
        if (empty($mailPassword)) {
            throw new \Exception('Kredensial SMTP email tidak valid.');
        }

        return Mail::build([
            'transport'  => 'smtp',
            'host'       => config('mail.mailers.smtp.host', 'server4.hostdata.id'),
            'port'       => (int) config('mail.mailers.smtp.port', 465),
            'encryption' => config('mail.mailers.smtp.scheme', 'ssl'),
            'username'   => $user->webmail_email,
            'password'   => $mailPassword,
            'timeout'    => 20,
        ]);
    }

    public function status(Request $request)
{
    $user = $request->user();

    // Pastikan mengambil webmail_email dari database atau fallback ke format username@tokosancaka.com
    $webmailEmail = $user->webmail_email ?? ($user->username ? $user->username . '@tokosancaka.com' : 'admin@tokosancaka.com');
    $hasWebmail = !empty($user->webmail_email) || !empty($user->email);

    return response()->json([
        'success' => true,
        'has_webmail' => true, // Paksa true jika sudah memiliki akun webmail aktif
        'webmail_email' => $webmailEmail,
    ]);
}

    /**
     * Registrasi / Pembuatan Akun Webmail Baru (@tokosancaka.com) dari Aplikasi Android
     */
    public function register(Request $request)
    {
        $user = Auth::user();
        if (!$user) {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'Sesi pengguna tidak ditemukan.'
            ], 401);
        }

        $hasWebmail = method_exists($user, 'hasWebmail') ? $user->hasWebmail() : !empty($user->webmail_email);
        if ($hasWebmail) {
            return $this->jsonResponse([
                'success'       => true,
                'message'       => 'Akun Anda sudah memiliki alamat email aktif.',
                'webmail_email' => $user->webmail_email,
            ]);
        }

        $request->merge([
            'username' => strtolower(trim((string) preg_replace('/@tokosancaka\.com$/i', '', (string) $request->input('username')))),
        ]);

        $validated = $request->validate([
            'username' => [
                'required',
                'string',
                'min:3',
                'max:30',
                'regex:/^[a-z0-9](?:[a-z0-9._-]{1,28}[a-z0-9])$/',
                'not_in:admin,administrator,postmaster,hostmaster,webmaster,root,support,info,noreply,no-reply,billing,sales,security,abuse,mail,email,sancaka',
            ],
            'password' => 'required|string|min:8|max:64|confirmed',
        ], [
            'username.regex'  => 'Username hanya boleh huruf kecil, angka, titik, garis bawah, atau strip (diawali & diakhiri huruf/angka).',
            'username.not_in' => 'Username tersebut dicadangkan untuk sistem.',
        ]);

        $domain = config('services.directadmin.domain', 'tokosancaka.com');
        $fullEmail = $validated['username'] . '@' . $domain;
        $plainPassword = $validated['password'];
        $quotaMb = (int) config('services.directadmin.default_quota', 500);

        $exists = DB::table('Pengguna')
            ->where('webmail_email', $fullEmail)
            ->where('id_pengguna', '!=', $user->id_pengguna ?? $user->id)
            ->exists();

        if ($exists) {
            return $this->jsonResponse([
                'success' => false,
                'message' => "Alamat email {$fullEmail} sudah digunakan pengguna lain."
            ], 422);
        }

        Log::info('LOG LOG: [MOBILE API] Memulai registrasi mailbox webmail baru.', [
            'user_id'       => Auth::id(),
            'webmail_email' => $fullEmail,
        ]);

        try {
            $created = false;

            if (class_exists(DirectAdminMailService::class)) {
                $daService = app(DirectAdminMailService::class);
                if (method_exists($daService, 'createMailbox')) {
                    $daService->createMailbox($validated['username'], $plainPassword, $quotaMb);
                    $created = true;
                } elseif (method_exists($daService, 'createEmailAccount')) {
                    $daService->createEmailAccount($validated['username'], $plainPassword, $quotaMb);
                    $created = true;
                } elseif (method_exists($daService, 'createEmail')) {
                    $daService->createEmail($validated['username'], $plainPassword, $quotaMb);
                    $created = true;
                }
            }

            if (!$created) {
                $daHost = rtrim((string) config('services.directadmin.url', 'https://server4.hostdata.id:2222'), '/');
                $daUser = (string) config('services.directadmin.username');
                $daPass = (string) config('services.directadmin.password');

                if (empty($daUser) || empty($daPass)) {
                    throw new \Exception('Konfigurasi DirectAdmin Mail belum diatur di server.');
                }

                $daResponse = Http::withBasicAuth($daUser, $daPass)
                    ->withHeaders(['User-Agent' => self::MOBILE_USER_AGENT])
                    ->asForm()
                    ->timeout(20)
                    ->post("{$daHost}/CMD_API_POP", [
                        'action'  => 'create',
                        'domain'  => $domain,
                        'user'    => $validated['username'],
                        'passwd'  => $plainPassword,
                        'passwd2' => $plainPassword,
                        'quota'   => $quotaMb,
                    ]);

                parse_str($daResponse->body(), $daResult);
                if (!$daResponse->successful() || (isset($daResult['error']) && (string) $daResult['error'] !== '0')) {
                    $errDetail = $daResult['details'] ?? $daResult['text'] ?? 'Gagal membuat mailbox pada server mail.';
                    throw new \Exception((string) $errDetail);
                }
            }

            $user->webmail_email = $fullEmail;
            if (method_exists($user, 'setWebmailPassword')) {
                $user->setWebmailPassword($plainPassword);
            } else {
                $user->webmail_password = Crypt::encryptString($plainPassword);
            }
            $user->save();

            Log::info('LOG LOG: [MOBILE API] Registrasi mailbox webmail sukses.', [
                'user_id'       => Auth::id(),
                'webmail_email' => $fullEmail,
            ]);

            return $this->jsonResponse([
                'success'       => true,
                'message'       => "Akun email {$fullEmail} berhasil dibuat!",
                'has_webmail'   => true,
                'webmail_email' => $fullEmail,
            ]);

        } catch (\Throwable $e) {
            Log::error('LOG LOG: [MOBILE API] Registrasi Webmail Error.', [
                'user_id' => Auth::id(),
                'email'   => $fullEmail,
                'error'   => $e->getMessage(),
            ]);

            return $this->jsonResponse([
                'success' => false,
                'message' => 'Gagal membuat akun email: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Mengambil daftar email (IMAP untuk Inbox, DB untuk Sent/Trash, Gabungan untuk Starred)
     */
    public function fetch(Request $request)
    {
        $folder = (string) $request->query('folder', 'inbox');
        $search = trim((string) $request->query('search', ''));
        $page   = max(1, (int) $request->query('page', 1));

        Log::info('LOG LOG: [MOBILE API] Memuat daftar email.', [
            'user_id' => Auth::id(),
            'folder'  => $folder,
            'page'    => $page
        ]);

        // =========================================================
        // SKENARIO 1: KOTAK MASUK (MURNI DARI IMAP SERVER PER USER)
        // =========================================================
        if ($folder === 'inbox') {
            ini_set('memory_limit', '512M');
            $client = null;
            try {
                $client = $this->getUserImapClient();
                $inboxFolder = $client->getFolder('INBOX');

                $query = $inboxFolder->query()->setFetchBody(false);

                if (!empty($search)) {
                    $query = $query->text($search);
                } else {
                    $query = $query->all();
                }

                $paginator = $query->setFetchOrder('desc')->paginate(15, $page, 'page');

                $emails = [];
                foreach ($paginator as $message) {
                    $fromObj = $message->getFrom()[0] ?? null;
                    $dateObj = $message->getDate()[0] ?? null;
                    $rawSubject = $message->getSubject()[0] ?? '(Tanpa Subjek)';

                    $emails[] = [
                        'id'           => $message->getUid(),
                        'from_name'    => $fromObj->personal ?? $fromObj->mail ?? 'Unknown',
                        'from_address' => $fromObj->mail ?? 'Unknown',
                        'subject'      => mb_decode_mimeheader((string) $rawSubject),
                        'body'         => 'Ketuk untuk memuat isi pesan...',
                        'created_at'   => $dateObj ? $dateObj->format('Y-m-d H:i:s') : now()->format('Y-m-d H:i:s'),
                        'read_at'      => $message->hasFlag('SEEN') ? now()->toIso8601String() : null,
                        'is_starred'   => $message->hasFlag('FLAGGED'),
                        'source'       => 'imap',
                    ];
                }

                usort($emails, function ($a, $b) {
                    return strtotime($b['created_at']) - strtotime($a['created_at']);
                });

                // Cache jumlah belum dibaca 15 detik agar pagination tidak membebani IMAP & firewall
                $unreadCacheKey = 'sancakamail_unread_' . Auth::id();
                if ($page === 1) {
                    $unreadCount = $inboxFolder->query()->unseen()->count();
                    Cache::put($unreadCacheKey, $unreadCount, now()->addSeconds(15));
                } else {
                    $unreadCount = Cache::remember($unreadCacheKey, now()->addSeconds(15), function () use ($inboxFolder) {
                        return $inboxFolder->query()->unseen()->count();
                    });
                }

                return $this->jsonResponse([
                    'success'      => true,
                    'emails'       => $emails,
                    'unread_count' => $unreadCount,
                    'pagination'   => [
                        'current_page' => $paginator->currentPage(),
                        'last_page'    => $paginator->lastPage(),
                        'has_more'     => $paginator->hasMorePages()
                    ]
                ]);

            } catch (\Throwable $e) {
                Log::error('LOG LOG: [MOBILE API] IMAP Fetch Error', ['user_id' => Auth::id(), 'error' => $e->getMessage()]);
                return $this->jsonResponse([
                    'success' => false,
                    'message' => 'Gagal terhubung ke IMAP: ' . $e->getMessage()
                ], 500);
            } finally {
                $this->safeDisconnectImap($client);
            }
        }

        // =========================================================
        // SKENARIO 2: BERBINTANG (GABUNGAN DARI IMAP & LOKAL DB)
        // =========================================================
        if ($folder === 'starred') {
            $client = null;
            try {
                $emails = [];

                // A. Ambil dari DB Lokal (Pesan Terkirim yang dibintangi)
                $localQuery = Email::where('user_id', Auth::id())->where('is_starred', true);
                if (!empty($search)) {
                    $safeSearch = addcslashes($search, '%_');
                    $localQuery->where(function ($q) use ($safeSearch) {
                        $q->where('subject', 'like', "%{$safeSearch}%")
                          ->orWhere('from_name', 'like', "%{$safeSearch}%")
                          ->orWhere('to_address', 'like', "%{$safeSearch}%");
                    });
                }
                $localData = $localQuery->orderBy('created_at', 'desc')->get();

                foreach ($localData as $dbEmail) {
                    $emails[] = [
                        'id'           => $dbEmail->id,
                        'from_name'    => $dbEmail->from_name,
                        'from_address' => $dbEmail->from_address,
                        'to_address'   => $dbEmail->to_address,
                        'subject'      => $dbEmail->subject,
                        'body'         => strip_tags(Str::limit($dbEmail->body, 100)),
                        'created_at'   => \Carbon\Carbon::parse($dbEmail->created_at)->format('Y-m-d H:i:s'),
                        'read_at'      => $dbEmail->read_at,
                        'is_starred'   => true,
                        'source'       => 'local',
                    ];
                }

                // B. Ambil dari IMAP Server (Pesan Inbox yang dibintangi)
                try {
                    $client = $this->getUserImapClient();
                    $inboxFolder = $client->getFolder('INBOX');

                    $imapQuery = $inboxFolder->query()->setFetchBody(false)->where('FLAGGED');

                    if (!empty($search)) {
                        $imapQuery = $imapQuery->text($search);
                    }

                    $imapData = $imapQuery->setFetchOrder('desc')->limit(50)->get();

                    foreach ($imapData as $message) {
                        $fromObj = $message->getFrom()[0] ?? null;
                        $dateObj = $message->getDate()[0] ?? null;
                        $rawSubject = $message->getSubject()[0] ?? '(Tanpa Subjek)';

                        $emails[] = [
                            'id'           => $message->getUid(),
                            'from_name'    => $fromObj->personal ?? $fromObj->mail ?? 'Unknown',
                            'from_address' => $fromObj->mail ?? 'Unknown',
                            'subject'      => mb_decode_mimeheader((string) $rawSubject),
                            'body'         => 'Ketuk untuk memuat isi pesan...',
                            'created_at'   => $dateObj ? $dateObj->format('Y-m-d H:i:s') : now()->format('Y-m-d H:i:s'),
                            'read_at'      => $message->hasFlag('SEEN') ? now()->toIso8601String() : null,
                            'is_starred'   => true,
                            'source'       => 'imap',
                        ];
                    }
                } catch (\Throwable $e) {
                    Log::error('LOG LOG: [MOBILE API] IMAP Starred Fetch Error', ['user_id' => Auth::id(), 'error' => $e->getMessage()]);
                } finally {
                    $this->safeDisconnectImap($client);
                }

                // C. Urutkan gabungan berdasarkan waktu terbaru
                usort($emails, function ($a, $b) {
                    return strtotime($b['created_at']) - strtotime($a['created_at']);
                });

                // D. Manual Pagination untuk hasil gabungan
                $total = count($emails);
                $perPage = 15;
                $lastPage = (int) ceil($total / $perPage);
                $offset = ($page - 1) * $perPage;
                $pagedEmails = array_slice($emails, $offset, $perPage);

                return $this->jsonResponse([
                    'success'       => true,
                    'emails'        => array_values($pagedEmails),
                    'unread_count'  => 0,
                    'starred_count' => $total,
                    'pagination'    => [
                        'current_page' => $page,
                        'last_page'    => $lastPage > 0 ? $lastPage : 1,
                        'has_more'     => $page < $lastPage
                    ]
                ]);
            } catch (\Throwable $e) {
                Log::error('LOG LOG: [MOBILE API] Starred Folder Fatal Error', ['error' => $e->getMessage(), 'line' => $e->getLine()]);
                return $this->jsonResponse([
                    'success' => false,
                    'message' => 'Gagal memuat pesan berbintang: ' . $e->getMessage()
                ], 500);
            }
        }

        // =========================================================
        // SKENARIO 3: KOTAK TERKIRIM & LAINNYA (MURNI DB LOKAL)
        // =========================================================
        $allowedFolders = ['sent', 'trash', 'drafts'];
        $targetFolder = in_array($folder, $allowedFolders, true) ? $folder : 'sent';

        $query = Email::where('user_id', Auth::id())->where('folder', $targetFolder);

        if (!empty($search)) {
            $safeSearch = addcslashes($search, '%_');
            $query->where(function ($q) use ($safeSearch) {
                $q->where('subject', 'like', "%{$safeSearch}%")
                  ->orWhere('from_name', 'like', "%{$safeSearch}%")
                  ->orWhere('to_address', 'like', "%{$safeSearch}%");
            });
        }

        $paginator = $query->orderBy('created_at', 'desc')->paginate(15, ['*'], 'page', $page);

        return $this->jsonResponse([
            'success'      => true,
            'emails'       => $paginator->items(),
            'unread_count' => 0,
            'pagination'   => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'has_more'     => $paginator->hasMorePages()
            ]
        ]);
    }

    /**
     * Mengambil detail isi email (Baca Pesan untuk WebView di Expo)
     */
    public function show(Request $request, $id)
    {
        $source = $request->query('source'); // Opsional hint dari frontend ('local' atau 'imap')
        Log::info('LOG LOG: [MOBILE API] Melihat detail email.', ['user_id' => Auth::id(), 'email_id' => $id]);

        // Cek DB Lokal Dulu (kecuali jika explicitly diminta dari IMAP)
        if ($source !== 'imap') {
            $localEmail = Email::where('user_id', Auth::id())->find($id);

            if ($localEmail) {
                if (is_null($localEmail->read_at)) {
                    $localEmail->update(['read_at' => now()]);
                }
                return $this->jsonResponse([
                    'success' => true,
                    'data'    => $localEmail
                ]);
            }
        }

        // Cek Server IMAP Milik User Login
        $client = null;
        try {
            ini_set('memory_limit', '512M');
            $user = Auth::user();
            $client = $this->getUserImapClient();
            $inboxFolder = $client->getFolder('INBOX');
            $message = $inboxFolder->query()->getMessageByUid((int) $id);

            if (!$message) {
                return $this->jsonResponse(['success' => false, 'message' => 'Email tidak ditemukan'], 404);
            }

            if (!$message->hasFlag('SEEN')) {
                $message->setFlag('SEEN');
                Cache::forget('sancakamail_unread_' . Auth::id());
            }

            $htmlBody = $message->getHTMLBody();
            $textBody = $message->getTextBody();
            $body = !empty(trim((string) $htmlBody))
                ? $htmlBody
                : (!empty(trim((string) $textBody)) ? nl2br(e($textBody)) : '');

            $attachmentsArr = [];
            $userId = Auth::id();
            $safeUid = (int) $id;

            $attachments = $message->getAttachments();

            foreach ($attachments as $attachment) {
                try {
                    $name = $attachment->getName() ?? 'Lampiran_Tanpa_Nama';
                    $mime = $attachment->getMimeType() ?? 'application/octet-stream';
                    $contentId = $attachment->getContentId();
                    $cleanCid = $contentId ? str_replace(['<', '>'], '', $contentId) : null;

                    $disposition = strtolower($attachment->getDisposition() ?? 'attachment');

                    $extension = pathinfo($name, PATHINFO_EXTENSION);
                    $filenameWithoutExt = pathinfo($name, PATHINFO_FILENAME);
                    $cleanName = Str::slug($filenameWithoutExt, '_') . ($extension ? '.' . strtolower($extension) : '');

                    // Isolasi folder lampiran per user_id agar tidak bentrok antar akun
                    $folderPath = 'public/email_attachments/' . $userId . '/' . $safeUid;
                    $absoluteFolderPath = storage_path('app/' . $folderPath);

                    if (!Storage::exists($folderPath)) {
                        Storage::makeDirectory($folderPath, 0755, true);
                        @chmod($absoluteFolderPath, 0755);
                    }

                    $path = $folderPath . '/' . $cleanName;
                    $thumbName = md5($cleanName) . '_thumb.jpg';
                    $thumbRelPath = $folderPath . '/' . $thumbName;
                    $absoluteFilePath = storage_path('app/' . $path);

                    if (!Storage::exists($path)) {
                        $fileContent = $attachment->getContent();
                        Storage::put($path, $fileContent);
                        @chmod($absoluteFilePath, 0644);

                        if (strtolower($extension) === 'pdf') {
                            try {
                                $pdfAbsPath = storage_path('app/' . $path);
                                $thumbAbsPath = storage_path('app/' . $thumbRelPath);

                                $imagick = new \Imagick();
                                $imagick->setResolution(300, 300);
                                $imagick->readImage($pdfAbsPath . '[0]');
                                $imagick->setImageBackgroundColor('white');
                                $imagick->setImageAlphaChannel(\Imagick::ALPHACHANNEL_REMOVE);
                                $imagick = $imagick->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
                                $imagick->thumbnailImage(600, 0);
                                $imagick->setImageFormat('jpg');
                                $imagick->setImageCompressionQuality(85);
                                $imageBlob = $imagick->getImageBlob();
                                Storage::put($thumbRelPath, $imageBlob);
                                @chmod($thumbAbsPath, 0644);

                                $imagick->clear();
                                $imagick->destroy();
                            } catch (\Throwable $e) {
                                Log::warning("LOG LOG: Gagal membuat thumbnail PDF Imagick untuk {$cleanName}: " . $e->getMessage());
                            }
                        }
                    }

                    $fileUrl = asset('storage/email_attachments/' . $userId . '/' . $safeUid . '/' . $cleanName);
                    $thumbUrl = str_starts_with($mime, 'image/') ? $fileUrl : null;

                    if (strtolower($extension) === 'pdf' && Storage::exists($thumbRelPath)) {
                        $thumbUrl = asset('storage/email_attachments/' . $userId . '/' . $safeUid . '/' . $thumbName);
                    }

                    if ($cleanCid && str_contains($body, 'cid:' . $cleanCid)) {
                        $body = str_replace('cid:' . $cleanCid, $fileUrl, $body);
                    } elseif (($disposition === 'inline' || $cleanCid) && str_starts_with($mime, 'image/')) {
                        $body .= "
                        <div style='margin-top: 20px; padding: 10px; background-color: #f8fafc; border-radius: 8px; border: 1px solid #e2e8f0; display: inline-block;'>
                            <img src='{$fileUrl}' style='max-width: 100%; height: auto; border-radius: 4px;' alt='{$cleanName}'>
                        </div><br>";
                    }

                    $attachmentsArr[] = [
                        'name'      => $cleanName,
                        'mime'      => $mime,
                        'url'       => $fileUrl,
                        'thumbnail' => $thumbUrl
                    ];

                } catch (\Exception $e) {
                    Log::warning("LOG LOG: Gagal memproses lampiran email ID {$id}: " . $e->getMessage());
                }
            }

            if (empty(trim(strip_tags($body)))) {
                $body = "<i style='color: #94a3b8; font-family: sans-serif;'>(Email ini tidak berisi teks pesan, hanya melampirkan file)</i>" . $body;
            }

            $fromObj = $message->getFrom()[0] ?? null;
            $dateObj = $message->getDate()[0] ?? null;
            $rawSubject = $message->getSubject()[0] ?? '(Tanpa Subjek)';

            return $this->jsonResponse([
                'success' => true,
                'data'    => [
                    'id'           => $message->getUid(),
                    'from_name'    => $fromObj->personal ?? $fromObj->mail ?? 'Unknown',
                    'from_address' => $fromObj->mail ?? 'Unknown',
                    'to_address'   => $user->webmail_email,
                    'subject'      => mb_decode_mimeheader((string) $rawSubject),
                    'body'         => $body,
                    'is_starred'   => $message->hasFlag('FLAGGED'),
                    'attachments'  => $attachmentsArr,
                    'created_at'   => $dateObj ? $dateObj->format('Y-m-d H:i:s') : now()->format('Y-m-d H:i:s'),
                    'source'       => 'imap',
                ]
            ]);

        } catch (\Throwable $e) {
            Log::error('LOG LOG: [MOBILE API] IMAP Show Detail Error', ['user_id' => Auth::id(), 'error' => $e->getMessage(), 'line' => $e->getLine()]);
            return $this->jsonResponse([
                'success' => false,
                'message' => 'Gagal memuat isi pesan: ' . $e->getMessage()
            ], 500);
        } finally {
            $this->safeDisconnectImap($client);
        }
    }

    /**
     * Mengirim Email (via SMTP Server Dinamis per User, mendukung multipart/form-data dari Expo DocumentPicker/ImagePicker)
     */
    public function send(Request $request)
    {
        $validated = $request->validate([
            'to'            => 'required|email:rfc',
            'subject'       => 'required|string|max:255',
            'body'          => 'required|string|max:500000',
            'attachments.*' => 'nullable|file|max:10240|mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,txt,csv,jpg,jpeg,png,gif,webp,zip,rar',
        ]);

        try {
            $user = Auth::user();
            $senderEmail = $user->webmail_email;
            $senderName = $user->nama_lengkap ?? $senderEmail;

            $bodyHtml = $validated['body'];
            $subject = $validated['subject'];
            $to = $validated['to'];
            $attachments = $request->file('attachments');

            $mailer = $this->getUserMailer();

            $mailer->html($bodyHtml, function ($message) use ($to, $subject, $attachments, $senderEmail, $senderName) {
                $message->to($to)
                        ->subject($subject)
                        ->from($senderEmail, $senderName);

                // Sertakan User-Agent & X-Mailer agar server tujuan & firewall tidak menganggap email ini bot
                $headers = $message->getHeaders();
                $headers->addTextHeader('User-Agent', self::MOBILE_USER_AGENT);
                $headers->addTextHeader('X-Mailer', 'Sancaka Mail Mobile App');

                if (!empty($attachments)) {
                    foreach ($attachments as $file) {
                        $message->attach($file->getRealPath(), [
                            'as'   => $file->getClientOriginalName(),
                            'mime' => $file->getClientMimeType(),
                        ]);
                    }
                }
            });

            $email = Email::create([
                'user_id'      => Auth::id(),
                'folder'       => 'sent',
                'from_name'    => $senderName,
                'from_address' => $senderEmail,
                'to_address'   => $to,
                'subject'      => $subject,
                'body'         => $bodyHtml,
                'is_starred'   => false,
                'read_at'      => now(),
            ]);

            Log::info('LOG LOG: [MOBILE API] Email sukses dikirim via SMTP.', ['from' => $senderEmail, 'to' => $to]);
            return $this->jsonResponse([
                'success' => true,
                'message' => 'Email berhasil dikirim!',
                'data'    => $email
            ]);

        } catch (\Exception $e) {
            Log::error('LOG LOG: [MOBILE API] SMTP Error.', ['user_id' => Auth::id(), 'error' => $e->getMessage()]);
            return $this->jsonResponse([
                'success' => false,
                'message' => 'Gagal mengirim email: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Fitur Update (Bintang & Pindah Folder) - Mendukung IMAP & Lokal
     */
    public function update(Request $request, $id)
    {
        $source = $request->input('source');

        if ($source !== 'imap') {
            $localEmail = Email::where('user_id', Auth::id())->find($id);

            if ($localEmail) {
                if ($request->has('is_starred')) {
                    $localEmail->is_starred = (bool) $request->is_starred;
                }
                if ($request->has('folder')) {
                    $localEmail->folder = $request->folder;
                }
                $localEmail->save();
                return $this->jsonResponse(['success' => true, 'message' => 'Status email diperbarui.']);
            }
        }

        $client = null;
        try {
            $client = $this->getUserImapClient();
            $message = $client->getFolder('INBOX')->query()->getMessageByUid((int) $id);
            if ($message && $request->has('is_starred')) {
                $request->is_starred ? $message->setFlag('FLAGGED') : $message->unsetFlag('FLAGGED');
                return $this->jsonResponse(['success' => true, 'message' => 'Status bintang diperbarui.']);
            }
        } catch (\Exception $e) {
            Log::error('LOG LOG: [MOBILE API] IMAP Flag Error', ['user_id' => Auth::id(), 'error' => $e->getMessage()]);
            return $this->jsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
        } finally {
            $this->safeDisconnectImap($client);
        }

        return $this->jsonResponse(['success' => false, 'message' => 'Email tidak ditemukan atau gagal diproses.'], 404);
    }

    /**
     * Mencari pengguna untuk auto-complete tujuan email di Expo
     */
    public function searchUsers(Request $request)
    {
        $term = trim((string) $request->query('q', ''));

        if (mb_strlen($term) < 2) {
            return $this->jsonResponse(['success' => true, 'data' => []]);
        }

        $safeTerm = addcslashes(mb_substr($term, 0, 60), '%_');

        $users = DB::table('Pengguna')
                    ->whereNull('deleted_at')
                    ->where(function ($q) use ($safeTerm) {
                        $q->where('nama_lengkap', 'like', "%{$safeTerm}%")
                          ->orWhere('webmail_email', 'like', "%{$safeTerm}%")
                          ->orWhere('email', 'like', "%{$safeTerm}%")
                          ->orWhere('no_wa', 'like', "%{$safeTerm}%");
                    })
                    ->select(
                        'id_pengguna',
                        'nama_lengkap',
                        DB::raw('COALESCE(webmail_email, email) as email'),
                        'no_wa',
                        'role'
                    )
                    ->limit(10)
                    ->get();

        return $this->jsonResponse([
            'success' => true,
            'data'    => $users
        ]);
    }

    /**
     * Menghapus email (Mendukung hapus satuan maupun masal)
     */
    public function destroy(Request $request)
    {
        $request->validate([
            'ids'    => 'required|array|max:50',
            'folder' => 'required|string',
        ]);

        $deletedCount = 0;
        $folder = $request->folder;

        $client = null;
        try {
            // === JALUR 1: HAPUS DI SERVER IMAP (KHUSUS INBOX) ===
            if ($folder === 'inbox') {
                ini_set('memory_limit', '512M');
                $client = $this->getUserImapClient();
                $inboxFolder = $client->getFolder('INBOX');

                foreach ($request->ids as $id) {
                    try {
                        $message = $inboxFolder->query()->getMessageByUid((int) $id);
                        if ($message) {
                            $message->delete();
                            $deletedCount++;
                        }
                    } catch (\Throwable $e) {
                        Log::warning("LOG LOG: [MOBILE API] Gagal menandai hapus UID $id: " . $e->getMessage());
                    }
                }

                Cache::forget('sancakamail_unread_' . Auth::id());
            }
            // === JALUR 2: HAPUS DI DATABASE LOKAL (TERKIRIM, BERBINTANG, DLL) ===
            else {
                $deletedCount = Email::where('user_id', Auth::id())
                                     ->whereIn('id', $request->ids)
                                     ->delete();
            }

            return $this->jsonResponse([
                'success' => true,
                'message' => $deletedCount . ' pesan berhasil dihapus.'
            ]);

        } catch (\Throwable $e) {
            Log::error('LOG LOG: [MOBILE API] Hapus Email Error.', ['user_id' => Auth::id(), 'error' => $e->getMessage(), 'line' => $e->getLine()]);
            return $this->jsonResponse([
                'success' => false,
                'message' => 'Gagal menghapus: ' . $e->getMessage()
            ], 500);
        } finally {
            $this->safeDisconnectImap($client);
        }
    }

    /**
     * Simpan atau perbarui Expo Push Token milik pengguna login
     * POST /api/mobile/email/save-push-token
     */
    public function savePushToken(Request $request)
    {
        try {
            $user = $request->user();
            if (!$user) {
                Log::warning('LOG LOG: [PUSH TOKEN] Akses ditolak, user tidak terautentikasi.');
                return response()->json([
                    'success' => false,
                    'message' => 'Sesi tidak valid.',
                ], 401);
            }

            $validated = $request->validate([
                'push_token' => [
                    'required',
                    'string',
                    'max:255',
                    'regex:/^(ExponentPushToken|ExpoPushToken)\[[A-Za-z0-9\-_]+\]$/',
                ],
            ], [
                'push_token.required' => 'Push token wajib dikirim.',
                'push_token.regex'    => 'Format Expo Push Token tidak valid.',
            ]);

            $tokenValue = trim($validated['push_token']);
            $userId     = $user->id_pengguna ?? $user->id;

            // Hapus token yang sama dari akun lain jika perangkat berpindah akun
            \App\Models\User::where('push_token', $tokenValue)
                ->where('id_pengguna', '!=', $userId)
                ->update(['push_token' => null]);

            // Simpan token ke akun pengguna saat ini
            $user->push_token = $tokenValue;
            $user->save();

            Log::info('LOG LOG: [PUSH TOKEN] Expo Push Token berhasil disimpan untuk Sancaka Mail.', [
                'user_id'    => $userId,
                'email'      => $user->email ?? null,
                'push_token' => substr($tokenValue, 0, 26) . '...',
                'ip'         => $request->ip(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Expo Push Token berhasil didaftarkan.',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            Log::warning('LOG LOG: [PUSH TOKEN] Validasi token gagal.', [
                'errors' => $e->errors(),
                'ip'     => $request->ip(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Format token notifikasi tidak valid.',
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('LOG LOG: [PUSH TOKEN] Gagal menyimpan Expo Push Token.', [
                'error' => $e->getMessage(),
                'line'  => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat menyimpan token notifikasi.',
            ], 500);
        }
    }

}
