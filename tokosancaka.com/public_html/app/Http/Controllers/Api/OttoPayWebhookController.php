<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OttoPayWebhookController extends Controller
{
    /**
     * Handle Server-to-Server Transaction Callback (Webhook) OttoPay v3.0.5
     * Endpoint: POST /api/webhook/ottopay
     */
    public function handleCallback(Request $request)
    {
        $payload = $request->all();

        // 1. Log seluruh header & body untuk keperluan audit UAT
        Log::info('OttoPay v3.0.5 Webhook Received:', [
            'headers' => [
                'Timestamp'     => $request->header('Timestamp'),
                'Authorization' => $request->header('Authorization'),
                'Signature'     => $request->header('Signature'),
            ],
            'payload' => $payload,
        ]);

        // 2. Validasi Header Authorization (Basic base64(MID))
        $merchantId = config('services.ottopay.merchant_id');
        $apiKey     = config('services.ottopay.api_key');

        if ($merchantId) {
            $expectedAuth = 'Basic ' . base64_encode($merchantId);
            $incomingAuth = $request->header('Authorization');

            if ($incomingAuth && !hash_equals($expectedAuth, $incomingAuth)) {
                Log::warning('OttoPay Webhook: Invalid Authorization Header', [
                    'expected' => $expectedAuth,
                    'received' => $incomingAuth,
                ]);
                return response()->json([
                    'responseCode' => '25',
                    'responseDesc' => 'Request MerchantId and Authentication Invalid',
                ], 401);
            }
        }

        // 3. Validasi Signature HMAC-SHA512 sesuai spesifikasi OttoPay v3.0.5 (Halaman 6 & 19)
        $timestamp = $request->header('Timestamp');
        $signature = $request->header('Signature');

        if ($apiKey && $timestamp && $signature) {
            $expectedSignature = $this->generateOttoSignature($payload, (string) $timestamp, $apiKey);

            if (!hash_equals($expectedSignature, strtolower($signature))) {
                Log::warning('OttoPay Webhook: Invalid Signature', [
                    'expected' => $expectedSignature,
                    'received' => $signature,
                ]);
                return response()->json([
                    'responseCode' => '27',
                    'responseDesc' => 'Invalid Signature',
                ], 401);
            }
        }

        // 4. Ambil data wajib dari body callback (Section 1.3 Transaction Callback)
        $trxRef              = $payload['trxRef'] ?? null; // OrderId merchant
        $responseCode        = (string) ($payload['responseCode'] ?? '');
        $responseDescription = $payload['responseDescription'] ?? '';
        $amount              = $payload['amount'] ?? 0;
        $ottoRefNo           = $payload['ottoRefNo'] ?? null;
        $issuer              = $payload['issuer'] ?? null;
        $issuerRefNo         = $payload['issuerRefNo'] ?? null;
        $paymentMethod       = $payload['paymentMethod'] ?? null;
        $bankName            = $payload['bankName'] ?? null;
        $transactionType     = $payload['transactionType'] ?? null; // 1=Debit/Credit, 2=QRIS, 3=EMoney, 4=VA
        $userId              = $payload['userId'] ?? null;

        if (!$trxRef || $responseCode === '') {
            Log::warning('OttoPay Webhook: Missing trxRef or responseCode', $payload);
            return response()->json([
                'responseCode' => '23',
                'responseDesc' => 'Request body data invalid',
            ], 400);
        }

        try {
            DB::beginTransaction();

            // TODO: Sesuaikan query pencarian transaksi di database Toko Sancaka / Sancaka Express
            // $transaction = \App\Models\Transaction::where('order_id', $trxRef)->lockForUpdate()->first();
            // if (!$transaction) {
            //     DB::rollBack();
            //     return response()->json([
            //         'responseCode' => '04',
            //         'responseDesc' => 'Transaction Ref ID is invalid',
            //     ], 404);
            // }

            // Mapping Response Code sesuai Appendix C (Halaman 17-18)
            switch ($responseCode) {
                case '00':
                    // SUCCESS (Status Code: S)
                    // Idempotency check: pastikan tidak memproses transaksi yang sudah lunas
                    // if ($transaction->status !== 'PAID') {
                    //     $transaction->update([
                    //         'status'          => 'PAID',
                    //         'otto_ref_no'     => $ottoRefNo,
                    //         'issuer_ref_no'   => $issuerRefNo,
                    //         'payment_method'  => $paymentMethod ?? $issuer,
                    //         'paid_at'         => now(),
                    //     ]);
                    // }
                    Log::info("OttoPay Callback SUCCESS | trxRef: {$trxRef} | ottoRefNo: {$ottoRefNo} | amount: {$amount}");
                    break;

                case '41':
                    // TRANSACTION EXPIRED (Status Code: EX)
                    // Dikirim OttoPay ~4 menit setelah order expired
                    Log::info("OttoPay Callback EXPIRED | trxRef: {$trxRef}");
                    break;

                case '11':
                    // TRANSACTION FAILED (Status Code: FL)
                    Log::info("OttoPay Callback FAILED | trxRef: {$trxRef} | desc: {$responseDescription}");
                    break;

                case '12':
                    // TRANSACTION REFUNDED (Status Code: R)
                    Log::info("OttoPay Callback REFUNDED | trxRef: {$trxRef}");
                    break;

                case '36':
                    // REFUND FAILED (Status Code: RFD)
                    Log::info("OttoPay Callback REFUND FAILED | trxRef: {$trxRef}");
                    break;

                default:
                    Log::warning("OttoPay Callback Unhandled RC ({$responseCode}) | trxRef: {$trxRef}");
                    break;
            }

            DB::commit();

            // Wajib mengembalikan HTTP 200 dengan format responseCode "00" & responseDesc "Success"
            // Jika tidak 200, OttoPay akan retry setiap 1 menit hingga 30x (Halaman 14)
            return response()->json([
                'responseCode' => '00',
                'responseDesc' => 'Success',
            ], 200);

        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('OttoPay Webhook Exception: ' . $e->getMessage(), [
                'trxRef' => $trxRef,
                'trace'  => $e->getTraceAsString(),
            ]);

            return response()->json([
                'responseCode' => '99',
                'responseDesc' => 'General Error. Please contact OttoPay Admin.',
            ], 500);
        }
    }

    /**
     * Generate Signature sesuai Dokumentasi OttoPay v3.0.5 (Halaman 6 & Appendix E Halaman 19)
     * 1. Sort key A~Z, a~z secara rekursif
     * 2. Encode JSON lalu regex hanya izinkan [a-zA-Z0-9{}:.,]
     * 3. Lowercase
     * 4. Gabung: formattedBody + "&" + timestamp + "&" + apiKey
     * 5. HMAC-SHA512 dengan secret = apiKey
     */
    public function generateOttoSignature(array $data, string $timestamp, string $apiKey): string
    {
        $sortedData = $this->recursiveKeySort($data);
        $jsonString = json_encode($sortedData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        // Hanya izinkan karakter a-z, A-Z, 0-9, {, }, :, ., ,
        $cleaned = preg_replace('/[^a-zA-Z0-9{}:.,]/', '', $jsonString);
        $lowercased = strtolower($cleaned);

        $plainText = $lowercased . '&' . $timestamp . '&' . $apiKey;

        return hash_hmac('sha512', $plainText, $apiKey);
    }

    /**
     * Mengurutkan key array/JSON secara rekursif (A~Z, a~z)
     */
    private function recursiveKeySort(array $array): array
    {
        ksort($array, SORT_STRING);
        foreach ($array as $key => $value) {
            if (is_array($value)) {
                $array[$key] = $this->recursiveKeySort($value);
            }
        }
        return $array;
    }
}