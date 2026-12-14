<?php

namespace App\Models;

use App\Casts\FloatConvertCasting;

class ProductSalesStats extends NsModel
{
    protected $table = 'nexopos_product_sales_stats';

    protected $guarded = [];

    protected $casts = [
        'product_id' => 'integer',
        'store_id' => 'integer',
        'total_sold' => 'integer',
        'total_sales' => FloatConvertCasting::class,
    ];
}
