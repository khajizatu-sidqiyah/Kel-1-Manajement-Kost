<?php

namespace App\Http\Controllers;

use App\Models\Kamar;
use App\Models\Kos;
use App\Models\Penghunian;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class KamarController extends Controller
{
    /**
     * Menampilkan seluruh kamar beserta:
     * - Status kamar berdasarkan penghunian aktif.
     * - Daftar penghuni aktif.
     * - Ringkasan total kamar, terisi, kosong, dan okupansi.
     * - Jumlah kamar per lantai.
     *
     * Filter:
     * GET /api/kamar?lantai=1
     */
    public function index(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'lantai' => ['nullable', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Parameter permintaan tidak valid.',
                'error' => [
                    'code' => 'VALIDATION_ERROR',
                    'message' => 'Validasi gagal.',
                    'details' => $validator->errors(),
                ],
            ], 422);
        }

        // Ambil seluruh kamar dari database.
        $query = Kamar::with('kos');

        // Ambil seluruh kamar terlebih dahulu untuk menghitung ringkasan.
        $seluruhKamar = $query
            ->orderBy('lantai')
            ->orderBy('no_kamar')
            ->get();

        // Ambil seluruh penghunian yang masih aktif.
        // Eager loading penghuni mencegah query berulang.
        $penghunianAktif = Penghunian::with([
            'penghuni:id_penghuni,nama_penghuni',
        ])
            ->where('status', 'aktif')
            ->get()
            ->groupBy('id_kamar');

        // Gabungkan data kamar dan penghunian aktif.
        $seluruhDataKamar = $seluruhKamar->map(function ($kamar) use (
            $penghunianAktif
        ) {
            $daftarPenghunian = $penghunianAktif->get(
                $kamar->id_kamar,
                collect()
            );

            $daftarPenghuni = $daftarPenghunian
                ->map(function ($penghunian) {
                    return [
                        'id_penghuni' => $penghunian->penghuni?->id_penghuni,
                        'nama_penghuni' => $penghunian->penghuni?->nama_penghuni,
                        'id_penghunian' => $penghunian->id_penghunian,
                        'penyewa_utama' => (bool) $penghunian->penyewa_utama,
                        'tanggal_mulai' => $penghunian->tanggal_mulai,
                    ];
                })
                ->values();

            $jumlahPenghuniAktif = $daftarPenghunian->count();

            // Status kamar ditentukan dari penghunian aktif.
            $statusKamar = $jumlahPenghuniAktif > 0
                ? 'terisi'
                : 'kosong';

            return [
                'id_kamar' => $kamar->id_kamar,
                'id_kost' => $kamar->id_kost,
                'no_kamar' => $kamar->no_kamar,
                'lantai' => $kamar->lantai,
                'tipe_kamar' => $kamar->tipe_kamar,
                'harga' => $kamar->harga,
                'harga_tahunan' => $kamar->harga_tahunan,
                'harga_tahunan_1_orang' => $kamar->harga_tahunan_1_orang,
                'harga_tahunan_2_orang' => $kamar->harga_tahunan_2_orang,

                // Status hasil perhitungan penghunian aktif.
                'status' => $statusKamar,
                'status_kamar' => $statusKamar,

                'jumlah_penghuni_aktif' => $jumlahPenghuniAktif,
                'penghuni_aktif' => $daftarPenghuni,

                'kos' => $kamar->kos,
            ];
        });

        // Ringkasan dihitung dari seluruh kamar, bukan hasil filter lantai.
        $totalKamar = $seluruhDataKamar->count();

        $kamarTerisi = $seluruhDataKamar
            ->where('status_kamar', 'terisi')
            ->count();

        $kamarKosong = $totalKamar - $kamarTerisi;

        $tingkatOkupansi = $totalKamar > 0
            ? round(($kamarTerisi / $totalKamar) * 100)
            : 0;

        // Hitung jumlah kamar berdasarkan lantai.
        $jumlahPerLantai = $seluruhDataKamar
            ->groupBy(function ($kamar) {
                return $kamar['lantai'] ?? 'Belum ditentukan';
            })
            ->map(function ($daftar) {
                return [
                    'total' => $daftar->count(),
                    'terisi' => $daftar->where('status_kamar', 'terisi')->count(),
                    'kosong' => $daftar->where('status_kamar', 'kosong')->count(),
                ];
            });

        // Terapkan filter lantai setelah ringkasan selesai dihitung.
        $dataKamar = $seluruhDataKamar;

        if ($request->filled('lantai')) {
            $dataKamar = $dataKamar->filter(function ($kamar) use ($request) {
                return (string) $kamar['lantai'] === (string) $request->lantai;
            });
        }

        return response()->json([
            'message' => 'Data denah dan status kamar berhasil diambil.',

            'ringkasan' => [
                'total_kamar' => $totalKamar,
                'kamar_terisi' => $kamarTerisi,
                'kamar_kosong' => $kamarKosong,
                'tingkat_okupansi' => $tingkatOkupansi,
            ],

            'jumlah_per_lantai' => $jumlahPerLantai,

            'data' => $dataKamar->values(),
        ], 200);
    }

    /**
     * Menambahkan kamar baru.
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'no_kamar' => ['required', 'string', 'max:20'],
            'lantai' => ['nullable', 'integer', 'min:1'],
            'tipe_kamar' => ['nullable', 'string', 'max:50'],
            'harga' => ['required', 'numeric', 'min:0'],
            'harga_tahunan' => ['nullable', 'numeric', 'min:0'],
            'harga_tahunan_1_orang' => ['nullable', 'numeric', 'min:0'],
            'harga_tahunan_2_orang' => ['nullable', 'numeric', 'min:0'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Parameter permintaan tidak valid.',
                'error' => [
                    'code' => 'VALIDATION_ERROR',
                    'message' => 'Validasi gagal.',
                    'details' => $validator->errors(),
                ],
            ], 422);
        }

        $kos = Kos::query()->first();

        if (!$kos) {
            return response()->json([
                'message' => 'Data kost belum tersedia.',
                'error' => [
                    'code' => 'KOST_NOT_CONFIGURED',
                    'message' => 'Kost belum dikonfigurasi.',
                    'details' => (object) [],
                ],
            ], 422);
        }

        $data = $validator->validated();

        $data['id_kost'] = $kos->id_kost;

        // Kamar baru selalu dimulai dalam kondisi kosong.
        // Status terisi akan mengikuti data penghunian aktif.
        $data['status'] = 'kosong';

        $kamar = Kamar::create($data);

        return response()->json([
            'message' => 'Data kamar berhasil ditambahkan.',
            'data' => $kamar->load('kos'),
        ], 201);
    }

    /**
     * Menampilkan detail satu kamar beserta penghuni aktif.
     */
    public function show($id)
    {
        $kamar = Kamar::with('kos')->find($id);

        if (!$kamar) {
            return response()->json([
                'message' => 'Data kamar tidak ditemukan.',
                'error' => [
                    'code' => 'NOT_FOUND',
                    'message' => "Kamar dengan ID {$id} tidak ditemukan.",
                    'details' => (object) [],
                ],
            ], 404);
        }

        $penghunianAktif = Penghunian::with([
            'penghuni:id_penghuni,nama_penghuni',
        ])
            ->where('id_kamar', $kamar->id_kamar)
            ->where('status', 'aktif')
            ->get();

        $penghuniAktif = $penghunianAktif->map(function ($penghunian) {
            return [
                'id_penghuni' => $penghunian->penghuni?->id_penghuni,
                'nama_penghuni' => $penghunian->penghuni?->nama_penghuni,
                'id_penghunian' => $penghunian->id_penghunian,
                'penyewa_utama' => (bool) $penghunian->penyewa_utama,
                'tanggal_mulai' => $penghunian->tanggal_mulai,
            ];
        })->values();

        $statusKamar = $penghunianAktif->isNotEmpty()
            ? 'terisi'
            : 'kosong';

        return response()->json([
            'message' => 'Detail kamar berhasil diambil.',
            'data' => [
                'id_kamar' => $kamar->id_kamar,
                'id_kost' => $kamar->id_kost,
                'no_kamar' => $kamar->no_kamar,
                'lantai' => $kamar->lantai,
                'tipe_kamar' => $kamar->tipe_kamar,
                'harga' => $kamar->harga,
                'harga_tahunan' => $kamar->harga_tahunan,
                'harga_tahunan_1_orang' => $kamar->harga_tahunan_1_orang,
                'harga_tahunan_2_orang' => $kamar->harga_tahunan_2_orang,
                'status' => $statusKamar,
                'status_kamar' => $statusKamar,
                'jumlah_penghuni_aktif' => $penghuniAktif->count(),
                'penghuni_aktif' => $penghuniAktif,
                'kos' => $kamar->kos,
            ],
        ], 200);
    }

    /**
     * Memperbarui data kamar.
     */
    public function update(Request $request, $id)
    {
        $kamar = Kamar::find($id);

        if (!$kamar) {
            return response()->json([
                'message' => 'Data kamar tidak ditemukan.',
                'error' => [
                    'code' => 'NOT_FOUND',
                    'message' => "Kamar dengan ID {$id} tidak ditemukan.",
                    'details' => (object) [],
                ],
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'no_kamar' => ['sometimes', 'required', 'string', 'max:20'],
            'lantai' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'tipe_kamar' => ['sometimes', 'nullable', 'string', 'max:50'],
            'harga' => ['sometimes', 'required', 'numeric', 'min:0'],
            'harga_tahunan' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'harga_tahunan_1_orang' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'harga_tahunan_2_orang' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Parameter permintaan tidak valid.',
                'error' => [
                    'code' => 'VALIDATION_ERROR',
                    'message' => 'Validasi gagal.',
                    'details' => $validator->errors(),
                ],
            ], 422);
        }

        // Status tidak diperbarui secara manual.
        // Status kamar ditentukan dari penghunian aktif.
        $kamar->update($validator->validated());

        return response()->json([
            'message' => 'Data kamar berhasil diperbarui.',
            'data' => $kamar->fresh()->load('kos'),
        ], 200);
    }

    /**
     * Menghapus kamar.
     * Kamar yang masih memiliki penghuni aktif tidak boleh dihapus.
     */
    public function destroy($id)
    {
        $kamar = Kamar::find($id);

        if (!$kamar) {
            return response()->json([
                'message' => 'Data kamar tidak ditemukan.',
                'error' => [
                    'code' => 'NOT_FOUND',
                    'message' => "Kamar dengan ID {$id} tidak ditemukan.",
                    'details' => (object) [],
                ],
            ], 404);
        }

        $masihDihuni = Penghunian::where('id_kamar', $kamar->id_kamar)
            ->where('status', 'aktif')
            ->exists();

        if ($masihDihuni) {
            return response()->json([
                'message' => 'Kamar tidak dapat dihapus karena masih memiliki penghuni aktif.',
                'error' => [
                    'code' => 'ROOM_HAS_ACTIVE_TENANTS',
                    'message' => 'Selesaikan penghunian terlebih dahulu.',
                    'details' => (object) [],
                ],
            ], 409);
        }

        DB::transaction(function () use ($kamar) {
            $kamar->delete();
        });

        return response()->json([
            'message' => 'Data kamar berhasil dihapus.',
            'data' => null,
        ], 200);
    }
}
