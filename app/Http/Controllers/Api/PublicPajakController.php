<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DhkpRow;
use App\Models\DusunTarget;
use App\Scopes\TenantScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PublicPajakController extends Controller
{
    private const DEFAULT_DESA_ID = 1;

    public function summary(Request $request): JsonResponse
    {
        $tahun = (int) ($request->query('tahun', date('Y')));
        $desaId = (int) ($request->query('desa_id', self::DEFAULT_DESA_ID));
        $dusunFilter = $request->query('dusun');

        $baseQuery = DhkpRow::withoutGlobalScope(TenantScope::class)
            ->where('desa_id', $desaId)
            ->where('tahun', $tahun);

        $filteredQuery = clone $baseQuery;
        if (!empty($dusunFilter) && strtoupper($dusunFilter) !== 'ALL') {
            $filteredQuery->where('dusun', $dusunFilter);
        }

        $totalKetetapan = (int) (clone $filteredQuery)->sum('ketetapan_pbb');
        $penerimaan = (int) (clone $filteredQuery)->where('status_bayar', 'LUNAS')->sum('ketetapan_pbb');
        $totalTunggakan = max(0, $totalKetetapan - $penerimaan);

        $totalSppt = (clone $filteredQuery)->count();
        $spptLunas = (clone $filteredQuery)->where('status_bayar', 'LUNAS')->count();
        $spptBelum = $totalSppt - $spptLunas;

        // Rekap per Dusun
        $dusuns = (clone $baseQuery)
            ->whereNotNull('dusun')
            ->distinct()
            ->pluck('dusun')
            ->filter()
            ->values()
            ->toArray();

        $byDusun = [];
        foreach ($dusuns as $dusunName) {
            $dusunQuery = (clone $baseQuery)->where('dusun', $dusunName);
            $dusunKetetapan = (int) (clone $dusunQuery)->sum('ketetapan_pbb');
            $dusunRealisasi = (int) (clone $dusunQuery)->where('status_bayar', 'LUNAS')->sum('ketetapan_pbb');
            $dusunSppt = (clone $dusunQuery)->count();
            $dusunLunas = (clone $dusunQuery)->where('status_bayar', 'LUNAS')->count();

            $dusunTargetRecord = DusunTarget::withoutGlobalScope(TenantScope::class)
                ->where('desa_id', $desaId)
                ->where('tahun', $tahun)
                ->where('nama_dusun', $dusunName)
                ->first();

            $dusunTarget = ($dusunTargetRecord && (int) $dusunTargetRecord->target_pbb > 0)
                ? (int) $dusunTargetRecord->target_pbb
                : $dusunKetetapan;

            $byDusun[] = [
                'dusun' => $dusunName,
                'target' => $dusunTarget,
                'ketetapan' => $dusunKetetapan,
                'realisasi' => $dusunRealisasi,
                'tunggakan' => max(0, $dusunKetetapan - $dusunRealisasi),
                'total_sppt' => $dusunSppt,
                'sppt_lunas' => $dusunLunas,
                'sppt_belum' => $dusunSppt - $dusunLunas,
                'persentase' => $dusunTarget > 0 ? round(($dusunRealisasi / $dusunTarget) * 100, 2) : 0.0,
            ];
        }

        // Hitung target pajak konsisten dengan dusun aktif (fallback ke total_ketetapan jika dusun_targets belum sesuai)
        if (!empty($dusunFilter) && strtoupper($dusunFilter) !== 'ALL') {
            $matchedDusun = collect($byDusun)->firstWhere('dusun', $dusunFilter);
            $targetPajak = $matchedDusun ? (int) $matchedDusun['target'] : $totalKetetapan;
        } else {
            $targetPajak = !empty($byDusun)
                ? (int) array_sum(array_column($byDusun, 'target'))
                : $totalKetetapan;
        }

        $persentase = $targetPajak > 0
            ? round(($penerimaan / $targetPajak) * 100, 2)
            : 0.0;

        $availableYears = DhkpRow::withoutGlobalScope(TenantScope::class)
            ->where('desa_id', $desaId)
            ->distinct()
            ->orderByDesc('tahun')
            ->pluck('tahun')
            ->values()
            ->toArray();

        if (empty($availableYears)) {
            $availableYears = [$tahun];
        }

        return response()->json([
            'success' => true,
            'data' => [
                'tahun' => $tahun,
                'target_pajak' => $targetPajak,
                'total_ketetapan' => $totalKetetapan,
                'penerimaan' => $penerimaan,
                'persentase' => $persentase,
                'total_tunggakan' => $totalTunggakan,
                'total_sppt' => $totalSppt,
                'sppt_lunas' => $spptLunas,
                'sppt_belum' => $spptBelum,
                'by_dusun' => $byDusun,
                'available_years' => $availableYears,
                'available_dusuns' => $dusuns,
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $tahun = (int) ($request->query('tahun', date('Y')));
        $desaId = (int) ($request->query('desa_id', self::DEFAULT_DESA_ID));
        $perPage = min(50, max(5, (int) ($request->query('per_page', 15))));

        $query = DhkpRow::withoutGlobalScope(TenantScope::class)
            ->select([
                'id',
                'nama_wp',
                'dusun',
                'ketetapan_pbb',
                'status_bayar',
                'tahun',
            ])
            ->where('desa_id', $desaId)
            ->where('tahun', $tahun)
            ->where('status_bayar', 'BELUM_BAYAR');

        $dusun = $request->query('dusun');
        if (!empty($dusun) && strtoupper($dusun) !== 'ALL') {
            $query->where('dusun', $dusun);
        }

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('nama_wp', 'like', "%{$search}%")
                  ->orWhere('dusun', 'like', "%{$search}%");
            });
        }

        $paginated = $query->orderBy('ketetapan_pbb', 'desc')->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $paginated->items(),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
        ]);
    }

    public function cekNop(Request $request): JsonResponse
    {
        $nopInput = trim((string) $request->query('nop', ''));
        $tahun = (int) ($request->query('tahun', date('Y')));
        $desaId = (int) ($request->query('desa_id', self::DEFAULT_DESA_ID));

        $cleanDigits = preg_replace('/[^0-9]/', '', $nopInput);
        if ($cleanDigits === '' || strlen($cleanDigits) < 4) {
            return response()->json([
                'success' => false,
                'found' => false,
                'message' => 'Masukkan nomor NOP yang valid (contoh: 018.0114 atau 18 digit NOP lengkap).',
            ], 422);
        }

        $candidates = [$nopInput, $cleanDigits];

        if (preg_match('/^(\d{1,3})[.\-\s](\d{1,4})(?:[.\-\s]\d)?$/', $nopInput, $m)) {
            $candidates[] = str_pad($m[1], 3, '0', STR_PAD_LEFT) . '.' . str_pad($m[2], 4, '0', STR_PAD_LEFT);
        } elseif (strlen($cleanDigits) < 7) {
            return response()->json([
                'success' => false,
                'found' => false,
                'message' => 'Masukkan nomor NOP yang valid (contoh: 018.0114 atau 18 digit NOP lengkap).',
            ], 422);
        }

        if (strlen($cleanDigits) === 7 || strlen($cleanDigits) === 8) {
            $candidates[] = substr($cleanDigits, 0, 3) . '.' . substr($cleanDigits, 3, 4);
        }

        if (strlen($cleanDigits) === 18) {
            $candidates[] = substr($cleanDigits, 0, 2) . '.' .
                substr($cleanDigits, 2, 2) . '.' .
                substr($cleanDigits, 4, 3) . '.' .
                substr($cleanDigits, 7, 3) . '.' .
                substr($cleanDigits, 10, 3) . '-' .
                substr($cleanDigits, 13, 4) . '.' .
                substr($cleanDigits, 17, 1);
            $candidates[] = substr($cleanDigits, 10, 3) . '.' . substr($cleanDigits, 13, 4);
            $candidates[] = substr($cleanDigits, 10, 7);
        }

        $uniqueCandidates = array_values(array_unique(array_filter($candidates)));

        $row = DhkpRow::withoutGlobalScope(TenantScope::class)
            ->select([
                'id',
                'nop',
                'nama_wp',
                'dusun',
                'blok',
                'alamat_op',
                'ketetapan_pbb',
                'status_bayar',
                'tanggal_bayar',
                'tahun',
            ])
            ->where('desa_id', $desaId)
            ->where('tahun', $tahun)
            ->whereIn('nop', $uniqueCandidates)
            ->first();

        if (!$row) {
            return response()->json([
                'success' => true,
                'found' => false,
                'message' => "Data SPPT dengan NOP {$nopInput} untuk tahun {$tahun} tidak ditemukan.",
            ]);
        }

        return response()->json([
            'success' => true,
            'found' => true,
            'data' => [
                'nop' => $row->nop,
                'nama_wp' => $row->nama_wp,
                'dusun' => $row->dusun,
                'blok' => $row->blok,
                'alamat_op' => $row->alamat_op,
                'ketetapan_pbb' => $row->ketetapan_pbb,
                'status_bayar' => $row->status_bayar,
                'tanggal_bayar' => $row->tanggal_bayar,
                'tahun' => $row->tahun,
            ],
        ]);
    }
}
