<?php

use App\Models\Permission;

if ( defined( 'NEXO_CREATE_PERMISSIONS' ) ) {
    $category = Permission::firstOrNew( [ 'namespace' => 'nexopos.create.categories' ] );
    $category->name = __( 'Create Categories' );
    $category->namespace = 'nexopos.create.categories';
    $category->description = __( 'Let the user create products categories.' );
    $category->save();

    $category = Permission::firstOrNew( [ 'namespace' => 'nexopos.delete.categories' ] );
    $category->name = __( 'Delete Categories' );
    $category->namespace = 'nexopos.delete.categories';
    $category->description = __( 'Let the user delete products categories.' );
    $category->save();

    $category = Permission::firstOrNew( [ 'namespace' => 'nexopos.delete.own-store.categories' ] );
    $category->name = __( 'Delete Own Store Categories' );
    $category->namespace = 'nexopos.delete.own-store.categories';
    $category->description = __( '允许店长删除本店私有分类' );
    $category->save();

    $category = Permission::firstOrNew( [ 'namespace' => 'nexopos.update.categories' ] );
    $category->name = __( 'Update Categories' );
    $category->namespace = 'nexopos.update.categories';
    $category->description = __( 'Let the user update products categories.' );
    $category->save();

    $category = Permission::firstOrNew( [ 'namespace' => 'nexopos.read.categories' ] );
    $category->name = __( 'Read Categories' );
    $category->namespace = 'nexopos.read.categories';
    $category->description = __( 'Let the user read products categories.' );
    $category->save();

    $category = Permission::firstOrNew( [ 'namespace' => 'nexopos.import.category-templates' ] );
    $category->name = __( 'Import Category Templates' );
    $category->namespace = 'nexopos.import.category-templates';
    $category->description = __( 'Let the user import preset category templates.' );
    $category->save();
}
