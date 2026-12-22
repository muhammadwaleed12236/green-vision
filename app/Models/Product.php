<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $guarded = [];

    public static function generateItemcodeNo()
    {
        $prefix = 'COD-';
        $lastcode = self::withTrashed()->orderBy('id', 'desc')->first();
        $lastNumber = $lastcode ? (int) substr($lastcode->item_code, strlen($prefix)) : 0;
        $newNumber = str_pad($lastNumber + 1, 3, '0', STR_PAD_LEFT);

        // Return the new invoice number
        return $prefix.$newNumber;
    }

    public function stockOuts()
    {
        return $this->hasMany(StockOut::class, 'product_id');
    }

    /**
     * Add stock quantity and update wholesale_price using weighted average.
     */
    public function applyStockWithWeightedAverage(float $qty, float $rate, bool $save = true): void
    {
        $oldStock = (float) ($this->initial_stock ?? 0);
        $oldPrice = (float) ($this->wholesale_price ?? 0);

        if ($qty > 0) {
            if ($oldStock > 0 && $oldPrice > 0) {
                $avgPrice = (($oldStock * $oldPrice) + ($qty * $rate)) / ($oldStock + $qty);
                $this->wholesale_price = round($avgPrice, 2);
            } else {
                $this->wholesale_price = round($rate, 2);
            }

            $this->initial_stock = round($oldStock + $qty, 2);
        } elseif ($oldStock <= 0 && $rate > 0) {
            $this->wholesale_price = round($rate, 2);
        }

        if ($save) {
            $this->save();
        }
    }

    /**
     * Reverse a previously applied stock quantity and rate contribution.
     */
    public function reverseStockFromWeightedAverage(float $qty, float $rate, bool $save = true): void
    {
        $currentStock = (float) ($this->initial_stock ?? 0);
        $currentPrice = (float) ($this->wholesale_price ?? 0);
        $remainingStock = max(0, $currentStock - $qty);

        if ($qty > 0 && $remainingStock > 0 && $rate > 0) {
            $remainingValue = ($currentStock * $currentPrice) - ($qty * $rate);
            if ($remainingValue > 0) {
                $this->wholesale_price = round($remainingValue / $remainingStock, 2);
            }
        }

        $this->initial_stock = round($remainingStock, 2);

        if ($save) {
            $this->save();
        }
    }
}