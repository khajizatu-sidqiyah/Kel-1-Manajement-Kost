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

    protected $fillable = [
        'id_kost',
        'no_kamar',
        'lantai',
        'tipe_kamar',
        'harga',
        'harga_tahunan',
        'harga_tahunan_1_orang',
        'harga_tahunan_2_orang',
        'status',
    ];
}