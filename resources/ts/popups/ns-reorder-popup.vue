<template>
    <div class="w-95vw h-95vh flex flex-col shadow-lg md:w-[80vw] md:h-[80vh] ns-box">
        <div class="header ns-box-header border-b border-box-edge flex justify-between p-2 items-center">
            <h3>{{ __( 'Reorder Categories & Products' ) }}</h3>
            <div>
                <ns-close-button @click="close()"></ns-close-button>
            </div>
        </div>
        <div class="ns-box-body flex-auto overflow-hidden flex flex-col">
            <!-- Navigation breadcrumb -->
            <div class="p-2 border-b border-box-edge flex items-center justify-between gap-2 flex-wrap">
                <div class="flex items-center space-x-2">
                    <button @click="navigateToRoot()" class="px-3 py-1 rounded hover:bg-box-elevation-hover">
                        <i class="las la-home"></i> {{ __( 'Home' ) }}
                    </button>
                    <template v-for="crumb of breadcrumb" :key="crumb.id">
                        <i class="las la-angle-right"></i>
                        <button @click="navigateToCategory(crumb)" class="px-3 py-1 rounded hover:bg-box-elevation-hover">
                            {{ crumb.name }}
                        </button>
                    </template>
                </div>
                <div class="flex items-center gap-2">
                    <span v-if="activeScope === 'products'" class="text-xs text-fontcolor-soft">
                        {{ __( 'Custom order applies only when POS sort is set to Default; price or sales sorting overrides it.' ) }}
                    </span>
                    <ns-button @click="resetDefaultOrder()" type="default" :disabled="saving || ! saveableItems().length">
                        {{ __( 'Restore Default Order' ) }}
                    </ns-button>
                </div>
            </div>

            <div v-if="! canReorderPlatform" class="px-3 py-1 border-b border-box-edge text-xs text-fontcolor-soft">
                <i class="las la-lock mr-1"></i>{{ __( 'Platform-level items can only be reordered by a super admin.' ) }}
            </div>

            <!-- Loading state -->
            <div class="h-full w-full flex justify-center items-center" v-if="loading">
                <ns-spinner></ns-spinner>
            </div>

            <template v-else>
                <!-- Category area: matches POS 6-column category buttons -->
                <div class="border-b border-box-edge p-2 shrink-0">
                    <div class="flex items-center justify-between mb-1">
                        <span class="text-xs font-semibold text-fontcolor-soft">{{ __( 'Categories' ) }}</span>
                        <button
                            type="button"
                            @click="toggleCategories()"
                            class="text-xs px-2 py-1 rounded border border-box-edge hover:bg-box-elevation-hover">
                            <i class="las mr-1" :class="categoriesExpanded ? 'la-compress-arrows-alt' : 'la-expand-arrows-alt'"></i>
                            {{ categoriesExpanded ? __( 'Collapse Categories' ) : __( 'Expand All Categories' ) }}
                        </button>
                    </div>
                    <div class="reorder-categories overflow-y-auto pr-1" :class="categoriesExpanded ? 'max-h-[45vh]' : 'max-h-24'">
                        <div class="reorder-level1-grid grid grid-cols-6 gap-2 pb-2">
                            <template v-for="( item, index ) of level1Categories" :key="`level1-${ item.id }`">
                                <ns-dropzone v-if="canDragItem( item )">
                                    <ns-draggable
                                        :data-id="item.id"
                                        :widget="item"
                                        @drag-start="handleStartDragging"
                                        @drag-end="handleEndDragging( $event, index, 'level1' )">
                                        <button
                                            type="button"
                                            @click.stop="selectCategory( item, 'level1' )"
                                            :title="item.name"
                                            class="widget-handle cursor-move w-full min-w-0 flex items-center justify-center rounded border px-2 py-2 text-sm"
                                            :class="categoryTabClass( currentCategory && currentCategory.id === item.id )">
                                            <span class="truncate">{{ item.name }}</span>
                                        </button>
                                    </ns-draggable>
                                </ns-dropzone>
                                <button
                                    v-else
                                    type="button"
                                    @click.stop="selectCategory( item, 'level1' )"
                                    :data-id="item.id"
                                    :title="item.name"
                                    class="w-full min-w-0 flex items-center justify-center gap-1 rounded border px-2 py-2 text-sm opacity-75"
                                    :class="categoryTabClass( currentCategory && currentCategory.id === item.id )">
                                    <i class="las la-lock shrink-0"></i><span class="truncate">{{ item.name }}</span>
                                </button>
                            </template>
                        </div>
                        <div v-if="level2Categories.length > 0" class="reorder-level2-grid grid grid-cols-6 gap-2 pb-1">
                            <template v-for="( item, index ) of level2Categories" :key="`level2-${ item.id }`">
                                <ns-dropzone v-if="canDragItem( item )">
                                    <ns-draggable
                                        :data-id="item.id"
                                        :widget="item"
                                        @drag-start="handleStartDragging"
                                        @drag-end="handleEndDragging( $event, index, 'level2' )">
                                        <button
                                            type="button"
                                            @click.stop="selectCategory( item, 'level2' )"
                                            :title="item.name"
                                            class="widget-handle cursor-move w-full min-w-0 flex items-center justify-center rounded border px-2 py-1 text-sm"
                                            :class="categoryTabClass( selectedCategory && selectedCategory.id === item.id )">
                                            <span class="truncate">{{ item.name }}</span>
                                        </button>
                                    </ns-draggable>
                                </ns-dropzone>
                                <button
                                    v-else
                                    type="button"
                                    @click.stop="selectCategory( item, 'level2' )"
                                    :data-id="item.id"
                                    :title="item.name"
                                    class="w-full min-w-0 flex items-center justify-center gap-1 rounded border px-2 py-1 text-sm opacity-75"
                                    :class="categoryTabClass( selectedCategory && selectedCategory.id === item.id )">
                                    <i class="las la-lock shrink-0"></i><span class="truncate">{{ item.name }}</span>
                                </button>
                            </template>
                        </div>
                    </div>
                </div>

                <!-- Product area: matches POS 5-column product cards -->
                <div class="flex-auto flex flex-col overflow-hidden">
                    <div class="px-2 py-1 flex items-center justify-between">
                        <span class="text-xs font-semibold text-fontcolor-soft">
                            {{ selectedCategory ? selectedCategory.name : __( 'Select a category' ) }}
                            <template v-if="products.length"> · {{ products.length }} {{ __( 'items' ) }}</template>
                        </span>
                    </div>
                    <div class="flex-auto overflow-y-auto px-2 pb-2">
                        <div v-if="products.length === 0" class="text-center py-8 text-secondary">
                            {{ __( 'No items to reorder.' ) }}
                        </div>
                        <div v-else class="reorder-products-grid grid grid-cols-2 sm:grid-cols-3 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-1">
                            <template v-for="( item, index ) of products" :key="`product-${ item.id }`">
                                <ns-dropzone v-if="canDragItem( item )">
                                    <ns-draggable
                                        :data-id="item.id"
                                        :widget="item"
                                        @drag-start="handleStartDragging"
                                        @drag-end="handleEndDragging( $event, index, 'products' )">
                                        <div class="widget-handle cell-item w-full h-28 cursor-move border border-pos-button-edge flex flex-row overflow-hidden relative bg-white hover:bg-box-background">
                                            <div class="h-full w-1/2 flex-shrink-0 flex items-center justify-center overflow-hidden">
                                                <img v-if="productImage( item )" :src="productImage( item )" :alt="item.name" class="object-cover h-full w-full" />
                                                <i v-else class="las la-image text-6xl text-fontcolor-soft"></i>
                                            </div>
                                            <div class="w-1/2 h-full min-w-0 flex flex-col items-start justify-between p-2 overflow-hidden">
                                                <h3 class="text-sm text-left w-full break-words text-fontcolor">{{ item.name }}</h3>
                                                <div class="w-full text-left text-sm text-fontcolor-soft">{{ formatPrice( item ) }}</div>
                                            </div>
                                        </div>
                                    </ns-draggable>
                                </ns-dropzone>
                                <div
                                    v-else
                                    :data-id="item.id"
                                    class="cell-item w-full h-28 border border-pos-button-edge flex flex-row overflow-hidden relative bg-white opacity-75">
                                    <div class="h-full w-1/2 flex-shrink-0 flex items-center justify-center overflow-hidden">
                                        <img v-if="productImage( item )" :src="productImage( item )" :alt="item.name" class="object-cover h-full w-full" />
                                        <i v-else class="las la-image text-6xl text-fontcolor-soft"></i>
                                    </div>
                                    <div class="w-1/2 h-full min-w-0 flex flex-col items-start justify-between p-2 overflow-hidden">
                                        <h3 class="text-sm text-left w-full break-words text-fontcolor">{{ item.name }}</h3>
                                        <div class="w-full text-left text-xs text-fontcolor-soft"><i class="las la-lock mr-1"></i>{{ __( 'Platform-level (read-only)' ) }}</div>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>
            </template>
        </div>
        <div class="ns-box-footer border-t flex justify-between p-2">
            <div>
                <ns-button @click="close()" type="default">{{ __( 'Cancel' ) }}</ns-button>
            </div>
            <div>
                <ns-button @click="saveOrder()" type="info" :disabled="! hasChanges || saving">
                    <ns-spinner class="my-[4px]" v-if="saving" size="4" border="2"></ns-spinner>
                    <span v-else>{{ __( 'Save Order' ) }}</span>
                </ns-button>
            </div>
        </div>
    </div>
</template>

<script lang="ts">
import { __ } from '~/libraries/lang';
import popupResolver from '~/libraries/popup-resolver';
import popupCloser from '~/libraries/popup-closer';
import { Popup } from '~/libraries/popup';
import { nsHttpClient, nsSnackBar, nsEvent } from '~/bootstrap';
import { nsCurrency } from '~/filters/currency';

import nsDropzone from '~/components/ns-dropzone.vue';
import nsDraggable from '~/components/ns-draggable.vue';
import nsConfirmPopup from '~/popups/ns-pos-confirm-popup.vue';

export default {
    name: 'ns-reorder-popup',
    components: {
        'ns-dropzone': nsDropzone,
        'ns-draggable': nsDraggable,
    },
    props: ['popup'],
    data() {
        return {
            isDragging: false,
            justDragged: false,
            loading: true,
            saving: false,
            categoriesExpanded: false,
            level1Categories: [],
            level2Categories: [],
            products: [],
            originalLevel1: [],
            originalLevel2: [],
            originalProducts: [],
            currentCategory: null,
            selectedCategory: null,
            breadcrumb: [],
            activeScope: 'level1', // 'level1', 'level2' or 'products'
            canReorderPlatform: true,
            hasChanges: false,
        };
    },
    mounted() {
        this.popupCloser();
        this.loadRoot();

        // Setup mouse move listener for drop zones
        document.addEventListener('mousemove', this.handleMouseMove);
    },
    beforeUnmount() {
        document.removeEventListener('mousemove', this.handleMouseMove);
    },
    methods: {
        __,
        popupCloser,
        popupResolver,

        handleMouseMove(event) {
            if (!this.isDragging) {
                return;
            }

            const dropZones = document.querySelectorAll('.reorder-categories .ns-drop-zone, .reorder-products-grid .ns-drop-zone');

            dropZones.forEach((dropZone) => {
                const { left, top, right, bottom } = dropZone.getBoundingClientRect();
                const { clientX, clientY } = event;

                if (clientX >= left && clientX <= right && clientY >= top && clientY <= bottom) {
                    dropZone.setAttribute('hovered', 'true');
                } else {
                    dropZone.setAttribute('hovered', 'false');
                }
            });
        },

        handleStartDragging() {
            this.isDragging = true;
        },

        /**
         * Match dragged/hovered items by data-id instead of visible labels so
         * duplicate names (e.g. multiple "打火机" products) never swap wrongly.
         */
        handleEndDragging(draggedItem, originalIndex, scope = 'products') {
            this.isDragging = false;

            if (!this.canDragItem(draggedItem)) {
                this.removeSpecialEffect();
                return;
            }

            const list = this.scopeList( scope );
            const grid = document.querySelector( `.reorder-${ scope }-grid` );
            const hasDropZoneHovered = grid?.querySelector('.ns-drop-zone[hovered="true"]');

            if (hasDropZoneHovered) {
                const hoveredDraggable = hasDropZoneHovered.querySelector('.ns-draggable-item');
                const hoveredId = hoveredDraggable?.getAttribute('data-id');
                const hoveredItem = list?.find(item => String(item.id) === String(hoveredId));

                if (hoveredItem && hoveredItem.id !== draggedItem.id) {
                    if (!this.canDragItem(hoveredItem)) {
                        nsSnackBar.error(__( 'Platform-level items can only be reordered by a super admin.' ));
                    } else {
                        const hoveredIndex = list.indexOf(hoveredItem);
                        list[ originalIndex ] = hoveredItem;
                        list[ hoveredIndex ] = draggedItem;
                        this.activeScope = scope;
                        this.justDragged = true;
                        setTimeout(() => {
                            this.justDragged = false;
                        }, 80);
                        this.checkForChanges();
                    }
                }

                hasDropZoneHovered.setAttribute('hovered', 'false');
            }

            this.removeSpecialEffect();
        },

        checkForChanges() {
            const order = ( list ) => list.filter( item => this.canDragItem( item ) ).map( item => item.id ).join( ',' );
            this.hasChanges = order( this.level1Categories ) !== order( this.originalLevel1 )
                || order( this.level2Categories ) !== order( this.originalLevel2 )
                || order( this.products ) !== order( this.originalProducts );
        },

        removeSpecialEffect() {
            document.querySelectorAll('.ns-draggable-item').forEach(item => {
                item.removeAttribute('style');
            });
        },

        close() {
            this.popupResolver(false);
        },

        toggleCategories() {
            this.categoriesExpanded = ! this.categoriesExpanded;
        },

        categoryTabClass( active ) {
            return active
                ? 'border-blue-500 bg-blue-50 text-blue-700 font-semibold'
                : 'border-gray-300 bg-white text-gray-700';
        },

        canDragItem(item) {
            if (this.canReorderPlatform) {
                return true;
            }

            return item.store_id !== null && item.store_id !== undefined;
        },

        scopeList(scope) {
            const map = {
                level1: this.level1Categories,
                level2: this.level2Categories,
                products: this.products,
            };

            return map[ scope ] || [];
        },

        scopeOriginalKey(scope) {
            const map = {
                level1: 'originalLevel1',
                level2: 'originalLevel2',
                products: 'originalProducts',
            };

            return map[ scope ];
        },

        saveableItems(scope = this.activeScope) {
            return this.scopeList( scope ).filter( item => this.canDragItem( item ) );
        },

        /**
         * Always load the POS-visible set: `/api/categories/pos` for level 1
         * and `/api/categories/pos/{id}` for level 2 or the current category's
         * visible products. Hidden/out-of-stock products are never listed.
         */
        loadRoot(force = false) {
            this.loading = true;

            nsHttpClient.get('/api/categories/pos')
                .subscribe({
                    next: (result) => {
                        this.canReorderPlatform = result.can_reorder_platform !== false;

                        if (force || this.level1Categories.length === 0) {
                            this.level1Categories = result.level1Categories || result.categories || [];
                            this.originalLevel1 = JSON.parse(JSON.stringify(this.level1Categories));
                        }

                        this.level2Categories = [];
                        this.originalLevel2 = [];
                        this.products = [];
                        this.originalProducts = [];
                        this.currentCategory = null;
                        this.selectedCategory = null;
                        this.breadcrumb = [];
                        this.activeScope = 'level1';
                        this.checkForChanges();
                        this.loading = false;
                    },
                    error: (error) => {
                        this.loading = false;
                        nsSnackBar.error(error.message || __('Failed to load items'));
                    }
                });
        },

        selectCategory(category, scope = 'level1') {
            if (this.justDragged) {
                return;
            }

            this.loadItems(category.id, scope, category);
        },

        loadItems(categoryId, scope = 'level1', clickedCategory = null) {
            this.loading = true;

            nsHttpClient.get(`/api/categories/pos/${ categoryId }`)
                .subscribe({
                    next: (result) => {
                        this.canReorderPlatform = result.can_reorder_platform !== false;

                        const category = clickedCategory
                            || result.selectedCategory
                            || result.currentCategory
                            || null;
                        const level2 = result.level2Categories || [];

                        if (scope === 'level1') {
                            this.currentCategory = result.currentCategory || category;
                            this.selectedCategory = result.selectedCategory || category;
                            this.level2Categories = level2;
                            this.originalLevel2 = JSON.parse(JSON.stringify(level2));
                            this.breadcrumb = this.currentCategory ? [ this.currentCategory ] : [];
                        } else {
                            this.selectedCategory = result.selectedCategory || category;
                            const index = this.breadcrumb.findIndex(c => c.id === this.currentCategory?.id);
                            this.breadcrumb = this.breadcrumb.slice(0, index + 1);
                            if (this.selectedCategory && this.breadcrumb[this.breadcrumb.length - 1]?.id !== this.selectedCategory.id) {
                                this.breadcrumb.push(this.selectedCategory);
                            }
                        }

                        this.products = result.products || [];
                        this.originalProducts = JSON.parse(JSON.stringify(this.products));
                        this.activeScope = level2.length > 0 && scope === 'level1' ? 'level2' : 'products';
                        this.checkForChanges();
                        this.loading = false;
                    },
                    error: (error) => {
                        this.loading = false;
                        nsSnackBar.error(error.message || __('Failed to load items'));
                    }
                });
        },

        navigateToCategory(category) {
            const index = this.breadcrumb.findIndex(c => c.id === category.id);
            this.breadcrumb = this.breadcrumb.slice(0, index + 1);
            const scope = this.level2Categories.some(c => c.id === category.id) ? 'level2' : 'level1';
            this.loadItems(category.id, scope, category);
        },

        navigateToRoot() {
            this.loadRoot();
        },

        productImage(item) {
            const galleries = item.galleries || [];
            const featured = galleries.find(gallery => gallery.featured);

            return (featured || galleries[0])?.url || null;
        },

        formatPrice(item) {
            const quantity = (item.unit_quantities || [])[0];
            const price = quantity?.sale_price ?? quantity?.sale_price_net ?? quantity?.sale_price_gross;

            if (price !== undefined && price !== null) {
                return nsCurrency(price);
            }

            return item.sku || '';
        },

        submitOrder(items, reset = false, scope = this.activeScope) {
            this.saving = true;

            const endpoint = scope === 'products'
                ? '/api/products/reorder'
                : '/api/categories/reorder';

            nsHttpClient.post(endpoint, { items, reset })
                .subscribe({
                    next: (response) => {
                        this.saving = false;
                        nsEvent.emit({ identifier: 'ns-pos-categories-cache-clear' });
                        nsSnackBar.success(response.message || __('Order saved successfully'));

                        if (reset) {
                            this.refreshAfterReset(scope);
                        } else {
                            const originalKey = this.scopeOriginalKey( scope );
                            if ( originalKey ) {
                                this[ originalKey ] = JSON.parse(JSON.stringify(this.scopeList( scope )));
                            }
                            this.checkForChanges();
                        }
                    },
                    error: (error) => {
                        this.saving = false;
                        nsSnackBar.error(error.message || __('Failed to save order'));
                    }
                });
        },

        refreshAfterReset(scope) {
            if (scope === 'products' && this.selectedCategory) {
                this.loadItems(this.selectedCategory.id, 'level2', this.selectedCategory);
            } else if (scope === 'level2' && this.currentCategory) {
                this.loadItems(this.currentCategory.id, 'level1', this.currentCategory);
            } else {
                this.loadRoot(true);
            }
        },

        saveOrder() {
            const itemsToSave = this.saveableItems().map((item, index) => ({ id: item.id, position: index }));

            this.submitOrder(itemsToSave, false, this.activeScope);
        },

        resetDefaultOrder() {
            Popup.show(nsConfirmPopup, {
                title: __( 'Restore Default Order' ),
                message: __( 'Restore default order for the current list? All positions will be reset to 0.' ),
                onAction: (confirmed) => {
                    if (!confirmed) {
                        return;
                    }

                    this.submitOrder(this.saveableItems().map(item => ({ id: item.id })), true, this.activeScope);
                }
            });
        }
    }
};
</script>
<style scoped>
.reorder-categories :deep(.ns-drop-zone),
.reorder-products-grid :deep(.ns-drop-zone) {
    margin-bottom: 0 !important;
    border: 0 !important;
}
</style>
