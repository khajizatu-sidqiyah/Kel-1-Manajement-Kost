<?php

namespace App\Http\Controllers;

use App\Models\Kamar;
use App\Models\Pembayaran;
use App\Models\Penghunian;
use App\Services\TenggatSewaService;
use App\Models\AlokasiPembayaran;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use App\Models\Tagihan;
use App\Services\TagihanService;
use Illuminate\Support\Collection;

class PembayaranController extends Controller
{
    private function paginateCollection($rows, Request $request, string $label)
{
    $showAll = $request->boolean('tampilkan_semua')
        || strtolower((string) $request->input('per_page')) === 'all';

    $total = $rows->count();

    if ($showAll) {
        $data = $rows->values();

        return [
            'data' => $data,
            'meta' => [
                'current_page' => 1,
                'per_page' => 'all',
                'total' => $total,
                'last_page' => 1,
                'from' => $total > 0 ? 1 : null,
                'to' => $total > 0 ? $total : null,
                'show_all' => true,
            ],
        ];
    }

    $perPage = (int) $request->input('per_page', 10);
    $perPage = max(1, min($perPage, 100));

    $lastPage = max(1, (int) ceil($total / $perPage));
    $page = max(1, min((int) $request->input('page', 1), $lastPage));

    $data = $rows
        ->slice(($page - 1) * $perPage, $perPage)
        ->values();

    $from = $total > 0 ? (($page - 1) * $perPage) + 1 : null;
    $to = $total > 0 ? min($page * $perPage, $total) : null;

    return [
        'data' => $data,
        'meta' => [
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => $lastPage,
            'from' => $from,
            'to' => $to,
            'show_all' => false,
        ],
    ];
}

    private function attachJenisTagihan(Pembayaran $pembayaran): Pembayaran
    {
        $skemaRaw = $pembayaran->penghunian?->skema_sewa;

        if (empty($skemaRaw)) {
            $skemaRaw = $pembayaran->alokasiTagihan
                ->map(fn ($alokasi) => $alokasi->tagihan?->jenis_tagihan)
                ->filter()
                ->unique()
                ->first();
        }

        $skemaNormalized = $skemaRaw ? strtolower(trim((string) $skemaRaw)) : null;
        $skemaLabel = $skemaNormalized ? ucfirst($skemaNormalized) : null;

        $pembayaran->setAttribute('skema_sewa', $skemaNormalized);
        $pembayaran->setAttribute('skemaSewa', $skemaNormalized);
        $pembayaran->setAttribute('jenis_tagihan', $skemaLabel);
        $pembayaran->setAttribute('jenisTagihan', $skemaLabel);

        return $pembayaran;
    }

    /**
    * Pilihan "semua" dan string kosong berarti tidak memakai filter.
    */
    private function normalizeFilterValues(Request $request, array $fields): void
    {
        foreach ($fields as $field) {
            $value = $request->input($field);

            if (
                is_string($value) &&
                in_array(strtolower(trim($value)), ['semua', 'all', ''], true)
            ) {
                $request->merge([$field => null]);
        }
    }
}
    /**
     * Format response error mengikuti API contract.
     */
    private function errorResponse(
        int $httpStatus,
        string $message,
        string $status,
        array $details = []
    ) {
        return response()->json([
            'message' => $message,
            'error' => [
                'code' => $httpStatus,
                'message' => $message,
                'status' => $status,
                'details' => $details,
            ],
        ], $httpStatus);
    }

    /**
     * Validasi request.
     */
    private function validateRequest(
        Request $request,
        array $rules,
        array $messages = []
    ) {
        $validator = Validator::make(
            $request->all(),
            $rules,
            $messages
        );

        if ($validator->fails()) {
            return $this->errorResponse(
                422,
                'Validasi request gagal.',
                'VALIDATION_ERROR',
                $validator->errors()->toArray()
            );
        }

        return $validator->validated();
    }

    /**
     * Menampilkan data pembayaran dengan filter,
     * pencarian, pagination, dan opsi tampilkan semua.
     */
    public function index(Request $request)
    {
    $request->validate([
        'page' => ['sometimes', 'integer', 'min:1'],
        'per_page' => ['sometimes', 'regex:/^(all|[1-9][0-9]*)$/i'],
        'tampilkan_semua' => ['sometimes', 'boolean'],
    ]);

    $query = Pembayaran::with([
        'penghunian.kamar',
        'penghunian.penghuni',
        'alokasiTagihan.tagihan',
    ]);


        // Filter jenis pembayaran.
        $jenis = $request->input('jenis_pembayaran', []);
        $jenis = is_array($jenis) ? $jenis : [$jenis];
        $jenis = array_values(array_filter(
            $jenis,
            fn ($value) => $value !== null && $value !== ''
        ));

        if (!empty($jenis)) {
            $query->whereIn('jenis_pembayaran', $jenis);
        }

        // Filter status.
        $status = $request->input('status', []);
        $status = is_array($status) ? $status : [$status];
        $status = array_values(array_filter(
            $status,
            fn ($value) => $value !== null && $value !== ''
        ));

        if (!empty($status)) {
            $query->whereIn('status', $status);
        }

        // Filter metode pembayaran.
        $metode = $request->input('metode_pembayaran', []);
        $metode = is_array($metode) ? $metode : [$metode];
        $metode = array_values(array_filter(
            $metode,
            fn ($value) => $value !== null && $value !== ''
        ));

        if (!empty($metode)) {
            $query->whereIn('metode_pembayaran', $metode);
        }

        // Pencarian nama penghuni.
        $keyword = trim((string) $request->input(
            'q',
            $request->input('search', '')
        ));

        if ($keyword !== '') {
            $query->whereHas(
                'penghunian.penghuni',
                function ($q) use ($keyword) {
                    $q->where(
                        'nama_penghuni',
                        'like',
                        '%' . addcslashes($keyword, '%_\\') . '%'
                    );
                }
            );
        }

        // Filter rentang tanggal.
        if ($request->filled('tanggal_mulai')) {
            $query->whereDate(
                'tanggal_bayar',
                '>=',
                $request->input('tanggal_mulai')
            );
        }

        if ($request->filled('tanggal_selesai')) {
            $query->whereDate(
                'tanggal_bayar',
                '<=',
                $request->input('tanggal_selesai')
            );
        }

        $baseQuery = $query
            ->orderByDesc('tanggal_bayar')
            ->orderByDesc('created_at');

        $showAll = $request->boolean('tampilkan_semua')
            || strtolower((string) $request->input('per_page')) === 'all';

        if ($showAll) {
            $rows = $baseQuery->get()
                ->map(fn ($item) => $this->attachJenisTagihan($item));
            $total = $rows->count();

            $pagination = [
                'total' => $total,
                'per_page' => 'all',
                'current_page' => 1,
                'last_page' => 1,
                'from' => $total > 0 ? 1 : null,
                'to' => $total > 0 ? $total : null,
                'show_all' => true,
            ];
        } else {
            $perPage = (int) $request->input('per_page', 10);
            $perPage = max(1, min($perPage, 100));
            $page = max(1, (int) $request->input('page', 1));

            $paginator = $baseQuery->paginate(
                $perPage,
                ['*'],
                'page',
                $page
            );

            $rows = collect($paginator->items())
                ->map(fn ($item) => $this->attachJenisTagihan($item))
                ->all();

            $pagination = [
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
                'show_all' => false,
            ];
        }

        return response()->json([
            'message' => 'Data pembayaran berhasil diambil.',
            'data' => $rows,
            'pagination' => $pagination,
        ]);
    }

    /**
     * Menampilkan detail pembayaran.
     */
    public function show(int $id)
    {
        $pembayaran = Pembayaran::with([
            'penghunian.kamar',
            'penghunian.penghuni',
            'alokasiTagihan.tagihan',
        ])->find($id);

        if (!$pembayaran) {
            return $this->errorResponse(
                404,
                'Data pembayaran tidak ditemukan.',
                'NOT_FOUND'
            );
        }

        $pembayaran = $this->attachJenisTagihan($pembayaran);

        return response()->json([
            'message' => 'Detail pembayaran berhasil diambil.',
            'data' => $pembayaran,
        ]);
    }

    /**
     * Mencatat DP, cicilan, atau pelunasan.
     *
     * Pembayaran kamar bersama dicatat atas penghunian
     * penyewa utama.
     */
    public function store(Request $request)
    {
        $validated = $this->validateRequest(
            $request,
            [
                'id_penghunian' => [
                    'required',
                    'integer',
                    'min:1',
                    'exists:penghunian,id_penghunian',
                ],
                'jenis_pembayaran' => [
                    'required',
                    'string',
                    Rule::in(['dp', 'cicilan', 'pelunasan']),
                ],
                'tanggal_bayar' => [
                    'sometimes',
                    'nullable',
                    'date',
                ],
                'jumlah' => [
                    'required',
                    'numeric',
                    'gt:0',
                ],
                'metode_pembayaran' => [
                    'required',
                    'string',
                    'max:30',
                ],
                'bukti_pembayaran' => [
                    'sometimes',
                    'nullable',
                    'string',
                    'max:255',
                ],
                'tenggat_pelunasan' => [
                    'sometimes',
                    'nullable',
                    'date',
                ],
            ],
            [
                'id_penghunian.required' =>
                    'ID penghunian wajib diisi.',
                'id_penghunian.exists' =>
                    'Data penghunian tidak ditemukan.',
                'jenis_pembayaran.required' =>
                    'Jenis pembayaran wajib diisi.',
                'jenis_pembayaran.in' =>
                    'Jenis pembayaran hanya dp, cicilan, atau pelunasan.',
                'jumlah.required' =>
                    'Jumlah pembayaran wajib diisi.',
                'jumlah.numeric' =>
                    'Jumlah pembayaran harus berupa angka.',
                'jumlah.gt' =>
                    'Jumlah pembayaran harus lebih besar dari nol.',
                'metode_pembayaran.required' =>
                    'Metode pembayaran wajib diisi.',
            ]
        );

        if ($validated instanceof \Illuminate\Http\JsonResponse) {
            return $validated;
        }

        return DB::transaction(function () use ($validated) {

            // 1. Memeriksa penghunian.
            $penghunianInput = Penghunian::find(
                $validated['id_penghunian']
            );

            if (
                !$penghunianInput ||
                $penghunianInput->status !== 'aktif'
            ) {
                return $this->errorResponse(
                    422,
                    'Pembayaran hanya dapat dicatat untuk penghunian aktif.',
                    'OCCUPANCY_NOT_ACTIVE'
                );
            }

            // 2. Mengunci kamar.
            $kamar = Kamar::where(
                'id_kamar',
                $penghunianInput->id_kamar
            )
                ->lockForUpdate()
                ->first();

            if (!$kamar) {
                return $this->errorResponse(
                    404,
                    'Data kamar tidak ditemukan.',
                    'ROOM_NOT_FOUND'
                );
            }

            // 3. Mengambil seluruh penghuni aktif pada kamar.
            $penghunianAktif = Penghunian::where(
                'id_kamar',
                $penghunianInput->id_kamar
            )
                ->where('status', 'aktif')
                ->lockForUpdate()
                ->get();

            $penghunianInputAktif = $penghunianAktif->firstWhere(
                'id_penghunian',
                $penghunianInput->id_penghunian
            );

            if (!$penghunianInputAktif) {
                return $this->errorResponse(
                    422,
                    'Pembayaran hanya dapat dicatat untuk penghunian aktif.',
                    'OCCUPANCY_NOT_ACTIVE'
                );
            }

            // 4. Memastikan hanya ada satu penyewa utama.
            $daftarUtama = $penghunianAktif->where(
                'penyewa_utama',
                true
            );

            if ($daftarUtama->count() > 1) {
                return $this->errorResponse(
                    422,
                    'Terdapat lebih dari satu penyewa utama pada kamar ini.',
                    'MULTIPLE_PRIMARY_TENANTS'
                );
            }

            $penghunian = $daftarUtama->first();

            // Jika hanya satu penghuni aktif, jadikan penyewa utama.
            if (!$penghunian && $penghunianAktif->count() === 1) {
                $penghunian = $penghunianAktif->first();

                $penghunian->update([
                    'penyewa_utama' => true,
                ]);
            }

            if (!$penghunian) {
                return $this->errorResponse(
                    422,
                    'Penyewa utama belum ditentukan.',
                    'PRIMARY_TENANT_NOT_FOUND'
                );
            }

            $penghunian->refresh();

            // 5. Mengambil skema dan total sewa.
            $jenis = $validated['jenis_pembayaran'];

            $jumlah = round(
                (float) $validated['jumlah'],
                2
            );

            $skema = $penghunian->skema_sewa;

            $totalSewa = round(
                (float) ($penghunian->total_sewa ?? 0),
                2
            );

            $periodeTagihan = null;
            $tenggatManual = null;

            // Pembayaran bulanan berdasarkan periode tagihan.
            if ($skema === 'bulanan') {
                if (!$penghunian->tenggat_pelunasan) {
                    return $this->errorResponse(
                        422,
                        'Tenggat pembayaran belum tersedia. Lengkapi tanggal masuk dan hitung skema sewa terlebih dahulu.',
                        'DUE_DATE_NOT_SET'
                    );
                }

                $periodeTagihan = Carbon::parse(
                    $penghunian->tenggat_pelunasan
                )->startOfMonth()->toDateString();
            }

            if (
                !in_array($skema, ['bulanan', 'tahunan'], true) ||
                $totalSewa <= 0
            ) {
                return $this->errorResponse(
                    422,
                    'Pilih dan hitung skema sewa terlebih dahulu sebelum mencatat pembayaran.',
                    'RENT_SCHEME_NOT_SET'
                );
            }

            // 6. Validasi jenis pembayaran berdasarkan skema.
            if ($skema === 'bulanan' && $jenis === 'cicilan') {
                return $this->errorResponse(
                    422,
                    'Cicilan hanya diperbolehkan untuk skema sewa tahunan.',
                    'INSTALLMENT_NOT_ALLOWED'
                );
            }

            // 7. Validasi pembayaran DP.
            if ($jenis === 'dp') {

                // DP hanya satu kali untuk masa sewa kamar.
                $idPenghunianAktif = $penghunianAktif
                    ->pluck('id_penghunian')
                    ->all();

                $sudahAdaDp = Pembayaran::whereIn(
                    'id_penghunian',
                    $idPenghunianAktif
                )
                    ->where('jenis_pembayaran', 'dp')
                    ->where('status', '!=', 'ditolak')
                    ->exists();

                if ($sudahAdaDp) {
                    return $this->errorResponse(
                        422,
                        'DP untuk masa sewa ini sudah pernah dicatat dan belum ditolak.',
                        'DP_ALREADY_EXISTS'
                    );
                }

                $dpMinimum = round(
                    (float) ($penghunian->dp_minimum ?? 0),
                    2
                );

                if ($dpMinimum <= 0) {
                    return $this->errorResponse(
                        422,
                        'DP minimum belum tersedia. Hitung skema sewa terlebih dahulu.',
                        'DP_MINIMUM_NOT_SET'
                    );
                }

                if ($jumlah > $totalSewa) {
                    return $this->errorResponse(
                        422,
                        'Jumlah DP tidak boleh melebihi total sewa.',
                        'DP_EXCEEDS_RENT',
                        [
                            'sisa_tagihan' => $totalSewa,
                        ]
                    );
                }

                if ($jumlah < $dpMinimum) {
                    return $this->errorResponse(
                        422,
                        'Pembayaran DP ditolak karena jumlahnya kurang dari DP minimum Rp' .
                            number_format($dpMinimum, 0, ',', '.') . '.',
                        'DP_BELOW_MINIMUM',
                        [
                            'dp_minimum' => $dpMinimum,
                            'jumlah_dp' => $jumlah,
                        ]
                    );
                }

                // Perubahan tenggat melalui DP hanya untuk tahunan.
                if (
                    !empty($validated['tenggat_pelunasan']) &&
                    $skema !== 'tahunan'
                ) {
                    return $this->errorResponse(
                        422,
                        'Pengubahan tenggat melalui form DP hanya berlaku untuk sewa tahunan.',
                        'INVALID_DUE_DATE_SCHEME'
                    );
                }

                if (!empty($validated['tenggat_pelunasan'])) {
                    if (
                        $penghunian->tanggal_mulai &&
                        Carbon::parse($validated['tenggat_pelunasan'])->lt(
                            Carbon::parse($penghunian->tanggal_mulai)
                        )
                    ) {
                        return $this->errorResponse(
                            422,
                            'Tenggat pelunasan tidak boleh sebelum tanggal mulai sewa.',
                            'INVALID_DUE_DATE'
                        );
                    }

                    $tenggatManual = $validated['tenggat_pelunasan'];
                }
            }

            // 8. Menghitung total pembayaran terverifikasi sebelumnya.
            $queryTerbayarSebelum = Pembayaran::where(
                'id_penghunian',
                $penghunian->id_penghunian
            )
                ->where('status', 'terverifikasi');

            if ($skema === 'bulanan') {
                $queryTerbayarSebelum->whereDate(
                    'periode_tagihan',
                    $periodeTagihan
                );
            }

            $totalTerbayarSebelum = round(
                (float) $queryTerbayarSebelum->sum('jumlah'),
                2
            );

            $sisaSebelum = max(
                0,
                round($totalSewa - $totalTerbayarSebelum, 2)
            );

            // 9. Validasi cicilan dan pelunasan.
            if ($jenis !== 'dp') {

                if ($sisaSebelum <= 0) {
                    return $this->errorResponse(
                        422,
                        'Tagihan sudah lunas. Tidak dapat menambahkan pembayaran lagi.',
                        'BILL_ALREADY_PAID'
                    );
                }

                if ($jumlah > $sisaSebelum) {
                    return $this->errorResponse(
                        422,
                        'Jumlah pembayaran melebihi sisa tagihan.',
                        'PAYMENT_EXCEEDS_REMAINING',
                        [
                            'sisa_tagihan' => $sisaSebelum,
                        ]
                    );
                }

                if (
                    $jenis === 'cicilan' &&
                    $jumlah >= $sisaSebelum
                ) {
                    return $this->errorResponse(
                        422,
                        'Jika membayar seluruh sisa tagihan, pilih jenis pembayaran pelunasan.',
                        'USE_SETTLEMENT_FOR_FULL_PAYMENT',
                        [
                            'sisa_tagihan' => $sisaSebelum,
                        ]
                    );
                }

                if (
                    $jenis === 'pelunasan' &&
                    round($jumlah, 2) !== round($sisaSebelum, 2)
                ) {
                    return $this->errorResponse(
                        422,
                        'Jumlah pelunasan harus sama dengan sisa tagihan.',
                        'INVALID_SETTLEMENT_AMOUNT',
                        [
                            'sisa_tagihan' => $sisaSebelum,
                        ]
                    );
                }
            }

            // Menerbitkan tagihan terlebih dahulu.
            // Penerbitan bersifat idempoten sehingga tidak membuat duplikat.
            app(TagihanService::class)->terbitkanTagihan($penghunian);

            // 10. Menyimpan pembayaran.
            $pembayaran = Pembayaran::create([
                'id_penghunian' => $penghunian->id_penghunian,
                'jenis_pembayaran' => $jenis,
                'tanggal_bayar' => $validated['tanggal_bayar'] ?? null,
                'periode_tagihan' => $periodeTagihan,
                'jumlah' => $jumlah,
                'metode_pembayaran' => $validated['metode_pembayaran'],
                'bukti_pembayaran' => $validated['bukti_pembayaran'] ?? null,
                'status' => 'terverifikasi',
            ]);

            // Mengalokasikan pembayaran ke tagihan tertua yang belum lunas.
            app(TagihanService::class)->alokasikanPembayaran($pembayaran);

            // Simpan tenggat manual jika dikirim pada pembayaran DP tahunan.
            if ($tenggatManual !== null) {
                $penghunian->update([
                    'tenggat_pelunasan' => $tenggatManual,
                ]);
            }

            // 11. Menghitung ulang total pembayaran.
            $queryTotalTerbayar = Pembayaran::where(
                'id_penghunian',
                $penghunian->id_penghunian
            )
                ->where('status', 'terverifikasi');

            if ($skema === 'bulanan') {
                $queryTotalTerbayar->whereDate(
                    'periode_tagihan',
                    $periodeTagihan
                );
            }

            $totalTerbayar = round(
                (float) $queryTotalTerbayar->sum('jumlah'),
                2
            );

            $sisaTagihan = max(
                0,
                round($totalSewa - $totalTerbayar, 2)
            );

            $statusPembayaran = $sisaTagihan <= 0
                ? 'lunas'
                : 'belum_lunas';

            $tenggatBaruOtomatis = null;

            // 12. Memajukan tenggat jika pembayaran bulanan lunas.
            if (
                $skema === 'bulanan' &&
                $statusPembayaran === 'lunas'
            ) {
                $tenggatBaruOtomatis = app(TenggatSewaService::class)
                    ->majukanJikaLunas(
                        $penghunian,
                        $periodeTagihan,
                        $totalTerbayar
                    );
            }

            // 13. Memperbarui status pembayaran penghunian.
            $penghunian->update([
                'status_pembayaran' => $statusPembayaran,
        ]);
            return response()->json([
                'message' => $jenis === 'dp'
                    ? 'DP berhasil dicatat.'
                    : 'Pembayaran berhasil dicatat.',
                'data' => [
                    'pembayaran' => $pembayaran->fresh()->load([
                        'penghunian.kamar',
                        'penghunian.penghuni',
                    ]),
                    'total_sewa' => $totalSewa,
                    'total_terbayar' => $totalTerbayar,
                    'sisa_tagihan' => $sisaTagihan,
                    'status_pembayaran' => $statusPembayaran,
                    'periode_tagihan' => $periodeTagihan,
                    'tenggat_pelunasan_baru' => $tenggatBaruOtomatis,
                ],
            ], 201);
        });
    }

    /**
     * Memperbarui pembayaran yang belum terverifikasi.
     */
    public function update(Request $request, int $id)
    {
        $pembayaran = Pembayaran::find($id);

        if (!$pembayaran) {
            return $this->errorResponse(
                404,
                'Data pembayaran tidak ditemukan.',
                'NOT_FOUND'
            );
        }

        if ($pembayaran->status === 'terverifikasi') {
            return $this->errorResponse(
                422,
                'Pembayaran yang sudah terverifikasi tidak dapat diubah.',
                'PAYMENT_ALREADY_VERIFIED'
            );
        }

        $validated = $this->validateRequest(
            $request,
            [
                'tanggal_bayar' => [
                    'sometimes',
                    'nullable',
                    'date',
                ],
                'jumlah' => [
                    'sometimes',
                    'numeric',
                    'gt:0',
                ],
                'metode_pembayaran' => [
                    'sometimes',
                    'string',
                    'max:30',
                ],
                'bukti_pembayaran' => [
                    'sometimes',
                    'nullable',
                    'string',
                    'max:255',
                ],
            ],
            [
                'jumlah.gt' =>
                    'Jumlah pembayaran harus lebih besar dari nol.',
            ]
        );

        if ($validated instanceof \Illuminate\Http\JsonResponse) {
            return $validated;
        }

        if (empty($validated)) {
            return $this->errorResponse(
                422,
                'Tidak ada data yang dikirim untuk diperbarui.',
                'VALIDATION_ERROR',
                [
                    'request' => [
                        'Minimal satu field harus dikirim.',
                    ],
                ]
            );
        }

        $pembayaran->update($validated);

        return response()->json([
            'message' => 'Data pembayaran berhasil diperbarui.',
            'data' => $pembayaran->fresh()->load([
                'penghunian.kamar',
                'penghunian.penghuni',
            ]),
        ]);
    }

    /**
     * Mengubah status pembayaran dan menghitung ulang
     * status pembayaran pada penghunian.
     */
    public function updateStatus(Request $request, int $id)
    {
        $validated = $this->validateRequest(
            $request,
            [
                'status' => [
                    'required',
                    'string',
                    Rule::in([
                        'menunggu_verifikasi',
                        'terverifikasi',
                        'ditolak',
                    ]),
                ],
            ],
            [
                'status.required' =>
                    'Status pembayaran wajib diisi.',
                'status.in' =>
                    'Status hanya boleh menunggu_verifikasi, terverifikasi, atau ditolak.',
            ]
        );

        if ($validated instanceof \Illuminate\Http\JsonResponse) {
            return $validated;
        }

        return DB::transaction(function () use ($validated, $id) {

            // Mengambil data awal pembayaran.
            $pembayaranAwal = Pembayaran::find($id);

            if (!$pembayaranAwal) {
                return $this->errorResponse(
                    404,
                    'Data pembayaran tidak ditemukan.',
                    'PAYMENT_NOT_FOUND'
                );
            }

            $penghunianAwal = Penghunian::find(
                $pembayaranAwal->id_penghunian
            );

            if (!$penghunianAwal) {
                return $this->errorResponse(
                    404,
                    'Data penghunian tidak ditemukan.',
                    'OCCUPANCY_NOT_FOUND'
                );
            }

            // Mengunci kamar terlebih dahulu.
            $kamar = Kamar::where(
                'id_kamar',
                $penghunianAwal->id_kamar
            )
                ->lockForUpdate()
                ->first();

            if (!$kamar) {
                return $this->errorResponse(
                    404,
                    'Data kamar tidak ditemukan.',
                    'ROOM_NOT_FOUND'
                );
            }

            // Mengunci penghunian aktif pada kamar.
            $penghunianAktif = Penghunian::where(
                'id_kamar',
                $kamar->id_kamar
            )
                ->where('status', 'aktif')
                ->lockForUpdate()
                ->get();

            // Mengunci penghunian dan pembayaran.
            $penghunian = Penghunian::where(
                'id_penghunian',
                $pembayaranAwal->id_penghunian
            )
                ->lockForUpdate()
                ->first();

            $pembayaran = Pembayaran::where(
                'id_pembayaran',
                $id
            )
                ->lockForUpdate()
                ->first();

            if (!$pembayaran || !$penghunian) {
                return $this->errorResponse(
                    404,
                    'Data pembayaran atau penghunian tidak ditemukan.',
                    'DATA_NOT_FOUND'
                );
            }

            $statusBaru = $validated['status'];
            $statusSebelumnya = $pembayaran->status;

            $totalSewa = round(
                (float) ($penghunian->total_sewa ?? 0),
                2
            );

            $skema = $penghunian->skema_sewa;

            // Menentukan periode tagihan bulanan.
            $periodeTagihan = null;

            if ($skema === 'bulanan') {
                if ($pembayaran->periode_tagihan) {
                    $periodeTagihan = Carbon::parse(
                        $pembayaran->periode_tagihan
                    )->startOfMonth()->toDateString();
                } elseif ($penghunian->tenggat_pelunasan) {
                    $periodeTagihan = Carbon::parse(
                        $penghunian->tenggat_pelunasan
                    )->startOfMonth()->toDateString();
                } elseif ($pembayaran->tanggal_bayar) {
                    $periodeTagihan = Carbon::parse(
                        $pembayaran->tanggal_bayar
                    )->startOfMonth()->toDateString();
                } else {
                    return $this->errorResponse(
                        422,
                        'Periode tagihan pembayaran belum tersedia.',
                        'BILLING_PERIOD_NOT_SET'
                    );
                }
            }

            // Validasi ketika pembayaran akan diverifikasi.
            if ($statusBaru === 'terverifikasi') {

                if (
                    !in_array($skema, ['bulanan', 'tahunan'], true) ||
                    $totalSewa <= 0
                ) {
                    return $this->errorResponse(
                        422,
                        'Skema sewa dan total sewa belum dihitung.',
                        'RENT_SCHEME_NOT_SET'
                    );
                }

                if (
                    $skema === 'bulanan' &&
                    $pembayaran->jenis_pembayaran === 'cicilan'
                ) {
                    return $this->errorResponse(
                        422,
                        'Cicilan hanya tersedia untuk skema tahunan.',
                        'INSTALLMENT_NOT_ALLOWED'
                    );
                }

                // Validasi DP.
                if ($pembayaran->jenis_pembayaran === 'dp') {

                    $dpMinimum = round(
                        (float) ($penghunian->dp_minimum ?? 0),
                        2
                    );

                    $jumlahDp = round(
                        (float) $pembayaran->jumlah,
                        2
                    );

                    if ($dpMinimum <= 0) {
                        return $this->errorResponse(
                            422,
                            'DP minimum belum dihitung.',
                            'DP_MINIMUM_NOT_SET'
                        );
                    }

                    if ($jumlahDp < $dpMinimum) {
                        return $this->errorResponse(
                            422,
                            'DP tidak dapat diverifikasi karena jumlahnya kurang dari DP minimum Rp' .
                                number_format($dpMinimum, 0, ',', '.') . '.',
                            'DP_BELOW_MINIMUM',
                            [
                                'dp_minimum' => $dpMinimum,
                                'jumlah_dp' => $jumlahDp,
                            ]
                        );
                    }

                    // Mencegah DP ganda pada kamar yang sama.
                    $idPenghunianAktif = $penghunianAktif
                        ->pluck('id_penghunian')
                        ->all();

                    $dpLain = Pembayaran::whereIn(
                        'id_penghunian',
                        $idPenghunianAktif
                    )
                        ->where('jenis_pembayaran', 'dp')
                        ->where('status', '!=', 'ditolak')
                        ->where(
                            'id_pembayaran',
                            '!=',
                            $pembayaran->id_pembayaran
                        )
                        ->exists();

                    if ($dpLain) {
                        return $this->errorResponse(
                            422,
                            'DP lain sudah tercatat untuk masa sewa kamar ini.',
                            'DP_ALREADY_EXISTS'
                        );
                    }
                }

                // Menghitung pembayaran terverifikasi lainnya.
                $queryPembayaranLain = Pembayaran::where(
                    'id_penghunian',
                    $penghunian->id_penghunian
                )
                    ->where('status', 'terverifikasi')
                    ->where(
                        'id_pembayaran',
                        '!=',
                        $pembayaran->id_pembayaran
                    );

                if ($skema === 'bulanan') {
                    $queryPembayaranLain->whereDate(
                        'periode_tagihan',
                        $periodeTagihan
                    );
                }

                $totalPembayaranLain = round(
                    (float) $queryPembayaranLain->sum('jumlah'),
                    2
                );

                $sisaSebelum = max(
                    0,
                    round($totalSewa - $totalPembayaranLain, 2)
                );

                $jumlah = round(
                    (float) $pembayaran->jumlah,
                    2
                );

                if ($jumlah > $sisaSebelum) {
                    return $this->errorResponse(
                        422,
                        'Verifikasi pembayaran menyebabkan jumlah pembayaran melebihi sisa tagihan.',
                        'PAYMENT_EXCEEDS_REMAINING',
                        [
                            'sisa_tagihan' => $sisaSebelum,
                        ]
                    );
                }

                if (
                    $pembayaran->jenis_pembayaran === 'pelunasan' &&
                    round($jumlah, 2) !== round($sisaSebelum, 2)
                ) {
                    return $this->errorResponse(
                        422,
                        'Jumlah pelunasan harus sama dengan sisa tagihan.',
                        'INVALID_FINAL_PAYMENT_AMOUNT',
                        [
                            'sisa_tagihan' => $sisaSebelum,
                        ]
                    );
                }

                if (
                    $pembayaran->jenis_pembayaran === 'cicilan' &&
                    $jumlah >= $sisaSebelum
                ) {
                    return $this->errorResponse(
                        422,
                        'Jika membayar seluruh sisa tagihan, pilih jenis pembayaran pelunasan.',
                        'USE_SETTLEMENT_FOR_FULL_PAYMENT',
                        [
                            'sisa_tagihan' => $sisaSebelum,
                        ]
                    );
                }
            }

            // Memperbarui status pembayaran.
            $pembayaran->update([
                'status' => $statusBaru,
            ]);

            $tagihanService = app(TagihanService::class);

            // Jika pembayaran sebelumnya terverifikasi,
            // tetapi sekarang tidak lagi terverifikasi,
            // batalkan seluruh alokasi pembayarannya.
            if (
                $statusSebelumnya === 'terverifikasi' &&
                $statusBaru !== 'terverifikasi'
            ) {
                $tagihanService->batalkanAlokasiPembayaran($pembayaran);
        }
        
        // Jika status berubah menjadi terverifikasi,
        // alokasikan pembayaran ke tagihan tertua yang belum lunas.
        if (
            $statusBaru === 'terverifikasi' &&
            $statusSebelumnya !== 'terverifikasi'
        ) {
            $tagihanService->alokasikanPembayaran($pembayaran);
        }

            // Menghitung ulang total pembayaran terverifikasi.
            $queryTotalTerbayar = Pembayaran::where(
                'id_penghunian',
                $penghunian->id_penghunian
            )
                ->where('status', 'terverifikasi');

            if ($skema === 'bulanan' && $periodeTagihan) {
                $queryTotalTerbayar->whereDate(
                    'periode_tagihan',
                    $periodeTagihan
                );
            }

            $totalTerbayar = round(
                (float) $queryTotalTerbayar->sum('jumlah'),
                2
            );

            $sisaTagihan = max(
                0,
                round($totalSewa - $totalTerbayar, 2)
            );

            $statusPembayaran = (
                $totalSewa > 0 &&
                $sisaTagihan <= 0
            ) ? 'lunas' : 'belum_lunas';

            $tenggatBaruOtomatis = null;

            // Tenggat hanya maju ketika status berubah menjadi terverifikasi.
            if (
                $skema === 'bulanan' &&
                $statusSebelumnya !== 'terverifikasi' &&
                $statusBaru === 'terverifikasi' &&
                $statusPembayaran === 'lunas'
            ) {
                $tenggatBaruOtomatis = app(TenggatSewaService::class)
                    ->majukanJikaLunas(
                        $penghunian,
                        $periodeTagihan,
                        $totalTerbayar
                    );
            }

            // Memperbarui status pembayaran penghunian.
            $penghunian->update([
                'status_pembayaran' => $statusPembayaran,
            ]);
            return response()->json([
                'message' => 'Status pembayaran berhasil diperbarui.',
                'data' => [
                    'pembayaran' => $pembayaran->fresh()->load([
                        'penghunian.kamar',
                        'penghunian.penghuni',
                    ]),
                    'total_sewa' => $totalSewa,
                    'total_terbayar' => $totalTerbayar,
                    'sisa_tagihan' => $sisaTagihan,
                    'status_pembayaran' => $statusPembayaran,
                    'periode_tagihan' => $skema === 'bulanan'
                        ? $periodeTagihan
                        : null,
                    'tenggat_pelunasan_baru' => $tenggatBaruOtomatis,
                ],
            ]);
        });
    }

    /**
     * Daftar pembayaran per kamar.
     *
     * Satu kamar menghasilkan satu baris dan nama yang ditampilkan
     * adalah nama penyewa utama.
     */
    
public function perKamar(Request $request)
{
    $this->normalizeFilterValues($request, [
    'status_tagihan',
    'status_pembayaran',
    'skema_sewa',
    'jenis_tagihan',
    'lantai',
]);

    $validated = $request->validate([
        'page' => ['sometimes', 'integer', 'min:1'],
        'per_page' => ['sometimes', 'regex:/^(all|[1-9][0-9]*)$/i'],
        'tampilkan_semua' => ['sometimes', 'boolean'],

        'status_tagihan' => [
            'sometimes',
            'nullable',
            Rule::in([
                'belum_bayar',
                'belum_lunas',
                'sudah_lunas',
                'terlambat',
            ]),
        ],

        'status_pembayaran' => [
            'sometimes',
            'nullable',
            Rule::in([
                'belum_bayar',
                'belum_lunas',
                'sudah_lunas',
        ]),
    ],

        'skema_sewa' => [
            'sometimes',
            'nullable',
            Rule::in(['bulanan', 'tahunan']),
        ],

        'jenis_tagihan' => [
            'sometimes',
            'nullable',
            Rule::in(['bulanan', 'tahunan']),
    ],

        'lantai' => [
            'sometimes',
            'nullable',
            Rule::in(['1', '2']),
        ],
    ]);

    // Ambil penghunian aktif dan relasinya dalam query terpisah yang tetap
    // dibatasi jumlahnya oleh eager loading.
    $penghunianAktif = Penghunian::query()
    ->select([
        'id_penghunian',
        'id_kamar',
        'id_penghuni',
        'status',
        'penyewa_utama',
        'skema_sewa',
        'total_sewa',
    ])
    ->with([
        'kamar:id_kamar,no_kamar,lantai',
        'penghuni:id_penghuni,nama_penghuni',
    ])
    ->where('status', 'aktif')
    ->orderBy('id_kamar')
    ->orderBy('id_penghunian')
    ->get();

    $idPenghunianAktif = $penghunianAktif
        ->pluck('id_penghunian')
        ->unique()
        ->values();

    // Ambil seluruh tagihan untuk penghunian aktif sekaligus.
    // Sebelumnya query tagihan dijalankan 1-2 kali untuk setiap kamar.
    $tagihanByPenghunian = $idPenghunianAktif->isEmpty()
    ? collect()
    : Tagihan::query()
        ->select([
            'id_tagihan',
            'id_penghunian',
            'jenis_tagihan',
            'periode',
            'jatuh_tempo',
            'jumlah_tagihan',
            'jumlah_terbayar',
            'sisa_tagihan',
        ])
        ->whereIn('id_penghunian', $idPenghunianAktif)
        ->orderBy('jatuh_tempo')
        ->orderBy('id_tagihan')
        ->get()
        ->groupBy('id_penghunian');

    // Ambil daftar penghunian yang sudah memiliki DP sekaligus.
    // Status ditolak tetap tidak dianggap sebagai DP yang sudah tercatat,
    // sama seperti perilaku endpoint sebelumnya.
    $penghunianDenganDp = $idPenghunianAktif->isEmpty()
        ? collect()
        : Pembayaran::query()
            ->whereIn('id_penghunian', $idPenghunianAktif)
            ->where('jenis_pembayaran', 'dp')
            ->where('status', '!=', 'ditolak')
            ->distinct()
            ->pluck('id_penghunian');

    $rows = $penghunianAktif
        ->groupBy('id_kamar')
        ->map(function ($daftar) use (
            $tagihanByPenghunian,
            $penghunianDenganDp
        ) {

            $penghunianPertama = $daftar->first();
            $kamar = $penghunianPertama->kamar;

            if (!$kamar) {
                return null;
            }

            // Tentukan penyewa utama.
            $utamaList = $daftar->filter(
                fn ($item) => (bool) $item->penyewa_utama
            );

            // Gunakan penyewa utama hanya jika tepat satu orang.
            if ($utamaList->count() === 1) {
                $utama = $utamaList->first();
            } elseif (
                $utamaList->count() === 0 &&
                $daftar->count() === 1
            ) {
                // Kompatibilitas untuk kamar dengan satu penghuni.
                $utama = $daftar->first();
        
            } else {
                // Jangan memilih penyewa utama secara acak.
                return [
                    'id_kamar' => $kamar->id_kamar,
                    'no_kamar' => $kamar->no_kamar,
                    'lantai' => $kamar->lantai,
                    'penyewa_utama' => null,
                    'id_penghunian' => null,
                    'jumlah_penghuni_aktif' => $daftar->count(),
                    'jenis_tagihan' => null,
                    'skema_sewa' => null,
                    'periode' => '-',
                    'jatuh_tempo' => null,
                    'jumlah_tagihan' => null,
                    'jumlah_terbayar' => null,
                    'sisa_tagihan' => null,
                    'status_tagihan' => null,
                    'id_tagihan' => null,
                    'aksi_pembayaran' => 'tidak_ada',
                    'riwayat_url' => '/api/pembayaran/kamar/'
                        . $kamar->id_kamar . '/riwayat',
                ];
            }

            // Periksa apakah skema sewa sudah dipilih.
            $skemaTersedia = in_array(
                $utama->skema_sewa,
                ['bulanan', 'tahunan'],
                true
            );

            $tagihan = null;

            if ($skemaTersedia) {
                $daftarTagihan = $tagihanByPenghunian->get(
                    $utama->id_penghunian,
                    collect()
                );

                // Daftar sudah diurutkan dari jatuh tempo terlama.
                // Ambil tagihan tertua yang masih memiliki sisa.
                $tagihan = $daftarTagihan->first(
                    fn ($item) => (float) $item->sisa_tagihan > 0
                );

                // Jika semuanya lunas, gunakan tagihan terakhir.
                if (!$tagihan) {
                    $tagihan = $daftarTagihan->last();
                }
            }

            // Nominal tagihan.
            $jumlahTagihan = $skemaTersedia
                ? (float) (
                    $tagihan?->jumlah_tagihan
                    ?? $utama->total_sewa
                    ?? 0
                )
                : null;

            $jumlahTerbayar = $skemaTersedia
                ? (float) ($tagihan?->jumlah_terbayar ?? 0)
                : null;

            $sisaTagihan = $skemaTersedia
                ? (float) (
                    $tagihan?->sisa_tagihan
                    ?? $jumlahTagihan
                )
                : null;


            // Tentukan status tagihan berdasarkan prioritas.
            if (!$skemaTersedia || !$tagihan) {
                // Belum ada skema atau tenggat/tagihan.
                $status = null;

            } elseif ($sisaTagihan <= 0) {
                // Prioritas 1: Tagihan sudah lunas.
                $status = 'sudah_lunas';

            } elseif (
                $tagihan->jatuh_tempo &&
                Carbon::today('Asia/Jakarta')->gt(
                    Carbon::parse(
                        $tagihan->jatuh_tempo,
                        'Asia/Jakarta'
                    )->startOfDay()
                )
            ) {
                // Prioritas 2: Belum lunas dan hari ini melewati tenggat.
                $status = 'terlambat';

            } elseif ($jumlahTerbayar > 0) {
                // Prioritas 4: Sudah membayar sebagian.
                $status = 'belum_lunas';

            } else {
                // Prioritas 3: Belum ada pembayaran.
                $status = 'belum_bayar';
            }


            // Tentukan jatuh tempo.
            $jatuhTempo = $tagihan?->jatuh_tempo;

            // Untuk bulanan yang sudah lunas, gunakan tenggat berikutnya.
            // Untuk bulanan yang sudah lunas,
            // tampilkan tenggat tagihan berikutnya.
            if (
                $status === 'sudah_lunas' &&
                $utama->skema_sewa === 'bulanan' &&
                $tagihan
            ) {
                $tanggalTerakhir = Carbon::parse(
                    $tagihan->jatuh_tempo
                );

                $bulanBerikutnya = $tanggalTerakhir
                    ->copy()
                    ->startOfMonth()
                    ->addMonthNoOverflow();

                $hariPatokan = $tanggalTerakhir->day;

                $jatuhTempo = $bulanBerikutnya
                    ->day(min(
                        $hariPatokan,
                        $bulanBerikutnya->daysInMonth
                    ))
                    ->toDateString();
            }

            // Untuk tahunan yang sudah lunas, tidak ada tenggat berikutnya.
            if (
                $status === 'sudah_lunas' &&
                $utama->skema_sewa === 'tahunan'
            ) {
                $jatuhTempo = null;
            }

            // Periksa apakah DP sudah tercatat.
            $sudahAdaDp = $penghunianDenganDp->contains(
                $utama->id_penghunian
            );

            // Tentukan aksi pembayaran.
            if (!$skemaTersedia) {
                $aksi = 'tidak_ada';
            } elseif ($status === 'sudah_lunas') {
                $aksi = 'tidak_ada';
            } elseif ($sudahAdaDp) {
                $aksi = 'bayar';
            } else {
                $aksi = 'catat_dp';
            }

            return [
                'id_kamar' => $kamar->id_kamar,
                'no_kamar' => $kamar->no_kamar,
                'lantai' => $kamar->lantai,

                'penyewa_utama' => [
                    'id_penghuni' => $utama->id_penghuni,
                    'nama_penghuni' =>
                        $utama->penghuni?->nama_penghuni ?? '-',
                ],

                'id_penghunian' => $utama->id_penghunian,
                'jumlah_penghuni_aktif' => $daftar->count(),
                'jenis_tagihan' => $utama->skema_sewa,

                'periode' => (
                    $tagihan &&
                    $tagihan->jenis_tagihan === 'bulanan' &&
                    $tagihan->periode
                )
                    ? Carbon::parse($tagihan->periode)
                        ->translatedFormat('F Y')
                    : '-',

                'jatuh_tempo' => $jatuhTempo
                    ? Carbon::parse($jatuhTempo)->toDateString()
                    : null,

                'jumlah_tagihan' => $jumlahTagihan,
                'jumlah_terbayar' => $jumlahTerbayar,
                'sisa_tagihan' => $sisaTagihan,

                'status_pembayaran' => $status,
                'status_tagihan' => $status,

                'id_tagihan' => $tagihan?->id_tagihan,
                'aksi_pembayaran' => $aksi,

                'riwayat_url' => '/api/pembayaran/kamar/'
                    . $kamar->id_kamar . '/riwayat',
            ];
        })
        ->filter()
        ->values();

        // Filter jenis tagihan berdasarkan parameter jenis_tagihan.
        // Parameter skema_sewa tetap didukung untuk kompatibilitas.
        $jenisTagihan = $validated['jenis_tagihan']
            ?? $validated['skema_sewa']
            ?? null;

        if ($jenisTagihan !== null) {
            $rows = $rows
                ->where('jenis_tagihan', $jenisTagihan)
                ->values();
        }

    // Filter status tagihan.
    // Menerima parameter status_tagihan maupun status_pembayaran.
    $statusFilter = $validated['status_pembayaran']
        ?? $validated['status_tagihan']
        ?? null;

    if ($statusFilter !== null && $statusFilter !== '') {
        $rows = $rows
            ->where('status_tagihan', $statusFilter)
            ->values();
    }

    // Filter lantai; field lantai sudah ikut disertakan pada setiap row.
    if (!empty($validated['lantai'])) {
        $rows = $rows
            ->where('lantai', (int) $validated['lantai'])
            ->values();
    }

    // Pagination dan opsi tampilkan semua.
    $total = $rows->count();
    $showAll = $request->boolean('tampilkan_semua')
        || strtolower((string) $request->input('per_page')) === 'all';

    if ($showAll) {
        $data = $rows->values();

        $meta = [
            'current_page' => 1,
            'per_page' => 'all',
            'total' => $total,
            'last_page' => 1,
            'from' => $total > 0 ? 1 : null,
            'to' => $total > 0 ? $total : null,
            'show_all' => true,
        ];
    } else {
        $perPage = min(100, max(1, (int) $request->input('per_page', 10)));
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($lastPage, max(1, (int) $request->input('page', 1)));

        $data = $rows
            ->slice(($page - 1) * $perPage, $perPage)
        ->values();

    $meta = [
        'current_page' => $page,
        'per_page' => $perPage,
        'total' => $total,
        'last_page' => $lastPage,
        'from' => $total > 0 ? (($page - 1) * $perPage) + 1 : null,
        'to' => $total > 0 ? min($page * $perPage, $total) : null,
        'show_all' => false,
    ];
}

    return response()->json([
        'message' => $data->isEmpty()
            ? 'Belum ada kamar berpenghuni.'
            : 'Daftar tagihan per kamar berhasil diambil.',
        'data' => $data,
        'meta' => $meta,
    ]);
}
private function riwayatPembayaranQuery(
    Request $request,
    ?int $idKamar = null
) {
    $this->normalizeFilterValues($request, [
    'periode',
    'skema_sewa',
    'lantai',
    'jenis_tagihan',
]);

    $validated = $request->validate([
        'periode' => [
            'sometimes',
            'nullable',
            Rule::in([
                'bulan_ini',
                'bulan_lalu',
                '6_bulan_lalu',
                'tahun_ini',
                'tahun_lalu',
                '2_tahun_lalu',
            ]),
        ],

        'skema_sewa' => [
            'sometimes',
            'nullable',
            Rule::in(['bulanan', 'tahunan']),
        ],

        'lantai' => [
            'sometimes',
            'nullable',
            Rule::in(['1', '2']),
        ],
    ]);

    $query = Pembayaran::query()
    ->select([
        'id_pembayaran',
        'id_penghunian',
        'jenis_pembayaran',
        'tanggal_bayar',
        'periode_tagihan',
        'jumlah',
        'metode_pembayaran',
        'status',
        'created_at',
    ])
    ->with([
        'penghunian:id_penghunian,id_penghuni,id_kamar',
        'penghunian.penghuni:id_penghuni,nama_penghuni',
        'penghunian.kamar:id_kamar,no_kamar,lantai',
        'alokasiTagihan:id_alokasi,id_pembayaran,id_tagihan,jumlah_dialokasikan',
        'alokasiTagihan.tagihan:id_tagihan,periode',
    ]);

    if ($idKamar !== null) {
        $query->whereHas('penghunian', function ($q) use ($idKamar) {
            $q->where('id_kamar', $idKamar);
        });
    }

    if (!empty($validated['skema_sewa'])) {
    $query->whereHas('penghunian', function ($q) use ($validated) {
        $q->where('skema_sewa', $validated['skema_sewa']);
    });

    if ($request->filled('jenis_tagihan')) {
    $jenisTagihan = strtolower((string) $request->input('jenis_tagihan'));

    $query->whereHas('alokasiTagihan.tagihan', function ($q) use ($jenisTagihan) {
        $q->where('jenis_tagihan', $jenisTagihan);
    })->with([
        'alokasiTagihan' => function ($q) use ($jenisTagihan) {
            $q->whereHas('tagihan', function ($tagihanQuery) use ($jenisTagihan) {
                $tagihanQuery->where('jenis_tagihan', $jenisTagihan);
            })->with('tagihan');
        },
    ]);
}

if (!empty($validated['periode'])) {
    $today = Carbon::today();
    $awal = null;
    $akhir = null;

    switch ($validated['periode']) {
        case 'bulan_ini':
            $awal = $today->copy()->startOfMonth()->toDateString();
            $akhir = $today->copy()->endOfMonth()->toDateString();
            break;

        case 'bulan_lalu':
            $bulanLalu = $today->copy()->subMonthNoOverflow();
            $awal = $bulanLalu->copy()->startOfMonth()->toDateString();
            $akhir = $bulanLalu->copy()->endOfMonth()->toDateString();
            break;

        case '6_bulan_lalu':
            $tanggal = $today->copy()->subMonthsNoOverflow(6);
            $awal = $tanggal->copy()->startOfMonth()->toDateString();
            $akhir = $tanggal->copy()->endOfMonth()->toDateString();
            break;

        case 'tahun_ini':
            $awal = $today->copy()->startOfYear()->toDateString();
            $akhir = $today->copy()->endOfYear()->toDateString();
            break;

        case 'tahun_lalu':
            $tahunLalu = $today->copy()->subYear();
            $awal = $tahunLalu->copy()->startOfYear()->toDateString();
            $akhir = $tahunLalu->copy()->endOfYear()->toDateString();
            break;

        case '2_tahun_lalu':
            $duaTahunLalu = $today->copy()->subYears(2);
            $awal = $duaTahunLalu->copy()->startOfYear()->toDateString();
            $akhir = $duaTahunLalu->copy()->endOfYear()->toDateString();
            break;
    }

    if ($awal && $akhir) {
        $query->whereBetween('tanggal_bayar', [$awal, $akhir]);
    }
    
    }
}

    return $query;
}

    /**
     * Riwayat pembayaran satu kamar.
     * Termasuk penghunian lama dan seluruh penghuni kamar.
     */
    
public function riwayatPerKamar(Request $request, int $id_kamar)
{
    $validated = $this->validateRequest(
        $request,
        [
            'jenis_tagihan' => [
                'sometimes',
                'required',
                Rule::in(['bulanan', 'tahunan']),
            ],
        ],
        [
            'jenis_tagihan.in' =>
                'Jenis tagihan hanya boleh bulanan atau tahunan.',
        ]
    );

    if ($validated instanceof \Illuminate\Http\JsonResponse) {
        return $validated;
    }

    // Validasi ID kamar.
    if ($id_kamar < 1) {
        return $this->errorResponse(
            422,
            'ID kamar minimal 1.',
            'VALIDATION_ERROR',
            [
                'id_kamar' => [
                    'ID kamar harus berupa bilangan bulat minimal 1.',
                ],
            ]
        );
    }

    $kamar = Kamar::find($id_kamar);

    if (!$kamar) {
        return $this->errorResponse(
            404,
            'Kamar tidak ditemukan.',
            'NOT_FOUND'
        );
    }

    // Ambil seluruh masa penghunian kamar.
    $penghunianKamar = Penghunian::with('penghuni')
        ->where('id_kamar', $id_kamar)
        ->get();

    $idPenghunian = $penghunianKamar
        ->pluck('id_penghunian')
        ->all();

    // Tentukan penyewa utama yang masih aktif.
    $utama = $penghunianKamar
        ->where('status', 'aktif')
        ->firstWhere('penyewa_utama', true);

    // Jika tidak ada penanda utama, gunakan penghuni aktif
    // apabila hanya ada satu orang.
    if (!$utama) {
        $penghuniAktif = $penghunianKamar
            ->where('status', 'aktif');

        if ($penghuniAktif->count() === 1) {
            $utama = $penghuniAktif->first();
        }
    }

    // Ambil seluruh transaksi dari seluruh masa penghunian kamar.
    $pembayaran = Pembayaran::with([
        'penghunian.penghuni',
    ])
        ->whereIn('id_penghunian', $idPenghunian)
        ->orderByDesc('tanggal_bayar')
        ->orderByDesc('id_pembayaran')
        ->get();

    // Ambil semua alokasi sekaligus untuk menghindari N+1 query.
    $idPembayaran = $pembayaran
        ->pluck('id_pembayaran')
        ->all();

    $alokasiPerPembayaran = AlokasiPembayaran::with('tagihan')
        ->whereIn('id_pembayaran', $idPembayaran)
        ->get()
        ->groupBy('id_pembayaran');

    $dataPembayaran = $pembayaran->map(function ($item) use (
        $alokasiPerPembayaran,
        $kamar
    ) {
        $alokasi = $alokasiPerPembayaran->get(
            $item->id_pembayaran,
            collect()
        );

        $daftarAlokasi = $alokasi->map(function ($itemAlokasi) {
            $tagihan = $itemAlokasi->tagihan;

            return [
                'id_tagihan' => $tagihan?->id_tagihan,

                'periode' => $tagihan?->periode
                    ? Carbon::parse($tagihan->periode)->toDateString()
                    : 'Tahunan',

                'jumlah_dialokasikan' =>
                    (float) $itemAlokasi->jumlah_dialokasikan,
            ];
        })->values();

        // Periode transaksi hanya diisi jika tepat satu
        // alokasi tagihan memiliki periode yang jelas.
        $periodeAlokasi = $alokasi
            ->map(function ($itemAlokasi) {
                return $itemAlokasi->tagihan?->periode
                    ? Carbon::parse(
                        $itemAlokasi->tagihan->periode
                    )->toDateString()
                    : null;
            })
            ->filter()
            ->unique()
            ->values();

        $periode = $alokasi->count() === 1 &&
            $periodeAlokasi->count() === 1
                ? $periodeAlokasi->first()
                : null;

        $penghunian = $item->penghunian;

        return [
            'id_pembayaran' => $item->id_pembayaran,
            'id_penghunian' => $item->id_penghunian,

            'nama_penghuni' =>
                $penghunian?->penghuni?->nama_penghuni ?? '-',

            'no_kamar' => $kamar->no_kamar,

            'periode' => $periode,

            'jumlah_dibayar' => (float) $item->jumlah,

            'tanggal_bayar' => $item->tanggal_bayar
                ? Carbon::parse($item->tanggal_bayar)->toDateString()
                : $item->created_at?->toDateString(),

            'metode_pembayaran' =>
                $item->metode_pembayaran ?? '-',

            'alokasi_tagihan' => $daftarAlokasi,
        ];
    })->values();

    return response()->json([
        'message' => $dataPembayaran->isEmpty()
            ? 'Belum ada pembayaran.'
            : 'Riwayat pembayaran kamar berhasil diambil.',

        'data' => [
            'id_kamar' => $kamar->id_kamar,
            'no_kamar' => $kamar->no_kamar,

            'penyewa_utama' =>
                $utama?->penghuni?->nama_penghuni,

            'pembayaran' => $dataPembayaran,
        ],
    ]);
}

    public function riwayat(Request $request)
    {
        $this->normalizeFilterValues($request, [
            'jenis_tagihan',
            'periode',
            'skema_sewa',
            'lantai',
]);
    
    $validated = $request->validate([
    'jenis_tagihan' => [
        'sometimes',
        'nullable',
        Rule::in(['bulanan', 'tahunan']),
    ],
]);
    

    $request->validate([
        'page' => ['sometimes', 'integer', 'min:1'],
        'per_page' => ['sometimes', 'regex:/^(all|[1-9][0-9]*)$/i'],
        'tampilkan_semua' => ['sometimes', 'boolean'],
    ]);

    $query = $this->riwayatPembayaranQuery($request);

    // Urutkan pembayaran terbaru terlebih dahulu.
    $query->orderByDesc('tanggal_bayar')
        ->orderByDesc('id_pembayaran');

    $showAll = $request->boolean('tampilkan_semua')
        || strtolower((string) $request->input('per_page')) === 'all';

    if ($showAll) {
        $pembayaran = $query->get();
        $total = $pembayaran->count();

        $meta = [
            'current_page' => 1,
            'per_page' => 'all',
            'total' => $total,
            'last_page' => 1,
            'from' => $total > 0 ? 1 : null,
            'to' => $total > 0 ? $total : null,
            'show_all' => true,
        ];
    } else {
        $perPage = min(100, max(1, (int) $request->input('per_page', 10)));
        $paginator = $query->paginate(
            $perPage,
            ['*'],
            'page',
            max(1, (int) $request->input('page', 1))
        );

        $pembayaran = collect($paginator->items());

        $meta = [
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => max(1, $paginator->lastPage()),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
            'show_all' => false,
        ];
    }

    $data = $this->formatRiwayatPembayaran($pembayaran);

    return response()->json([
        'message' => $data->isEmpty()
            ? 'Belum ada pembayaran.'
            : 'Riwayat pembayaran berhasil diambil.',
        'data' => $data,
        'meta' => $meta,
    ]);
}

    private function formatRiwayatPembayaran(Collection $pembayaran): Collection
{
    return $pembayaran->map(function ($item) {
        $penghunian = $item->penghunian;
        $penghuni = $penghunian?->penghuni;
        $kamar = $penghunian?->kamar;

        $alokasi = $item->alokasiTagihan ?? collect();

        $daftarAlokasi = $alokasi->map(function ($itemAlokasi) {
            $tagihan = $itemAlokasi->tagihan;

            return [
                'id_tagihan' => $tagihan?->id_tagihan,
                'periode' => $tagihan?->periode
                    ? Carbon::parse($tagihan->periode)->toDateString()
                    : 'Tahunan',
                'jumlah_dialokasikan' =>
                    (float) $itemAlokasi->jumlah_dialokasikan,
            ];
        })->values();

        $periodeAlokasi = $alokasi
            ->map(fn ($itemAlokasi) => $itemAlokasi->tagihan?->periode)
            ->filter()
            ->map(fn ($periode) => Carbon::parse($periode)->toDateString())
            ->unique()
            ->values();

        $periode = $alokasi->count() === 1 && $periodeAlokasi->count() === 1
            ? $periodeAlokasi->first()
            : ($item->periode_tagihan
                ? Carbon::parse($item->periode_tagihan)->toDateString()
                : null);

        return [
            'id_pembayaran' => $item->id_pembayaran,
            'id_penghunian' => $item->id_penghunian,
            'nama_penghuni' => $penghuni?->nama_penghuni ?? '-',
            'no_kamar' => $kamar?->no_kamar ?? '-',
            'lantai' => $kamar?->lantai,
            'jenis_pembayaran' => $item->jenis_pembayaran,
            'periode' => $periode,
            'jumlah_dibayar' => (float) $item->jumlah,
            'tanggal_bayar' => $item->tanggal_bayar
                ? Carbon::parse($item->tanggal_bayar)->toDateString()
                : $item->created_at?->toDateString(),
            'metode_pembayaran' => $item->metode_pembayaran ?? '-',
            'status' => $item->status,
            'alokasi_tagihan' => $daftarAlokasi,
        ];
    })->values();
}

}