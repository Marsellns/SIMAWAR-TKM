<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class PoVarcost extends Model
{
    use HasFactory;
    use LogsActivity;

    /** Audit trail: nilai lama & baru tiap perubahan PO Varcost. */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logExcept(['update_by', 'update_at'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public const EXPENSE_TYPES = ['Capex', 'Opex'];

    protected $table = 'po_varcost';

    public $timestamps = false;

    protected $fillable = [
        'po_number',
        'expense_type',
        'description',
        'gr_status',
        'po_year',
        'delivery_date',
        'update_by',
        'update_at',
    ];

    protected function casts(): array
    {
        return [
            'po_year' => 'integer',
            'delivery_date' => 'date',
            'update_at' => 'datetime',
        ];
    }
}
