<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Kamar extends Model
{
    protected $table = 'kamar';

    protected $primaryKey = 'id_kamar';

    public function kos()
    {
        return $this->belongsTo(Kos::class, 'id_kost', 'id_kost');
    }

    /**
     * Penghunian yang masih aktif pada kamar ini.
     * Dipakai untuk memuat penghuni aktif sekaligus pada halaman Denah/Dashboard.
     */
    public function penghunianAktif()
    {
        return $this->hasMany(
            Penghunian::class,
            'id_kamar',
            'id_kamar'
        )->where('status', 'aktif');
    }

    protected $fillable = [
        'no_kamar',
        'tipe_kamar',
        'harga',
        'harga_tahunan',
        'harga_tahunan_1_orang',
        'harga_tahunan_2_orang',
        'status',
        'id_kost',
        'lantai',
    ];
}