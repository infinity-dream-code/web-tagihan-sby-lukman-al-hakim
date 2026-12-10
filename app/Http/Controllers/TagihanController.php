<?php

namespace App\Http\Controllers;

use App\Services\MultiAccountService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TagihanController extends Controller
{
    private function wsUrl(?string $path = null): string
    {
        $url = rtrim(config('services.tagihan_ws.url'), '?&');

        if ($path) {
            $url .= (str_contains($url, '?') ? '&' : '?').'path='.$path;
        }

        return $url;
    }

    public static function normalizeVa(?string $va): string
    {
        $va = preg_replace('/\s+/', '', (string) $va);

        if (preg_match('/^(751011|96240|797783|757777|797766|751000)(\d+)$/', $va, $m)) {
            $va = $m[2];
        }

        $nocust = ltrim($va, '0');

        return $nocust !== '' ? $nocust : $va;
    }

    public static function formatNova(?string $nocust): string
    {
        $n = self::normalizeVa($nocust);

        if ($n === '' || $n === '-') {
            return '-';
        }

        // VA 16 digit: prefix 751011 (6) + NIS dipad kiri 0 sampai 10 digit
        // contoh NIS 12345 → 7510110000012345
        return '751011'.str_pad($n, 10, '0', STR_PAD_LEFT);
    }

    public function cek(Request $request)
    {
        $request->validate([
            'no_cust' => 'required|string',
            'academic_year' => 'required|string'
        ]);

        $response = Http::timeout(30)
            ->withoutVerifying()
            ->post($this->wsUrl('cek-tagihan'), [
                'va' => self::normalizeVa($request->no_cust),
                'tahun_akademik' => $request->academic_year
            ]);

        $result = $response->json();
        $result = $this->withNova($result, $request->no_cust);

        return view('index', compact('result'))
            ->with([
                'va' => $request->no_cust,
                'academic_year' => $request->academic_year
            ]);
    }

    public function cek2(Request $request)
    {
        $request->validate([
            'no_cust' => 'required|string',
            'academic_year' => 'nullable|string'
        ]);

        $academicYear = trim((string) $request->input('academic_year', 'all'));
        if ($academicYear === '') {
            $academicYear = 'all';
        }

        $payload = [
            'va' => self::normalizeVa($request->no_cust),
            'tahun_akademik' => $academicYear,
        ];

        $response = Http::timeout(30)
            ->withoutVerifying()
            ->acceptJson()
            ->asJson()
            ->post($this->wsUrl('cek-tagihan'), $payload);

        $body = $response->body();
        $json = $response->json();
        $sqlHint = $this->extractWsSqlError($body);

        if (!is_array($json)) {
            Log::error('WS cek-tagihan invalid response', [
                'url' => $this->wsUrl('cek-tagihan'),
                'va' => $payload['va'],
                'http_status' => $response->status(),
                'sql_error' => $sqlHint,
                'body' => substr($body, 0, 2000),
            ]);
        } elseif (empty($json['status'])) {
            Log::warning('WS cek-tagihan login gagal', [
                'url' => $this->wsUrl('cek-tagihan'),
                'va' => $payload['va'],
                'http_status' => $response->status(),
                'status' => $json['status'] ?? null,
                'message' => $json['message'] ?? null,
                'sql_error' => $sqlHint,
                'body' => substr($body, 0, 2000),
            ]);
        } else {
            Log::info('WS cek-tagihan response', [
                'va' => $payload['va'],
                'http_status' => $response->status(),
                'status' => $json['status'] ?? null,
                'message' => $json['message'] ?? null,
            ]);
        }

        $result = $this->withNova(is_array($json) ? $json : null, $request->no_cust);

        if (empty($result['status'])) {
            $error = $result['message'] ?? 'NIS tidak ditemukan';
            if ($sqlHint) {
                $error = 'Error database WS: '.$sqlHint;
            } elseif (!is_array($json) && $response->failed()) {
                $error = 'Gagal menghubungi web service tagihan';
            }

            return back()->with([
                'error' => $error,
                'va' => $request->no_cust,
                'academic_year' => $academicYear
            ])->withInput();
        }

        return $this->renderIndex3AfterLogin($result, $request->no_cust, $academicYear);
    }

    public function loginByToken(string $token)
    {
        $token = strtolower(trim($token));

        $response = Http::timeout(30)
            ->withoutVerifying()
            ->acceptJson()
            ->asJson()
            ->post($this->wsUrl('token-login'), [
                'token' => $token,
            ]);

        $json = $response->json();
        $result = $this->withNova(is_array($json) ? $json : null, null);

        if (empty($result['status']) || empty($result['data'])) {
            $message = $result['message'] ?? 'Link login tidak valid, sudah kadaluarsa, atau sudah dipakai';
            if ($response->failed() && empty($json)) {
                $message = 'Gagal menghubungi web service login token';
            }

            return redirect('/')
                ->with('error', $message);
        }

        $noCust = $result['data']['no_cust'] ?? '';
        $academicYear = $result['data']['tahun_dipilih'] ?? 'all';
        if (!is_string($academicYear) || $academicYear === '' || stripos($academicYear, 'Semua') !== false) {
            $academicYear = 'all';
        }

        $va = self::formatNova($noCust);

        return $this->renderIndex3AfterLogin($result, $va, $academicYear);
    }

    private function renderIndex3AfterLogin(array $result, string $vaDisplay, string $academicYear)
    {
        $multiAccounts = collect();
        try {
            MultiAccountService::syncMemberAfterLogin(
                $result['data'],
                $vaDisplay,
                $academicYear
            );

            $multiAccounts = MultiAccountService::listForNoCust(
                $result['data']['no_cust'] ?? $vaDisplay,
                self::normalizeVa($vaDisplay)
            );
        } catch (\Throwable $e) {
            Log::warning('multi-akun sync after login failed', [
                'error' => $e->getMessage(),
            ]);
            session([
                'tagihan' => [
                    'active_no_cust' => self::normalizeVa($vaDisplay),
                    'va_display' => $vaDisplay,
                    'academic_year' => $academicYear,
                    'group_id' => null,
                ],
            ]);
        }

        return view('index3', compact('result', 'multiAccounts'))
            ->with([
                'va' => $vaDisplay,
                'academic_year' => $academicYear
            ]);
    }

    private function withNova($result, ?string $fallback = null): array
    {
        if (!is_array($result)) {
            return ['status' => false, 'message' => 'Terjadi kesalahan'];
        }

        if (!empty($result['data'])) {
            $nocust = $result['data']['no_cust'] ?? $result['data']['va_number'] ?? $fallback;
            $result['data']['va_number'] = self::formatNova($nocust);
            $result = self::normalizeBillAmounts($result);
        }

        return $result;
    }

    private function extractVa($result, $fallback = null)
    {
        if (!is_array($result)) {
            return $fallback;
        }

        $data = $result['data'] ?? null;
        if (is_array($data)) {
            foreach (['va_number', 'NOVA', 'nova', 'NOCUST', 'nocust'] as $key) {
                if (array_key_exists($key, $data)) {
                    return $data[$key];
                }
            }
        }

        if (is_string($data) || is_numeric($data)) {
            return $data;
        }

        foreach (['va_number', 'nova', 'NOVA'] as $key) {
            if (array_key_exists($key, $result)) {
                return $result[$key];
            }
        }

        return $fallback;
    }

    public static function normalizeBillAmounts(array $result): array
    {
        foreach (['tagihan', 'tagihan_lunas'] as $key) {
            if (empty($result['data'][$key]) || !is_array($result['data'][$key])) {
                continue;
            }

            foreach ($result['data'][$key] as &$item) {
                if (!is_array($item)) {
                    continue;
                }

                $total = (int) ($item['total_tagihan'] ?? 0);
                $hasPaymentLeft = array_key_exists('paymentleft', $item) || array_key_exists('PAYMENTLEFT', $item);
                $hasBillPaid = array_key_exists('billpaid', $item) || array_key_exists('BILLPAID', $item);

                if ($hasPaymentLeft) {
                    $sisa = max(0, (int) ($item['paymentleft'] ?? $item['PAYMENTLEFT']));
                    $paid = $hasBillPaid
                        ? max(0, (int) ($item['billpaid'] ?? $item['BILLPAID']))
                        : max(0, $total - $sisa);
                } elseif ($hasBillPaid) {
                    $paid = max(0, (int) ($item['billpaid'] ?? $item['BILLPAID']));
                    $sisa = max(0, $total - $paid);
                } else {
                    $paid = max(0, (int) ($item['sisa_tagihan'] ?? 0));
                    $sisa = max(0, (int) ($item['sudah_dibayar'] ?? max(0, $total - $paid)));
                }

                $item['sudah_dibayar'] = $paid;
                $item['sisa_tagihan'] = $sisa;
            }
            unset($item);

            // Genap: Januari→Juni; Ganjil: Juli→Desember (aktif & lunas).
            $result['data'][$key] = self::sortTagihanBySemesterMonth($result['data'][$key]);
        }

        return $result;
    }

    public static function sortTagihanBySemesterMonth(array $items): array
    {
        usort($items, function ($a, $b) {
            return self::tagihanSortKey($a) <=> self::tagihanSortKey($b);
        });

        return array_values($items);
    }

    private static function tagihanSortKey(array $item): array
    {
        $tahun = trim((string) ($item['tahun_akademik_tagihan'] ?? ''));
        $yearStart = 0;
        if (preg_match('/(\d{4})\s*\/\s*(\d{4})/', $tahun, $m)) {
            $yearStart = (int) $m[1];
        }

        $upper = strtoupper($tahun);
        if (strpos($upper, 'GANJIL') !== false) {
            $sem = 0;
        } elseif (strpos($upper, 'GENAP') !== false) {
            $sem = 1;
        } else {
            $sem = 9;
        }

        $month = self::extractBulanFromNama($item['nama_tagihan'] ?? '');
        if ($month === null) {
            $periode = (string) ($item['periode'] ?? '');
            if (preg_match('/^\d{6}/', $periode)) {
                $month = (int) substr($periode, 4, 2);
            } else {
                $month = 99;
            }
        }

        return [
            -$yearStart,
            $sem,
            $month,
            strtolower((string) ($item['nama_tagihan'] ?? '')),
            (string) ($item['AA'] ?? ''),
        ];
    }

    private static function extractBulanFromNama($nama): ?int
    {
        $map = [
            'januari' => 1, 'january' => 1,
            'februari' => 2, 'february' => 2,
            'maret' => 3, 'march' => 3,
            'april' => 4,
            'mei' => 5, 'may' => 5,
            'juni' => 6, 'june' => 6,
            'juli' => 7, 'july' => 7,
            'agustus' => 8, 'august' => 8,
            'september' => 9,
            'oktober' => 10, 'october' => 10,
            'november' => 11,
            'desember' => 12, 'december' => 12,
        ];

        $n = strtolower((string) $nama);
        foreach ($map as $label => $num) {
            if (strpos($n, $label) !== false) {
                return $num;
            }
        }

        return null;
    }

    public function tagihanView()
    {
        return view('tagihan');
    }

    public function buatVA(Request $request)
    {
        return response()->json([
            'status' => false,
            'message' => 'Pembayaran tidak tersedia. Halaman ini hanya untuk melihat tagihan.',
        ], 403);

        $request->validate([
            'custid' => 'required',
            'nocust' => 'required|string',
            'namacust' => 'required|string',
        ]);

        $pairs = [];
        $items = $request->input('items');
        if (is_array($items) && count($items)) {
            foreach ($items as $item) {
                $aa = (int) ($item['AA'] ?? $item['aa'] ?? 0);
                $amount = (int) ($item['amount'] ?? $item['billam'] ?? 0);
                if ($aa > 0 && $amount > 0) {
                    $pairs[] = ['aa' => $aa, 'amount' => $amount];
                }
            }
        } else {
            $arrayTagihan = $request->input('array_tagihan', $request->input('arrayTagihan', ''));
            if (is_array($arrayTagihan)) {
                $arrayTagihan = implode(',', $arrayTagihan);
            }
            $ids = collect(explode(',', (string) $arrayTagihan))
                ->map(fn ($id) => (int) trim($id))
                ->filter(fn ($id) => $id > 0)
                ->values();

            $billamRaw = $request->input('billam', $request->input('total', ''));
            if (is_array($billamRaw)) {
                $amounts = array_map('intval', $billamRaw);
            } else {
                $amounts = collect(explode(',', (string) $billamRaw))
                    ->map(fn ($n) => (int) trim($n))
                    ->values()
                    ->all();
            }

            foreach ($ids as $i => $aa) {
                $amount = (int) ($amounts[$i] ?? 0);
                if ($aa > 0 && $amount > 0) {
                    $pairs[] = ['aa' => $aa, 'amount' => $amount];
                }
            }
        }

        if (empty($pairs)) {
            return response()->json([
                'status' => false,
                'message' => 'Tagihan yang dipilih tidak valid',
            ], 422);
        }

        $idsCsv = collect($pairs)->pluck('aa')->implode(',');
        $billamCsv = collect($pairs)->pluck('amount')->implode(',');
        $total = (int) collect($pairs)->sum('amount');
        $nocust = self::normalizeVa($request->nocust);

        $payload = [
            'custid' => $request->custid,
            'nocust' => $nocust,
            'namacust' => $request->namacust,
            'array_tagihan' => $idsCsv,
            'arrayTagihan' => $idsCsv,
            'billam' => $billamCsv,
            'total' => $total,
            'billtot' => $total,
            'bank' => $request->input('bank', 'Muamalat'),
            'items' => $pairs,
        ];

        try {
            $wsUrl = $this->wsUrl('generate-va');
            Log::info('WS generate-va incoming', [
                'url' => $wsUrl,
                'request' => $request->all(),
                'payload' => $payload,
                'payload_types' => collect($payload)->map(fn ($v) => gettype($v) . ':' . json_encode($v))->all(),
                'empty_fields' => collect($payload)->filter(fn ($v) => $v === null || $v === '' || $v === false)->keys()->values()->all(),
            ]);

            $response = Http::timeout(30)
                ->withoutVerifying()
                ->acceptJson()
                ->asJson()
                ->post($wsUrl, $payload);

            Log::info('WS generate-va json', [
                'http' => $response->status(),
                'body' => $response->body(),
                'json' => $response->json(),
            ]);

            if ($response->failed() || empty($response->json()['status'])) {
                $formResponse = Http::timeout(30)
                    ->withoutVerifying()
                    ->asForm()
                    ->post($wsUrl, $payload);
                Log::info('WS generate-va form', [
                    'http' => $formResponse->status(),
                    'body' => $formResponse->body(),
                    'json' => $formResponse->json(),
                ]);
                if ($formResponse->successful()) {
                    $response = $formResponse;
                }
            }

            Log::info('WS generate-va response', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            $result = $response->json();
            if (!is_array($result)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Gagal membuat nomor VA',
                ], 500);
            }

            $va = $this->extractVa($result, null);
            $vaOk = $va !== false && $va !== null && $va !== '' && $va !== 'false';

            if (!empty($result['status']) && $vaOk) {
                $result['data'] = array_merge(
                    is_array($result['data'] ?? null) ? $result['data'] : [],
                    ['va_number' => $nocust]
                );

                return response()->json($result);
            }

            $wsMessage = (string) ($result['message'] ?? '');
            $looksSuccess = stripos($wsMessage, 'berhasil') !== false;
            $message = ($wsMessage !== '' && !$looksSuccess)
                ? $wsMessage
                : 'Gagal menyimpan ke scctva. insertVA return false. Kalau NIS '.$nocust.' sudah ada di kolom NOVA, lepas UNIQUE di NOVA supaya tiap bayar bisa baris baru dengan nomor yang sama.';

            Log::warning('WS generate-va insert failed', [
                'ws_status' => $result['status'] ?? null,
                'ws_message' => $wsMessage,
                'va' => $va,
                'nocust' => $nocust,
            ]);

            return response()->json([
                'status' => false,
                'message' => $message,
            ], 200);
        } catch (\Exception $e) {
            Log::error('Error generate-va', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Terjadi kesalahan saat membuat nomor VA',
            ], 500);
        }
    }

    public function listTahunAkademik()
    {
        try {
            $response = Http::timeout(30)
                ->withoutVerifying()
                ->get(config('services.tagihan_ws.url'), [
                    'path' => 'list-tahun-aka'
                ]);

            if ($response->successful()) {
                return response()->json($response->json());
            }

            return response()->json([
                'status' => false,
                'message' => 'API tidak memberikan response yang valid'
            ], 500);
        } catch (\Exception $e) {
            \Log::error('Error fetching tahun akademik', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Gagal mengambil data tahun akademik',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function ubahPassword(Request $request)
    {
        $request->validate([
            'password_lama' => 'required|string',
            'password_baru' => 'required|string|min:6|confirmed|different:password_lama',
        ], [
            'password_baru.min' => 'Password baru minimal 6 karakter',
            'password_baru.confirmed' => 'Konfirmasi password baru tidak sama',
            'password_baru.different' => 'Password baru harus berbeda dari password lama',
        ]);

        $noCust = session('tagihan.active_no_cust');
        if (!$noCust) {
            return response()->json([
                'status' => false,
                'message' => 'Sesi berakhir. Silakan login ulang.',
            ], 401);
        }

        try {
            $response = Http::timeout(30)
                ->withoutVerifying()
                ->acceptJson()
                ->asJson()
                ->post($this->wsUrl('ubah-password'), [
                    'va' => $noCust,
                    'password_lama' => $request->password_lama,
                    'password_baru' => $request->password_baru,
                ]);

            $json = $response->json();
            if (!is_array($json)) {
                Log::error('WS ubah-password invalid response', [
                    'va' => $noCust,
                    'http_status' => $response->status(),
                    'body' => substr($response->body(), 0, 2000),
                ]);

                return response()->json([
                    'status' => false,
                    'message' => 'Layanan ubah password belum tersedia',
                ], 502);
            }

            return response()->json([
                'status' => !empty($json['status']),
                'message' => $json['message'] ?? (!empty($json['status']) ? 'Password berhasil diubah' : 'Gagal mengubah password'),
            ]);
        } catch (\Throwable $e) {
            Log::error('Error ubah-password', ['error' => $e->getMessage()]);

            return response()->json([
                'status' => false,
                'message' => 'Terjadi kesalahan saat mengubah password',
            ], 500);
        }
    }

    public function logout(Request $request)
    {
        $request->session()->forget('tagihan');
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/')->withHeaders([
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    private function extractWsSqlError(?string $body): ?string
    {
        $body = (string) $body;
        if ($body === '') {
            return null;
        }

        if (preg_match('/SQLSTATE\[[^\]]+\]:[^<\r\n]+/i', $body, $m)) {
            return trim(html_entity_decode(strip_tags($m[0])));
        }

        if (preg_match('/Unknown column \'[^\']+\' in \'[^\']+\'/i', $body, $m)) {
            return trim($m[0]);
        }

        return null;
    }
}
