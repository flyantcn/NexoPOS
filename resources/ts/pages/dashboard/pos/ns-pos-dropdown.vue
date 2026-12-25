<template>
    <div class="relative ns-pos-dropdown flex-shrink-0" ref="root">
        <div class="ns-button" :class="type || undefined">
            <button ref="trigger" class="flex items-center justify-center py-2 px-1 font-semibold outline-hidden transition-colors" @click="toggle">
                <i v-if="icon" :class="icon" class="mr-1"></i>
                <span class="text-sm">{{ label }}</span>
                <i class="las la-angle-down ml-1 text-xs"></i>
            </button>
        </div>
        <Teleport to="body">
            <div
                v-if="open"
                class="ns-pos-dropdown-panel fixed z-50 max-h-80 overflow-y-auto rounded shadow-lg border border-box-edge bg-box-background p-1 flex flex-col"
                :style="panelStyle"
            >
                <slot :close="close"></slot>
            </div>
        </Teleport>
    </div>
</template>
<script>
export default {
    name: 'ns-pos-dropdown',
    props: {
        label: { type: String, required: true },
        icon: { type: String, default: 'las la-ellipsis-v' },
        type: { type: String, default: '' },
    },
    data: () => ({
        open: false,
        position: {
            top: '0px',
            left: '0px',
            minWidth: '192px',
        },
    }),
    computed: {
        panelStyle() {
            return {
                top: this.position.top,
                left: this.position.left,
                minWidth: this.position.minWidth,
            };
        },
    },
    mounted() {
        this._onDocumentClick = ( event ) => {
            if ( ! this.open ) {
                return;
            }
            const insideRoot = this.$refs.root && this.$refs.root.contains( event.target );
            const insidePanel = event.target.closest && event.target.closest( '.ns-pos-dropdown-panel' );

            if ( ! insideRoot && ! insidePanel ) {
                this.open = false;
            }
        };
        this._onKeydown = ( event ) => {
            if ( this.open && event.key === 'Escape' ) {
                this.open = false;
            }
        };
        this._onViewportChange = () => {
            if ( this.open ) {
                this.updatePosition();
            }
        };
        document.addEventListener( 'mousedown', this._onDocumentClick );
        document.addEventListener( 'keydown', this._onKeydown );
        window.addEventListener( 'scroll', this._onViewportChange, true );
        window.addEventListener( 'resize', this._onViewportChange );
    },
    unmounted() {
        document.removeEventListener( 'mousedown', this._onDocumentClick );
        document.removeEventListener( 'keydown', this._onKeydown );
        window.removeEventListener( 'scroll', this._onViewportChange, true );
        window.removeEventListener( 'resize', this._onViewportChange );
    },
    methods: {
        updatePosition() {
            const trigger = this.$refs.trigger;

            if ( ! trigger ) {
                return;
            }

            const rect = trigger.getBoundingClientRect();
            this.position = {
                top: ( rect.bottom + 4 ) + 'px',
                left: rect.left + 'px',
                minWidth: Math.max( rect.width, 192 ) + 'px',
            };
        },
        toggle() {
            if ( this.open ) {
                this.open = false;
                return;
            }
            this.updatePosition();
            this.open = true;
        },
        close() {
            this.open = false;
        },
    },
}
</script>
<style scoped>
.ns-pos-dropdown :deep(.ns-button button) {
    width: 100%;
    justify-content: flex-start;
    height: 2.5rem;
}
</style>
<style>
.ns-pos-dropdown-panel > div,
.ns-pos-dropdown-panel .ns-button,
.ns-pos-dropdown-panel .ns-button button {
    width: 100% !important;
    border-radius: 0 !important;
    justify-content: flex-start !important;
}
.ns-pos-dropdown-panel .ns-button button {
    font-size: 0.875rem !important;
    height: 2.5rem !important;
    box-shadow: none !important;
}
.ns-pos-dropdown-panel select {
    min-width: 0;
}
</style>
