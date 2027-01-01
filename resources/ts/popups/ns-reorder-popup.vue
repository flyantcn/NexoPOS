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
                    <template v-for="(crumb, index) of breadcrumb" :key="crumb.id">
                        <i class="las la-angle-right"></i>
                        <button @click="navigateToCategory(crumb)" class="px-3 py-1 rounded hover:bg-box-elevation-hover">
                            {{ crumb.name }}
                        </button>
                    </template>
                </div>
                <div class="flex items-center gap-2">
                    <span v-if="itemType === 'product'" class="text-xs text-fontcolor-soft">
                        {{ __( 'Custom order applies only when POS sort is set to Default; price or sales sorting overrides it.' ) }}
                    </span>
                    <ns-button v-if="items.length > 0" @click="resetDefaultOrder()" type="default" :disabled="saving">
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

            <!-- Reorderable items list (POS-visible items only) -->
            <div v-else class="flex-auto overflow-y-auto p-4">
                <div v-if="items.length === 0" class="text-center py-8 text-secondary">
                    {{ __( 'No items to reorder.' ) }}
                </div>
                <div v-else class="space-y-2">
                    <template v-for="(item, index) of items" :key="item.id">
                        <!-- Intermediate drop zone -->
                        <div :data-index="index" class="intermediate-dropzone anim-duration-500">
                            <div></div>
                        </div>

                        <ns-dropzone v-if="canDragItem( item )">
                            <ns-draggable
                                :data-id="item.id"
                                :widget="item"
                                @drag-start="handleStartDragging"
                                @drag-end="handleEndDragging($event, index)"
                                >
                                <div class="border border-box-edge rounded flex items-center space-x-3 p-2 bg-box-elevation hover:bg-box-elevation-hover shadow-sm">
                                    <div class="widget-handle drag-handle cursor-move text-secondary hover:text-primary px-1">
                                        <i class="las la-grip-vertical text-2xl"></i>
                                    </div>
                                    <div v-if="itemType === 'product'" class="w-12 h-12 shrink-0 flex items-center justify-center rounded bg-input overflow-hidden">
                                        <img v-if="productImage( item )" :src="productImage( item )" :alt="item.name" class="object-cover w-full h-full" />
                                        <i v-else class="las la-image text-2xl text-secondary"></i>
                                    </div>
                                    <div class="flex-auto min-w-0" :data-id="item.id">
                                        <div class="font-semibold truncate">{{ item.name }}</div>
                                        <div class="text-sm text-fontcolor-soft" v-if="itemType === 'category'">
                                            {{ item.total_items || 0 }} {{ __( 'items' ) }}
                                        </div>
                                        <div class="text-sm text-fontcolor-soft" v-else>
                                            {{ formatPrice( item ) }}
                                        </div>
                                    </div>
                                    <div class="flex items-center space-x-2">
                                        <button
                                            v-if="canNavigateInto(item)"
                                            type="button"
                                            @click.stop="navigateInto(item)"
                                            class="px-3 py-2 rounded border border-box-edge hover:bg-box-elevation-hover"
                                            :title="__( 'View contents' )">
                                            <i class="las la-arrow-right"></i>
                                        </button>
                                    </div>
                                </div>
                            </ns-draggable>
                        </ns-dropzone>

                        <div v-else :data-id="item.id" class="border border-box-edge rounded flex items-center space-x-3 p-2 bg-box-elevation opacity-75">
                            <div class="px-1 text-secondary"><i class="las la-lock text-xl"></i></div>
                            <div v-if="itemType === 'product'" class="w-12 h-12 shrink-0 flex items-center justify-center rounded bg-input overflow-hidden">
                                <img v-if="productImage( item )" :src="productImage( item )" :alt="item.name" class="object-cover w-full h-full" />
                                <i v-else class="las la-image text-2xl text-secondary"></i>
                            </div>
                            <div class="flex-auto min-w-0">
                                <div class="font-semibold truncate">{{ item.name }}</div>
                                <div class="text-sm text-fontcolor-soft">{{ __( 'Platform-level (read-only)' ) }}</div>
                            </div>
                            <div class="flex items-center space-x-2">
                                <button
                                    v-if="canNavigateInto(item)"
                                    type="button"
                                    @click.stop="navigateInto(item)"
                                    class="px-3 py-2 rounded border border-box-edge hover:bg-box-elevation-hover"
                                    :title="__( 'View contents' )">
                                    <i class="las la-arrow-right"></i>
                                </button>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </div>
        <div class="ns-box-footer border-t flex justify-between p-2">
            <div>
                <ns-button @click="close()" type="default">{{ __( 'Cancel' ) }}</ns-button>
            </div>
            <div>
                <ns-button @click="saveOrder()" type="info" :disabled="!hasChanges || saving">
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
            loading: true,
            saving: false,
            items: [],
            originalItems: [],
            currentCategory: null,
            breadcrumb: [],
            itemType: 'category', // 'category' or 'product'
            canReorderPlatform: true,
            hasChanges: false,
        };
    },
    mounted() {
        this.popupCloser();
        this.loadItems();

        // Setup mouse move listener for intermediate drop zones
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

            const intermediateDropZones = document.querySelectorAll('.intermediate-dropzone');

            intermediateDropZones.forEach((dropZone) => {
                const position = dropZone.getBoundingClientRect();
                const { left, top, right, bottom } = position;
                const { clientX, clientY } = event;

                if (clientX >= left && clientX <= right && clientY >= top && clientY <= bottom) {
                    dropZone.setAttribute('hovered', 'true');
                    dropZone.classList.add('slide-fade-entrance');
                } else {
                    dropZone.setAttribute('hovered', 'false');
                    dropZone.classList.remove('slide-fade-entrance');
                }
            });

            const dropZones = document.querySelectorAll('.ns-drop-zone');

            dropZones.forEach((dropZone) => {
                const position = dropZone.getBoundingClientRect();
                const { left, top, right, bottom } = position;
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
         * duplicate names (e.g. multiple "糖果" products) never swap wrongly.
         */
        handleEndDragging(draggedItem, originalIndex) {
            this.isDragging = false;

            if (!this.canDragItem(draggedItem)) {
                this.removeSpecialEffect();
                return;
            }

            const hasIntermediateHovered = document.querySelector('.intermediate-dropzone[hovered="true"]');
            const hasDropZoneHovered = document.querySelector('.ns-drop-zone[hovered="true"]');

            if (hasIntermediateHovered) {
                const targetIndex = parseInt(hasIntermediateHovered.getAttribute('data-index'), 10);

                if (targetIndex !== originalIndex) {
                    const from = Math.min(originalIndex, targetIndex);
                    const to = Math.max(originalIndex, targetIndex);
                    const crossed = this.items.slice(from, to + 1);
                    const blocked = crossed.some(item => item.id !== draggedItem.id && !this.canDragItem(item));

                    if (blocked) {
                        nsSnackBar.error(__( 'Platform-level items can only be reordered by a super admin.' ));
                    } else {
                        this.items.splice(originalIndex, 1);
                        const insertIndex = targetIndex > originalIndex ? targetIndex - 1 : targetIndex;
                        this.items.splice(insertIndex, 0, draggedItem);
                        this.checkForChanges();
                    }
                }

                hasIntermediateHovered.setAttribute('hovered', 'false');
                hasIntermediateHovered.classList.remove('slide-fade-entrance');
            } else if (hasDropZoneHovered) {
                const hoveredDraggable = hasDropZoneHovered.querySelector('.ns-draggable-item');
                const hoveredId = hoveredDraggable?.getAttribute('data-id');
                const hoveredItem = this.items.find(item => String(item.id) === String(hoveredId));

                if (hoveredItem && hoveredItem.id !== draggedItem.id) {
                    if (!this.canDragItem(hoveredItem)) {
                        nsSnackBar.error(__( 'Platform-level items can only be reordered by a super admin.' ));
                    } else {
                        const hoveredIndex = this.items.indexOf(hoveredItem);
                        this.items[originalIndex] = hoveredItem;
                        this.items[hoveredIndex] = draggedItem;
                        this.checkForChanges();
                    }
                }

                hasDropZoneHovered.setAttribute('hovered', 'false');
            }

            this.removeSpecialEffect();
        },

        checkForChanges() {
            const order = ( list ) => list.filter( item => this.canDragItem( item ) ).map( item => item.id ).join( ',' );
            this.hasChanges = order( this.items ) !== order( this.originalItems );
        },

        removeSpecialEffect() {
            document.querySelectorAll('.ns-draggable-item').forEach(item => {
                item.removeAttribute('style');
            });
        },

        close() {
            this.popupResolver(false);
        },

        /**
         * Always load the POS-visible set: `/api/categories/pos` for level 1
         * and `/api/categories/pos/{id}` for level 2 or the current category's
         * visible products. Hidden/out-of-stock products are never listed.
         */
        loadItems(categoryId = null) {
            this.loading = true;

            const url = categoryId ? `/api/categories/pos/${ categoryId }` : '/api/categories/pos';

            nsHttpClient.get(url)
                .subscribe({
                    next: (result) => {
                        this.canReorderPlatform = result.can_reorder_platform !== false;

                        if (!categoryId) {
                            this.items = result.level1Categories || result.categories || [];
                            this.itemType = 'category';
                            this.currentCategory = null;
                        } else {
                            const category = this.breadcrumb.find(c => c.id === categoryId)
                                || result.selectedCategory
                                || result.currentCategory
                                || null;
                            const isRootCategory = !category || !category.parent_id || Number(category.parent_id) === 0;
                            const level2 = result.level2Categories || [];

                            if (isRootCategory && level2.length > 0) {
                                this.items = level2;
                                this.itemType = 'category';
                                this.currentCategory = category;
                            } else {
                                this.items = result.products || [];
                                this.itemType = 'product';
                                this.currentCategory = result.selectedCategory || category;
                            }
                        }

                        this.originalItems = JSON.parse(JSON.stringify(this.items));
                        this.hasChanges = false;
                        this.loading = false;
                    },
                    error: (error) => {
                        this.loading = false;
                        nsSnackBar.error(error.message || __('Failed to load items'));
                    }
                });
        },

        canDragItem(item) {
            if (this.canReorderPlatform) {
                return true;
            }

            return item.store_id !== null && item.store_id !== undefined;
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

        canNavigateInto(category) {
            return this.itemType === 'category';
        },

        navigateInto(category) {
            this.breadcrumb.push(category);
            this.loadItems(category.id);
        },

        navigateToCategory(category) {
            const index = this.breadcrumb.findIndex(c => c.id === category.id);
            this.breadcrumb = this.breadcrumb.slice(0, index + 1);
            this.loadItems(category.id);
        },

        navigateToRoot() {
            this.breadcrumb = [];
            this.loadItems(null);
        },

        submitOrder(items, reset = false) {
            this.saving = true;

            const endpoint = this.itemType === 'category'
                ? '/api/categories/reorder'
                : '/api/products/reorder';

            nsHttpClient.post(endpoint, { items, reset })
                .subscribe({
                    next: (response) => {
                        this.saving = false;
                        nsEvent.emit({ identifier: 'ns-pos-categories-cache-clear' });
                        nsSnackBar.success(response.message || __('Order saved successfully'));

                        if (reset) {
                            this.loadItems(this.currentCategory ? this.currentCategory.id : null);
                        } else {
                            this.originalItems = JSON.parse(JSON.stringify(this.items));
                            this.hasChanges = false;
                        }
                    },
                    error: (error) => {
                        this.saving = false;
                        nsSnackBar.error(error.message || __('Failed to save order'));
                    }
                });
        },

        saveOrder() {
            const draggableItems = this.items.filter(item => this.canDragItem(item));
            const itemsToSave = draggableItems.map((item, index) => ({ id: item.id, position: index }));

            this.submitOrder(itemsToSave);
        },

        resetDefaultOrder() {
            Popup.show(nsConfirmPopup, {
                title: __( 'Restore Default Order' ),
                message: __( 'Restore default order for the current list? All positions will be reset to 0.' ),
                onAction: (confirmed) => {
                    if (!confirmed) {
                        return;
                    }

                    const draggableItems = this.items.filter(item => this.canDragItem(item));
                    this.submitOrder(draggableItems.map(item => ({ id: item.id })), true);
                }
            });
        }
    }
};
</script>
<style scoped>
.intermediate-dropzone[hovered="true"] > div {
    animation: slide-fade-entrance 0.3s ease-out;
}

@keyframes slide-fade-entrance {
    from {
        opacity: 1;
        transform: translateY(-10px);
    }
    to {
        opacity: 1;
        transform: translateY(0);
    }
}
</style>
