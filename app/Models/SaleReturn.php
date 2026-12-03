<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class SaleReturn extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $guarded = [];

    public function distributor()
    {
        return $this->belongsTo(Distributor::class, 'party_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'party_id');
    }

    public function localSale()
    {
        return $this->belongsTo(LocalSale::class, 'invoice_number', 'invoice_number');
    }

    public function journalVoucher()
    {
        return $this->hasOne(JournalVoucher::class, 'reference_id')
            ->where('reference_type', 'sale_return');
    }
}
