<?php

namespace Modules\NsMultiStore\Models;

use App\Models\NsModel;
use Carbon\Carbon;

/**
 * @property int      $id
 * @property int      $store_id
 * @property string   $key
 * @property string   $value
 * @property Carbon   $created_at
 * @property Carbon   $updated_at
 */
class StoreOption extends NsModel
{
    protected $table = 'nsmultistore_store_options';

    protected $fillable = [
        'store_id',
        'key',
        'value',
    ];

    public function store()
    {
        return $this->belongsTo( Store::class, 'store_id' );
    }
}
