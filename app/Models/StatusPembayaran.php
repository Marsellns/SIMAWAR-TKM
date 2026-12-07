<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class StatusPembayaran extends Model
{
    use HasFactory;
    use LogsActivity;

    /** Audit trail: koreksi manual Status Pembayaran PLN. */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logExcept(['update_by'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected $table = 'status_pembayaran';

    protected $fillable = [
        'is_operational', 'listrik_pln_id', 'id_pelanggan', 'bulan', 'tahun', 'harga', 'remark', 'update_by', 'tanggal',
    ];

    protected $casts = [
        'bulan' => 'integer',
        'tahun' => 'integer',
        'harga' => 'decimal:2',
        'tanggal' => 'date',
    ];

    public function listrikPln()
    {
        return $this->belongsTo(ListrikPln::class, 'listrik_pln_id');
    }
}