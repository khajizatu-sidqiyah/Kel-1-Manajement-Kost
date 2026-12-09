
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('penghunian', function (Blueprint $table) {
            $table->index(
                ['status', 'id_kamar'],
                'penghunian_status_kamar_idx'
            );
        });

        Schema::table('pembayaran', function (Blueprint $table) {
            $table->index(
                ['id_penghunian', 'jenis_pembayaran', 'status'],
                'pembayaran_penghunian_jenis_status_idx'
            );

            $table->index(
                ['tanggal_bayar', 'id_pembayaran'],
                'pembayaran_tanggal_id_idx'
            );
        });

        Schema::table('alokasi_pembayaran', function (Blueprint $table) {
            $table->index(
                ['id_pembayaran', 'id_tagihan'],
                'alokasi_pembayaran_pembayaran_tagihan_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('alokasi_pembayaran', function (Blueprint $table) {
            $table->dropIndex(
                'alokasi_pembayaran_pembayaran_tagihan_idx'
            );
        });

        Schema::table('pembayaran', function (Blueprint $table) {
            $table->dropIndex('pembayaran_tanggal_id_idx');

            $table->dropIndex(
                'pembayaran_penghunian_jenis_status_idx'
            );
        });

        Schema::table('penghunian', function (Blueprint $table) {
            $table->dropIndex('penghunian_status_kamar_idx');
        });
    }
};
