<?php

namespace App\Models;

use App\Classes\Model;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\Auth;
use Modules\NsMultiStore\Services\StoreService;

/**
 * @property int    $id
 * @property string $uuid
 * @property int    $author_id
 * @property int    $scale_range_id
 * @property bool   $displays_on_pos
 * @property string $description
 * @property Carbon $updated_at
 */
class ProductCategory extends NsModel
{
    use HasFactory;

    /**
     * Default the store owner when a creation path did not set it explicitly.
     * filterPostInputs() already sets store_id (including null for platform
     * admins and CLI), so an existing attribute is never overwritten here.
     */
    protected static function booted(): void
    {
        static::creating( function ( self $category ): void {
            if ( array_key_exists( 'store_id', $category->getAttributes() ) ) {
                return;
            }

            $storeService = app( StoreService::class );
            $user = Auth::user();

            if ( $storeService->currentUserIsSuperAdmin() ) {
                $category->store_id = null;

                return;
            }

            if ( $user instanceof User ) {
                $currentStoreId = app()->bound( 'current_store_id' ) ? app( 'current_store_id' ) : null;

                if ( $currentStoreId === null ) {
                    throw new \Exception( __( '无法识别当前店铺上下文，请刷新页面后重新选择店铺。' ) );
                }

                $category->store_id = $currentStoreId;

                return;
            }

            if ( app()->runningInConsole() ) {
                $category->store_id = null;

                return;
            }

            throw new \Exception( __( '无法识别当前店铺上下文，请刷新页面后重新选择店铺。' ) );
        } );
    }

    protected $guarded = [];

    protected $table = 'nexopos_' . 'products_categories';

    public function setDependencies()
    {
        return [
            Product::class => Model::dependant(
                local_name: 'name',
                local_index: 'id',
                foreign_name: 'name',
                foreign_index: 'category_id',
            ),
            self::class => Model::dependant(
                local_name: 'name',
                local_index: 'id',
                foreign_name: 'name',
                foreign_index: 'parent_id',
            ),
        ];
    }

    public function scopeDisplayOnPOS( $query, $attribute = true )
    {
        return $query->where( 'displays_on_pos', $attribute );
    }

    /**
     * Limit a query to categories visible in the current context:
     * - every authenticated user sees public categories plus the current store;
     * - a platform super admin without a selected store sees every category;
     * - non-admins without store context see nothing (fail closed);
     * - CLI/queue jobs see only platform public categories.
     */
    public function scopeVisibleToCurrentStore( $query )
    {
        $column = $this->qualifyColumn( 'store_id' );
        $user = Auth::user();

        if ( $user instanceof User ) {
            $currentStoreId = app()->bound( 'current_store_id' ) ? app( 'current_store_id' ) : null;

            if ( $currentStoreId === null ) {
                if ( ns()->allowedTo( 'nexopos.read.categories' ) && app( StoreService::class )->currentUserIsSuperAdmin() ) {
                    return $query;
                }

                return $query->whereRaw( '1 = 0' );
            }

            return $query->where( function ( $builder ) use ( $column, $currentStoreId ) {
                $builder->whereNull( $column )
                    ->orWhere( $column, $currentStoreId );
            } );
        }

        if ( app()->runningInConsole() ) {
            return $query->whereNull( $column );
        }

        return $query->whereRaw( '1 = 0' );
    }

    public function products()
    {
        return $this->hasMany( Product::class, 'category_id' );
    }

    /**
     * Get the scale range associated with this category
     */
    public function scaleRange()
    {
        return $this->belongsTo( ScaleRange::class, 'scale_range_id' );
    }

    /**
     * create relation to the
     * user model
     */
    public function author()
    {
        return $this->belongsTo( User::class );
    }

    /**
     * get category sub categories
     */
    public function subCategories()
    {
        return $this->hasMany( self::class, 'parent_id' )->visibleToCurrentStore();
    }
}
