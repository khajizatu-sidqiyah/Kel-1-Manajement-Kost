<?php

namespace App\Http\Controllers;

use App\Models\Kamar;
use App\Models\Penghuni;
use App\Models\Penghunian;
use App\Models\Pembayaran;
use App\Services\TagihanService;
use App\Models\PengaturanSewa;
use Carbon\Carbon;
use Illuminate\Http\Request;$query = Penghunian::query()
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class PenghunianController extends Controller
{
    /**
     * Menampilkan seluruh data penghunian dengan dukungan
     * Multiple Filter, Search, dan Pagination di Backend.
     */
    public function index(Request $request)
    {
        $dpAktifSubquery = DB::table('pembayaran')
            ->selectRaw('1')
            ->where('jenis_pembayaran', 'dp')
            ->whereIn('id_penghunian', function ($subquery) {
                $subquery->select('penghunian_aktif.id_penghunian')
                    ->from('penghunian as penghunian_aktif')
                    ->whereColumn(
                        'penghunian_aktif.id_kamar',
                        'penghunian.id_kamar'
                    )
                    ->where('penghunian_aktif.status', 'aktif');
            })
            ->limit(1);

        $query = Penghunian::query()
            ->select('penghunian.*')
            ->selectSub($dpAktifSubquery, 'kamar_sudah_ada_dp')
            ->withSum([
                'pembayaranTerverifikasi as pembayaran_terverifikasi_sum_jumlah'
            ], 'jumlah')
            ->with([
                'kamar',
                'penghuni',
            ]);

        // Riwayat pembayaran hanya diperlukan pada form pencatatan pembayaran.
        // Halaman lain tetap menerima agregat pembayaran tanpa memuat
        // seluruh baris pembayaran.
        if ($request->boolean('include_pembayaran')) {
            $query->with('pembayaran');
        }

        // FILTER SKEMA SEWA
        if ($request->filled('skema')) {
            $skema = (array) $request->skema;
            $query->whereIn('skema_sewa', $skema);
        }

        // FILTER STATUS PEMBAYARAN
        if ($request->filled('status_data')) {
            $statusData = (array) $request->status_data;
            $query->whereIn('status_pembayaran', $statusData);
        }

        // FILTER STATUS PENGHUNIAN
        if ($request->filled('status')) {
            $status = (array) $request->status;
            $query->whereIn('status', $status);
        }

        // FILTER PERAN PENYEWA
        if ($request->filled('peran')) {
            $peran = collect((array) $request->peran)
                ->map(function ($value) {
                    if (in_array($value, ['utama', '1', 1], true)) {
                        return 1;
                    }

                    if (in_array($value, ['tambahan', '0', 0], true)) {
                        return 0;
                    }

                    return null;
                })
                ->filter(fn ($value) => $value !== null)
                ->unique()
                ->values()
                ->all();

            if (!empty($peran)) {
                $query->whereIn('penyewa_utama', $peran);
            }
        }

        // FILTER LANTAI
        if ($request->filled('lantai')) {
            $lantai = (array) $request->lantai;

            $query->whereHas('kamar', function ($q) use ($lantai) {
                $q->whereIn('lantai', $lantai);
            });
        }

        // SEARCH NAMA PENGHUNI
        $search = $request->input('q', $request->input('search'));

        if ($search) {
            $query->whereHas('penghuni', function ($q) use ($search) {
                $q->where('nama_penghuni', 'like', "%{$search}%");
            });
        }

        // URUTKAN DATA
        $query->orderByDesc('created_at');

        // TAMPILKAN SEMUA DATA
        $tampilkanSemua = $request->input('tampilkan_semua') == 1
            || $request->input('per_page') === 'all';

        if ($tampilkanSemua) {
            $data = $query->get();

            return response()->json([
                'message' => 'Data penghunian berhasil ditampilkan',
                'data' => $data,
                'pagination' => null
            ]);
        }

        // PAGINATION
        $perPage = (int) $request->input('per_page', 10);
        $perPage = max(1, min($perPage, 100));

        $data = $query->paginate($perPage)->appends($request->query());

        return response()->json([
            'message' => 'Data penghunian berhasil ditampilkan',
            'data' => $data->items(),
            'pagination' => [
                'current_page' => $data->currentPage(),
                'per_page' => $data->perPage(),
                'total' => $data->total(),
                'last_page' => $data->lastPage()
            ]
        ]);
    }

    /**
     * Menambahkan penghuni baru sekaligus membuat penghunian.
     * Penghuni pertama pada kamar otomatis menjadi penyewa utama.
     */
    public function storeDenganPenghuni(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id_kamar' => [
                'required',
                'integer',
                'exists:kamar,id_kamar',
            ],
            'nama_penghuni' => [
                'required',
                'string',
                'max:255',
            ],
            'no_telepon' => [
                'nullable',
                'string',
                'max:20',
            ],
            'alamat' => [
                'nullable',
                'string',
            ],
            'tanggal_mulai' => [
                'nullable',
                'date',
            ],
            'tanggal_selesai' => [
                'nullable',
                'date',
                'after_or_equal:tanggal_mulai',
            ],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Data yang dikirim tidak valid.',
                'error' => [
                    'code' => 'VALIDATION_ERROR',
                    'details' => $validator->errors(),
                ],
            ], 422);
        }

        $data = $validator->validated();

        $hasil = DB::transaction(function () use ($data) {
            $kamar = Kamar::where(
                'id_kamar',
                $data['id_kamar']
            )
                ->lockForUpdate()
                ->firstOrFail();

            $jumlahAktif = Penghunian::where(
                'id_kamar',
                $kamar->id_kamar
            )
                ->where('status', 'aktif')
                ->count();

            if ($jumlahAktif >= 2) {
                return [
                    'error' => true,
                    'status' => 422,
                    'message' => 'Kamar sudah penuh (kapasitas maksimal 2 penghuni).',
                    'code' => 'ROOM_FULL',
                ];
            }

            $adaPenghuniAktif = $jumlahAktif > 0;

            $penghuni = Penghuni::create([
                'nama_penghuni' => $data['nama_penghuni'],
                'no_telepon' => $data['no_telepon'] ?? null,
                'alamat' => $data['alamat'] ?? null,
            ]);

            $penghunian = Penghunian::create([
                'id_kamar' => $kamar->id_kamar,
                'id_penghuni' => $penghuni->id_penghuni,
                'tanggal_mulai' => $data['tanggal_mulai'] ?? null,
                'tanggal_selesai' => $data['tanggal_selesai'] ?? null,
                'status' => 'aktif',
                'penyewa_utama' => !$adaPenghuniAktif,
                'status_pembayaran' => 'belum_lunas',
            ]);

            $kamar->update([
                'status' => 'terisi',
            ]);

            return [
                'penghuni' => $penghuni,
                'penghunian' => $penghunian->load([
                    'kamar',
                    'penghuni',
                    'pembayaran',
                ]),
            ];
        });

        if (isset($hasil['error']) && $hasil['error']) {
            return response()->json([
                'message' => $hasil['message'],
                'error' => [
                    'code' => $hasil['code'] ?? 'INVALID_OPERATION',
                ],
            ], $hasil['status'] ?? 422);
        }

        return response()->json([
            'message' => 'Penghuni dan penghunian berhasil ditambahkan.',
            'data' => $hasil,
        ], 201);
    }

    /**
     * Menambahkan penghunian untuk penghuni yang sudah terdaftar.
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id_kamar' => [
                'required',
                'integer',
                'exists:kamar,id_kamar',
            ],
            'id_penghuni' => [
                'required',
                'integer',
                'exists:penghuni,id_penghuni',
            ],
            'tanggal_mulai' => [
                'nullable',
                'date',
            ],
            'tanggal_selesai' => [
                'nullable',
                'date',
                'after_or_equal:tanggal_mulai',
            ],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Data yang dikirim tidak valid.',
                'error' => [
                    'code' => 'VALIDATION_ERROR',
                    'details' => $validator->errors(),
                ],
            ], 422);
        }

        $data = $validator->validated();

        $hasil = DB::transaction(function () use ($data) {
            $kamar = Kamar::where(
                'id_kamar',
                $data['id_kamar']
            )
                ->lockForUpdate()
                ->firstOrFail();
                            $sudahTerdaftar = Penghunian::where(
                'id_kamar',
                $data['id_kamar']
            )
                ->where('id_penghuni', $data['id_penghuni'])
                ->where('status', 'aktif')
                ->exists();

            if ($sudahTerdaftar) {
                return [
                    'error' => true,
                    'status' => 409,
                    'code' => 'TENANT_ALREADY_REGISTERED',
                    'message' => 'Penghuni sudah terdaftar pada kamar ini.',
                ];
            }

            $jumlahAktif = Penghunian::where(
                'id_kamar',
                $data['id_kamar']
            )
                ->where('status', 'aktif')
                ->count();

            if ($jumlahAktif >= 2) {
                return [
                    'error' => true,
                    'status' => 422,
                    'code' => 'ROOM_FULL',
                    'message' => 'Kamar sudah penuh (kapasitas maksimal 2 penghuni).',
                ];
            }

            $adaPenghuniAktif = $jumlahAktif > 0;

            $penghunian = Penghunian::create([
                'id_kamar' => $data['id_kamar'],
                'id_penghuni' => $data['id_penghuni'],
                'tanggal_mulai' => $data['tanggal_mulai'] ?? null,
                'tanggal_selesai' => $data['tanggal_selesai'] ?? null,
                'status' => 'aktif',
                'penyewa_utama' => !$adaPenghuniAktif,
                'status_pembayaran' => 'belum_lunas',
            ]);

            $kamar->update([
                'status' => 'terisi',
            ]);

            return [
                'error' => false,
                'data' => $penghunian->load([
                    'kamar',
                    'penghuni',
                    'pembayaran',
                ]),
            ];
        });

        if ($hasil['error']) {
            return response()->json([
                'message' => $hasil['message'],
                'error' => [
                    'code' => $hasil['code'] ?? 'TENANT_ALREADY_REGISTERED',
                ],
            ], $hasil['status'] ?? 409);
        }

        return response()->json([
            'message' => 'Penghunian berhasil ditambahkan.',
            'data' => $hasil['data'],
        ], 201);
    }

    /**
     * Menampilkan detail penghunian.
     */
    public function show(int $id)
    {
        $penghunian = Penghunian::with([
            'kamar',
            'penghuni',
            'pembayaran',
        ])->find($id);

        if (!$penghunian) {
            return response()->json([
                'message' => 'Data penghunian tidak ditemukan.',
                'error' => [
                    'code' => 'OCCUPANCY_NOT_FOUND',
                ],
            ], 404);
        }

        return response()->json([
            'message' => 'Data penghunian berhasil diambil.',
            'data' => $penghunian,
        ]);
    }

    /**
     * Memperbarui tanggal penghunian.
     */
    public function update(Request $request, int $id)
    {
        $penghunian = Penghunian::find($id);

        if (!$penghunian) {
            return response()->json([
                'message' => 'Data penghunian tidak ditemukan.',
                'error' => [
                    'code' => 'OCCUPANCY_NOT_FOUND',
                ],
            ], 404);
        }

        $validated = $request->validate([
            'tanggal_mulai' => [
                'sometimes',
                'nullable',
                'date',
            ],
            'tanggal_selesai' => [
                'sometimes',
                'nullable',
                'date',
                'after_or_equal:tanggal_mulai',
            ],
        ]);

        $penghunian->update($validated);

        return response()->json([
            'message' => 'Data penghunian berhasil diperbarui.',
            'data' => $penghunian->fresh()->load([
                'kamar',
                'penghuni',
                'pembayaran',
            ]),
        ]);
    }

    /**
     * Mengubah penyewa utama pada satu kamar.
     */
    public function setPenyewaUtama(Request $request, int $id)
    {
        $validated = $request->validate([
            'id_kamar' => [
                'required',
                'integer',
            ],
        ]);

        $hasil = DB::transaction(function () use ($id, $validated) {
            Kamar::where(
                'id_kamar',
                $validated['id_kamar']
            )
                ->lockForUpdate()
                ->firstOrFail();

            $target = Penghunian::where(
                'id_penghunian',
                $id
            )
                ->where('id_kamar', $validated['id_kamar'])
                ->where('status', 'aktif')
                ->first();

            if (!$target) {
                return null;
            }

            Penghunian::where(
                'id_kamar',
                $validated['id_kamar']
            )
                ->where('status', 'aktif')
                ->update([
                    'penyewa_utama' => false,
                ]);

            $target->update([
                'penyewa_utama' => true,
            ]);

            return $target->fresh()->load([
                'kamar',
                'penghuni',
            ]);
        });

        if (!$hasil) {
            return response()->json([
                'message' => 'Penghunian aktif untuk kamar tersebut tidak ditemukan.',
                'error' => [
                    'code' => 'OCCUPANCY_NOT_FOUND',
                ],
            ], 404);
        }

        return response()->json([
            'message' => 'Penyewa utama berhasil diperbarui.',
            'data' => $hasil,
        ]);
    }

    /**
     * Mengakhiri penghunian.
     */
    public function destroy(int $id)
    {
        $penghunian = Penghunian::find($id);

        if (!$penghunian) {
            return response()->json([
                'message' => 'Data penghunian tidak ditemukan.',
                'error' => [
                    'code' => 'OCCUPANCY_NOT_FOUND',
                ],
            ], 404);
        }

        DB::transaction(function () use ($penghunian) {
            $kamar = Kamar::where(
                'id_kamar',
                $penghunian->id_kamar
            )
                ->lockForUpdate()
                ->first();

            $penghunian->update([
                'status' => 'selesai',
                'penyewa_utama' => false,
            ]);

            $masihAdaPenghuniAktif = Penghunian::where(
                'id_kamar',
                $penghunian->id_kamar
            )
                ->where('status', 'aktif')
                ->exists();

            if (!$masihAdaPenghuniAktif && $kamar) {
                $kamar->update([
                    'status' => 'kosong',
                ]);
            } elseif ($kamar) {
                $kamar->update([
                    'status' => 'terisi',
                ]);
            }
        });

        return response()->json([
            'message' => 'Penghunian berhasil diakhiri.',
        ]);
    }
}