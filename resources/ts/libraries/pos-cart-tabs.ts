import { BehaviorSubject } from "rxjs";
import { Popup } from "./popup";
import nsPosConfirmPopupVue from "~/popups/ns-pos-confirm-popup.vue";

declare const nsSnackBar;
declare const __;

export interface PosCartSnapshot {
    order: any;
    products: any[];
}

export interface PosCartTab {
    id: string;
    name: string;
    snapshot: PosCartSnapshot;
    createdAt: number;
    updatedAt: number;
}

export interface PosCartTabsState {
    tabs: PosCartTab[];
    activeTabId: string | null;
}

/**
 * The subset of POS state required by the cart tab manager. Kept as an
 * interface to avoid a circular runtime import with pos-init.ts.
 */
export interface PosCartHost {
    order: BehaviorSubject<any>;
    products: BehaviorSubject<any[]>;
    selectedPaymentType?: BehaviorSubject<any>;
    isSubmitting: boolean;
    processingAddQueue: boolean;
    defaultOrder(): any;
    defaultCartOrder?(): any;
    refreshCart(): Promise<void> | void;
}

/**
 * In-memory cart tabs for fast switching between multiple unpaid carts.
 *
 * Snapshots deliberately use shallow copies: order lines keep their
 * `$original`, `$quantities` and `product` references so recomputation,
 * stock validation and tax calculation keep working without serialization.
 * Nothing here is written to the database or localStorage.
 */
export class PosCartTabs {
    static readonly MAX_TABS = 9;

    public state: BehaviorSubject<PosCartTabsState>;

    private host: PosCartHost;
    private sequence = 0;
    private idSequence = 0;
    private isPaying = false;
    private subscriptions: { unsubscribe(): void }[] = [];

    constructor( host: PosCartHost ) {
        this.host = host;
        const first = this.makeTab( this.nextName() );
        this.state = new BehaviorSubject<PosCartTabsState>( {
            tabs: [ first ],
            activeTabId: first.id,
        } );

        this.subscriptions.push(
            host.order.subscribe( () => this.syncActiveSnapshot() ),
            host.products.subscribe( () => this.syncActiveSnapshot() )
        );
    }

    destroy(): void {
        this.subscriptions.forEach( subscription => subscription.unsubscribe() );
        this.subscriptions = [];
    }

    get tabs(): PosCartTab[] {
        return this.state.getValue().tabs;
    }

    get activeTabId(): string | null {
        return this.state.getValue().activeTabId;
    }

    get activeTab(): PosCartTab | null {
        const id = this.activeTabId;
        return this.tabs.find( tab => tab.id === id ) || null;
    }

    get canCreateTab(): boolean {
        return this.tabs.length < PosCartTabs.MAX_TABS;
    }

    setPaying( paying: boolean ): void {
        this.isPaying = paying;
    }

    private nextName(): string {
        const existing = this.state ? this.tabs : [];
        const used = new Set( existing.map( tab => tab.name ) );
        let candidate = this.sequence + 1;

        while ( used.has( `${ __( 'Order' ) } ${ candidate }` ) ) {
            candidate++;
        }

        this.sequence = candidate;
        return `${ __( 'Order' ) } ${ candidate }`;
    }

    private makeId(): string {
        return `cart-tab-${ Date.now() }-${ ++this.idSequence }`;
    }

    /**
     * Blank order with POS defaults (default customer, preset order type,
     * tax settings). Falls back to the host's bare defaultOrder() when the
     * POS host doesn't expose the enriched variant.
     */
    private freshOrder(): any {
        return this.host.defaultCartOrder ? this.host.defaultCartOrder() : this.host.defaultOrder();
    }

    private makeTab( name?: string ): PosCartTab {
        const now = Date.now();
        return {
            id: this.makeId(),
            name: name || this.nextName(),
            snapshot: {
                order: this.cloneOrder( this.freshOrder() ),
                products: [],
            },
            createdAt: now,
            updatedAt: now,
        };
    }

    private emit(): void {
        this.state.next( {
            tabs: [ ...this.tabs ],
            activeTabId: this.activeTabId,
        } );
    }

    private cloneOrder( order: any ): any {
        if ( ! order ) {
            return this.host.defaultOrder();
        }

        return {
            ...order,
            payments: Array.isArray( order.payments ) ? order.payments.map( item => ( { ...item } ) ) : [],
            coupons: Array.isArray( order.coupons ) ? order.coupons.map( item => ( { ...item } ) ) : [],
            taxes: Array.isArray( order.taxes ) ? order.taxes.map( item => ( { ...item } ) ) : [],
            addresses: order.addresses ? { ...order.addresses } : {},
            customer: order.customer ? { ...order.customer } : undefined,
        };
    }

    /**
     * Shallow copy of each line so in-place quantity/discount updates never
     * leak into another tab, while `$original`, `$quantities` and `product`
     * object references remain intact.
     */
    private cloneProducts( products: any[] ): any[] {
        return ( products || [] ).map( line => ( { ...line } ) );
    }

    private snapshotCurrent(): void {
        const active = this.activeTab;
        if ( ! active ) {
            return;
        }

        active.snapshot = {
            order: this.cloneOrder( this.host.order.getValue() ),
            products: this.cloneProducts( this.host.products.getValue() ),
        };
        active.updatedAt = Date.now();
        this.emit();
    }

    /**
     * Keep the active tab snapshot in sync with live cart mutations so its
     * item count and amount refresh immediately on add, edit, delete, discount
     * or coupon changes without requiring a tab switch.
     */
    private syncActiveSnapshot(): void {
        this.snapshotCurrent();
    }

    private async restoreSnapshot( snapshot: PosCartSnapshot ): Promise<void> {
        this.host.order.next( this.cloneOrder( snapshot.order ) );
        this.host.products.next( this.cloneProducts( snapshot.products ) );
        this.host.selectedPaymentType?.next( null );
        await this.host.refreshCart();
    }

    canSwitch(): boolean {
        if ( typeof document !== 'undefined' && document.querySelectorAll( '.is-popup' ).length > 0 ) {
            nsSnackBar.error( __( 'Please close the popup or wait until submission completes before switching carts.' ) );
            return false;
        }

        if ( this.host.isSubmitting || this.host.processingAddQueue || this.isPaying ) {
            nsSnackBar.error( __( 'Please close the popup or wait until submission completes before switching carts.' ) );
            return false;
        }

        return true;
    }

    async createTab(): Promise<PosCartTab | null> {
        if ( ! this.canSwitch() ) {
            return null;
        }

        if ( ! this.canCreateTab ) {
            nsSnackBar.error( __( 'Maximum number of cart tabs reached.' ) );
            return null;
        }

        this.snapshotCurrent();

        const tab = this.makeTab();

        const nextState: PosCartTabsState = {
            tabs: [ ...this.tabs, tab ],
            activeTabId: tab.id,
        };
        this.state.next( nextState );
        await this.restoreSnapshot( tab.snapshot );

        return tab;
    }

    async switchTo( id: string ): Promise<boolean> {
        if ( ! this.canSwitch() ) {
            return false;
        }

        if ( id === this.activeTabId ) {
            return true;
        }

        const target = this.tabs.find( tab => tab.id === id );
        if ( ! target ) {
            return false;
        }

        this.snapshotCurrent();
        this.state.next( { tabs: [ ...this.tabs ], activeTabId: target.id } );
        target.updatedAt = Date.now();
        await this.restoreSnapshot( target.snapshot );
        this.emit();

        return true;
    }

    private hasContent( snapshot: PosCartSnapshot ): boolean {
        const order = snapshot.order || {};
        return (
            ( snapshot.products || [] ).length > 0 ||
            ( order.payments || [] ).length > 0 ||
            ( order.coupons || [] ).length > 0 ||
            Number( order.discount ) > 0 ||
            !! order.note ||
            order.payment_status === 'hold'
        );
    }

    async closeTab( id: string ): Promise<boolean> {
        if ( ! this.canSwitch() ) {
            return false;
        }

        if ( this.tabs.length <= 1 ) {
            nsSnackBar.error( __( 'The last cart tab cannot be closed.' ) );
            return false;
        }

        const index = this.tabs.findIndex( tab => tab.id === id );
        if ( index === -1 ) {
            return false;
        }

        const target = this.tabs[ index ];

        if ( this.hasContent( target.snapshot ) ) {
            const confirmed = await new Promise<boolean>( ( resolve ) => {
                Popup.show( nsPosConfirmPopupVue, {
                    title: __( 'Close Cart Tab' ),
                    message: __( 'This cart tab has unsaved items. Closing it will discard them. Continue?' ),
                    onAction: ( action: boolean ) => resolve( !! action ),
                } );
            } );

            if ( ! confirmed ) {
                return false;
            }
        }

        this.snapshotCurrent();
        const remaining = this.tabs.filter( tab => tab.id !== id );
        let nextActiveId = this.activeTabId;

        if ( id === this.activeTabId ) {
            const neighbor = remaining[ Math.min( index, remaining.length - 1 ) ];
            nextActiveId = neighbor.id;
        }

        this.state.next( { tabs: remaining, activeTabId: nextActiveId } );

        if ( id === this.activeTabId ) {
            const active = remaining.find( tab => tab.id === nextActiveId );
            if ( active ) {
                await this.restoreSnapshot( active.snapshot );
            }
        }

        this.emit();
        return true;
    }

    /**
     * Silently remove the active tab after a successful checkout / hold / void.
     * Bypasses the manual switching guards and confirmation popup because the
     * submitted cart is already settled; activates the adjacent neighbor
     * (next, or previous when at the end) even if that neighbor is empty.
     * Returns null when only one tab remains, so the caller resets it to an
     * empty cart instead of leaving no tabs.
     */
    async closeCurrentAfterSubmit(): Promise<PosCartTab | null> {
        const active = this.activeTab;
        if ( ! active || this.tabs.length <= 1 ) {
            return null;
        }

        const index = this.tabs.findIndex( tab => tab.id === active.id );
        const remaining = this.tabs.filter( tab => tab.id !== active.id );
        const neighbor = remaining[ Math.min( index, remaining.length - 1 ) ];

        this.state.next( { tabs: remaining, activeTabId: neighbor.id } );
        neighbor.updatedAt = Date.now();
        await this.restoreSnapshot( neighbor.snapshot );
        this.emit();

        return neighbor;
    }

    renameTab( id: string, name: string ): boolean {
        const tab = this.tabs.find( item => item.id === id );
        const clean = String( name || '' ).trim().slice( 0, 32 );

        if ( ! tab || clean === '' ) {
            return false;
        }

        tab.name = clean;
        tab.updatedAt = Date.now();
        this.emit();

        return true;
    }

    /**
     * Clear only the active tab's snapshot without touching shared POS
     * contexts (`_customers`, `_cartButtons`, `_cartHeaderButtons`, types).
     * When `switchToNextNonEmpty` is true, also activates the next non-empty
     * tab (wrapping around); otherwise leaves the active tab as an empty cart.
     */
    async resetCurrentTab( switchToNextNonEmpty = false ): Promise<PosCartTab | null> {
        const active = this.activeTab;
        if ( ! active ) {
            return null;
        }

        active.snapshot = {
            order: this.cloneOrder( this.freshOrder() ),
            products: [],
        };
        active.updatedAt = Date.now();

        let target = active;

        if ( switchToNextNonEmpty ) {
            const index = this.tabs.findIndex( tab => tab.id === active.id );
            for ( let offset = 1; offset < this.tabs.length; offset++ ) {
                const candidate = this.tabs[ ( index + offset ) % this.tabs.length ];
                if ( candidate.id !== active.id && this.hasContent( candidate.snapshot ) ) {
                    target = candidate;
                    break;
                }
            }
        }

        this.state.next( { tabs: [ ...this.tabs ], activeTabId: target.id } );
        await this.restoreSnapshot( target.snapshot );
        this.emit();

        return target;
    }

    /**
     * Full reset (boot / register session change only): collapses tabs to a
     * single empty cart so no stale register_id or customer survives.
     */
    resetToSingleEmpty(): void {
        this.sequence = 0;
        this.state.next( { tabs: [], activeTabId: null } );
        const first = this.makeTab();
        this.state.next( { tabs: [ first ], activeTabId: first.id } );
    }

    tabKinds( tab: PosCartTab ): number {
        return ( tab.snapshot.products || [] ).length;
    }

    tabItemCount( tab: PosCartTab ): number {
        return ( tab.snapshot.products || [] ).reduce( ( sum, line ) => sum + ( Number( line.quantity ) || 0 ), 0 );
    }

    tabTotal( tab: PosCartTab ): number {
        return Number( tab.snapshot.order?.total ) || 0;
    }

    tabDisplayName( tab: PosCartTab ): string {
        const order = tab.id === this.activeTabId ? this.host.order.getValue() : tab.snapshot.order;
        const customer = order?.customer;
        const customerName = customer?.name || ( customer?.first_name ? `${ customer.first_name } ${ customer.last_name || '' }`.trim() : '' );
        return customerName ? `${ tab.name } · ${ customerName }` : tab.name;
    }
}
