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

        // Hitung target pajak dari tabel dusun_targets (fallback ke total_ketetapan jika belum diset)
        $targetQuery = DusunTarget::withoutGlobalScope(TenantScope::class)
            ->where('desa_id', $desaId)
            ->where('tahun', $tahun);

        if (!empty($dusunFilter) && strtoupper($dusunFilter) !== 'ALL') {
            $targetQuery->where('nama_dusun', $dusunFilter);
        }

        $targetSum = (int) $targetQuery->sum('target_pbb');
        $targetPajak = $targetSum > 0 ? $targetSum : $totalKetetapan;

        $persentase = $targetPajak > 0
            ? round(($penerimaan / $targetPajak) * 100, 2)
            : 0.0;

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
            ->where('tahun', $tahun);

        $dusun = $request->query('dusun');
        if (!empty($dusun) && strtoupper($dusun) !== 'ALL') {
            $query->where('dusun', $dusun);
        }

        $statusBayar = $request->query('status_bayar');
        if (!empty($statusBayar) && strtoupper($statusBayar) !== 'ALL') {
            $query->where('status_bayar', strtoupper($statusBayar));
        }

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('nop', 'like', "%{$search}%")
                  ->orWhere('nama_wp', 'like', "%{$search}%")
                  ->orWhere('alamat_op', 'like', "%{$search}%")
                  ->orWhere('blok', 'like', "%{$search}%");
            });
        }

        $paginated = $query->orderBy('id', 'asc')->paginate($perPage);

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
}
