<script lang="ts">
import { nsSnackBar } from '~/bootstrap';
import resolveIfQueued from "~/libraries/popup-resolver";
import { Popup } from '~/libraries/popup';
import { __ } from '~/libraries/lang';
import CashPayment from "~/pages/dashboard/pos/payments/cash-payment.vue";
import CreditCardPayment from "~/pages/dashboard/pos/payments/creditcard-payment.vue";
import BankPayment from '~/pages/dashboard/pos/payments/bank-payment.vue';
import AccountPayment from '~/pages/dashboard/pos/payments/account-payment.vue';
import nsPosLoadingPopupVue from './ns-pos-loading-popup.vue';
import nsPosDiscountPopupVue from './ns-pos-discount-popup.vue';
import nsPosCouponsLoadPopupVue from './ns-pos-coupons-load-popup.vue';
import nsPosOrderSettingsVue from './ns-pos-order-settings.vue';
import samplePaymentVue from '~/pages/dashboard/pos/payments/sample-payment.vue';
import nsSelectPopupVue from './ns-select-popup.vue';
import { nsCurrency } from '~/filters/currency';
import { ref } from 'vue';
import { nsConfirmPopup } from '~/components/components';
import { HttpStatusResponse } from '~/interfaces/http-status-response';

declare const POS, nsHooks, nsCloseButton, nsButton, shallowRef, nsHttpClient, nsShortcuts, nsHotPress, ns;

export default {
    name: 'ns-pos-payment',
    props: [ 'popup' ],
    data() {
        const precision     =   parseInt( ns.currency.ns_currency_precision ) || 2;

        return {
            paymentTypesSubscription: null,
            paymentsType: [],
            activePayment: null,
            order: null,
            showPayment: false,
            orderSubscription: null,
            currentPaymentComponent: null,
            activePaymentSubscription: null,
            pendingReturnToList: false,
            paymentsCountBeforeAdd: 0,
            combinedPayment: false,
            changeMethodId: null,
            isPaying: false,
            printReceipt: true,
            salespersons: [],
            selectedSalespersonId: null,
            settings: null,
            settingsSubscription: null,
            noteEditor: false,
            orderNote: '',
            precision,
            backValue: '0',
            decimalMode: false,
            allSelected: true,
            keys: [
                ...([7,8,9].map( key => ({ identifier: key, value: key }))),
                ...([4,5,6].map( key => ({ identifier: key, value: key }))),
                ...([1,2,3].map( key => ({ identifier: key, value: key }))),
                ...[{ identifier: 'double-zero', value: '00' }, { identifier: 0, value: 0 }, { identifier: 'decimal', value: '.' }],
                ...[{ identifier: 'note', icon: 'la-sticky-note' }, { identifier: 'backspace', icon: 'la-backspace' }, { identifier: 'next', icon: 'la-check' }],
            ]
        }
    },
    computed: {
        expectedPayment() {
            const minimalPaymentPercent     =   this.order?.customer?.group?.minimal_credit_payment || 0;
            return ( this.order.total * minimalPaymentPercent ) / 100;
        },
        remainingAmount() {
            if ( ! this.order ) {
                return 0;
            }

            return Math.max( ( Number( this.order.total ) || 0 ) - ( Number( this.order.tendered ) || 0 ), 0 );
        },
        isFullyPaid() {
            return this.order && Number( this.order.tendered ) >= Number( this.order.total );
        },
        visiblePayments() {
            return ( this.order?.payments || [] ).filter( payment => Number( payment.value ) > 0 );
        },
        usedPaymentIdentifiers() {
            return this.visiblePayments.map( payment => payment.identifier );
        },
        isCashSelected() {
            return this.activePayment?.identifier === 'cash-payment';
        },
        selectedPaymentLabel() {
            return this.activePayment?.label || '';
        },
        decimalSeparator() {
            return ns.currency?.ns_currency_decimal_separator || '.';
        },
        rawBackValue() {
            return String( this.backValue || '0' ).replace( '.', this.decimalSeparator );
        },
        displayedTenderedRaw() {
            return this.combinedPayment ? null : this.rawBackValue;
        },
        displayedTendered() {
            return this.combinedPayment ? ( Number( this.order?.tendered ) || 0 ) : this.enteredAmount;
        },
        displayedRemaining() {
            const due   =   this.combinedPayment ? ( Number( this.order?.total ) || 0 ) : this.remainingAmount;
            return Math.max( due - this.displayedTendered, 0 );
        },
        displayedChange() {
            if ( this.order && Number( this.order.change ) > 0 ) {
                return Number( this.order.change );
            }

            if ( ! this.combinedPayment && this.enteredAmount > this.remainingAmount ) {
                return this.enteredAmount - this.remainingAmount;
            }

            return 0;
        },
        changeMethods() {
            const allowed = [
                { id: 1, identifier: 'cash-payment', label: __( 'Cash' ) },
                { id: 5, identifier: 'wechat-payment', label: __( 'WeChat' ) },
                { id: 4, identifier: 'alipay-payment', label: __( 'Alipay' ) },
            ];

            return allowed.map( option => {
                const found = ( this.paymentsType || [] ).filter( payment => payment.identifier === option.identifier )[ 0 ];
                return found ? {
                    id: found.id ?? option.id,
                    identifier: found.identifier,
                    label: found.label || option.label,
                } : option;
            });
        },
        paymentMethodCells() {
            const cells =   [];

            for ( const payment of this.visiblePayments ) {
                let cell    =   cells.find( entry => entry.identifier === payment.identifier );

                if ( ! cell ) {
                    cell    =   {
                        identifier: payment.identifier,
                        label: this.getPaymentLabel( payment ),
                        value: 0,
                        payments: [],
                        editable: true,
                    };
                    cells.push( cell );
                }

                cell.value      +=  Number( payment.value ) || 0;
                cell.payments.push( payment );

                if ( payment.id !== undefined ) {
                    cell.editable   =   false;
                }
            }

            return cells;
        },
        hasChangeToReturn() {
            return this.displayedChange > 0;
        },
        selectedChangeMethod() {
            return this.changeMethods.filter( method => method.id === this.changeMethodId )[ 0 ] || null;
        },
        confirmActionLabel() {
            if ( this.combinedPayment && this.isFullyPaid ) {
                return __( 'Finish Payment' );
            }

            return this.combinedPayment ? __( 'Add Payment' ) : __( 'Confirm Payment' );
        },
        paymentActionHint() {
            if ( this.combinedPayment && this.isFullyPaid ) {
                return __( 'Paid in full. Tap Finish Payment to submit.' );
            }

            if ( this.combinedPayment ) {
                return __( 'Enter amount, then tap Add Payment.' );
            }

            return __( 'Tap Confirm Payment to submit.' );
        },
        amountShortcuts() {
            if ( nsShortcuts.ns_pos_amount_shortcut !== null && nsShortcuts.ns_pos_amount_shortcut !== '' ) {
                return nsShortcuts.ns_pos_amount_shortcut.split( '|' );
            }

            return [ 50, 100, 200 ];
        },
        enteredAmount() {
            return parseFloat( this.backValue || '0' ) || 0;
        },
        lastPaymentLabel() {
            if ( ! this.order || ! this.order.payments || this.order.payments.length === 0 ) {
                return '';
            }

            const last  =   this.order.payments[ this.order.payments.length - 1 ];
            return this.getPaymentLabel( last );
        }
    },
    watch: {
        'order.payments.length'( current ) {
            if ( this.pendingReturnToList && current > this.paymentsCountBeforeAdd ) {
                this.pendingReturnToList    =   false;
                this.showPayment            =   true;
            }

            this.paymentsCountBeforeAdd     =   current;
        }
    },
    mounted() {
        this.orderSubscription          =   POS.order.subscribe( order => {
            this.order  =   ref( order );
        });

        this.activePaymentSubscription  =   POS.selectedPaymentType.subscribe( activePayment => {
            this.activePayment = activePayment;
            if ( activePayment !== null ) {
                this.loadPaymentComponent( activePayment );
            }
        });
        this.paymentTypesSubscription   =   POS.paymentsType.subscribe( paymentsType => {
            this.paymentsType   =   paymentsType;
            paymentsType.filter( payment => {
                if ( payment.selected ) {
                    POS.selectedPaymentType.next( payment );
                }
            });

            if ( ! this.changeMethodId ) {
                this.initChangeMethod();
            }
        });
        this.settingsSubscription       =   POS.settings.subscribe( settings => {
            this.settings   =   settings;
        });

        this.printReceipt   =   POS.options?.getValue()?.ns_pos_printing_enabled_for !== 'disabled';
        this.initChangeMethod();

        /**
         * Pre-fill the exact due amount in single-payment mode so the
         * cashier can submit immediately with a single Confirm tap.
         */
        if ( ! this.combinedPayment && this.remainingAmount > 0 ) {
            this.backValue   =   this.formatAmount( this.remainingAmount );
            this.allSelected =   true;
        }

        this.initSalespersons();
        this.bindKeyboard();

        nsHooks.addAction( 'ns-pos-payment-submit-settled', 'ns-pos-payment-submit-guard', () => {
            this.isPaying   =   false;
        });

        nsHooks.doAction( 'ns-pos-payment-mounted', this );
    },
    unmounted() {
        this.activePaymentSubscription.unsubscribe();
        this.paymentTypesSubscription.unsubscribe();
        this.orderSubscription.unsubscribe();
        this.settingsSubscription.unsubscribe();

        nsHotPress.destroy( 'payment-numpad-keys' );
        nsHotPress.destroy( 'payment-numpad-decimal' );
        nsHotPress.destroy( 'payment-numpad-backspace' );
        nsHotPress.destroy( 'payment-numpad-enter' );
        nsHooks.removeAction( 'ns-pos-payment-submit-settled', 'ns-pos-payment-submit-guard' );

        nsHooks.doAction( 'ns-pos-payment-destroyed', this );
    },
    methods: {
        __,
        nsCurrency,

        nsPosAmount( value ) {
            const decimal   =   ns.currency.ns_currency_decimal_separator || '.';
            const parts     =   nsCurrency( value ).split( decimal );

            if ( parts.length === 2 ) {
                const fraction  =   parts[ 1 ].replace( /0+$/, '' );
                return fraction.length > 0 ? `${parts[ 0 ]}${decimal}${fraction}` : parts[ 0 ];
            }

            return parts[ 0 ];
        },

        resolveIfQueued,

        bindKeyboard() {
            const numbers   =   ( new Array( 10 ) ).fill( '' ).map( ( _, index ) => index );

            nsHotPress
                .create( 'payment-numpad-keys' )
                .whenVisible([ '.is-popup' ])
                .whenPressed( numbers, ( event, value ) => this.inputValue({ value }) );

            nsHotPress
                .create( 'payment-numpad-decimal' )
                .whenVisible([ '.is-popup' ])
                .whenPressed( [ '.', ',' ], () => this.inputValue({ identifier: 'decimal' }) );

            nsHotPress
                .create( 'payment-numpad-backspace' )
                .whenVisible([ '.is-popup' ])
                .whenPressed( 'backspace', () => this.inputValue({ identifier: 'backspace' }) );

            nsHotPress
                .create( 'payment-numpad-enter' )
                .whenVisible([ '.is-popup' ])
                .whenPressed( 'enter', () => this.confirmAmount() );
        },

        async initSalespersons() {
            const currentUser   =   ns.user || {};
            const order         =   POS.order.getValue();
            const salespersons  =   [];

            let currentId       =   currentUser.id || null;
            let currentName     =   currentUser.username || '';

            if ( ! currentId ) {
                try {
                    const me    =   await new Promise( ( resolve, reject ) => {
                        nsHttpClient.get( '/api/user' ).subscribe({ next: resolve, error: reject });
                    });

                    currentId   =   me?.id || null;
                    currentName =   me?.username || currentName;
                } catch ( exception ) {
                    // Fall back to the username exposed in the header script.
                }
            }

            if ( currentId ) {
                salespersons.push({ id: currentId, username: currentName });

                if ( ! order.author_id ) {
                    order.author_id             =   currentId;
                    POS.order.next( order );
                }
            }

            this.selectedSalespersonId  =   order.author_id || currentId || null;
            this.salespersons           =   [ ...salespersons ];

            try {
                const users =   await new Promise( ( resolve, reject ) => {
                    nsHttpClient.get( '/api/users' ).subscribe({ next: resolve, error: reject });
                });

                if ( Array.isArray( users ) ) {
                    users.forEach( user => {
                        if ( ! salespersons.some( entry => entry.id === user.id ) ) {
                            salespersons.push({ id: user.id, username: user.username });
                        }
                    });
                }
            } catch ( exception ) {
                // Cashiers without read.users keep only the current user option.
            }

            this.salespersons   =   [ ...salespersons ];
        },

        selectSalesperson( event ) {
            const authorId  =   Number( event.target.value );
            const order     =   POS.order.getValue();

            this.selectedSalespersonId  =   authorId;
            order.author_id             =   authorId;
            POS.order.next( order );
        },

        saveOrderNote() {
            const order     =   POS.order.getValue();
            order.note      =   this.orderNote;
            POS.order.next( order );
        },

        loadPaymentComponent( payment ) {
            switch( payment.identifier ) {
                case 'cash-payment':
                    this.currentPaymentComponent    =   shallowRef( CashPayment );
                break;
                case 'creditcard-payment':
                    this.currentPaymentComponent    =   shallowRef( CreditCardPayment );
                break;
                case 'bank-payment':
                    this.currentPaymentComponent    =   shallowRef( BankPayment );
                break;
                case 'account-payment':
                    this.currentPaymentComponent    =   shallowRef( AccountPayment );
                break;
                default:
                    this.currentPaymentComponent    =   shallowRef( samplePaymentVue );
                break;
            }
        },
        async selectPayment() {
            try {
                const result    =   await new Promise( ( resolve, reject ) => {
                    Popup.show( nsSelectPopupVue, {
                        label: __( 'Select Payment Gateway' ),
                        options: this.paymentsType.map( payment => {
                            return {
                                label: payment.label,
                                value: payment.identifier
                            }
                        }),
                        value: this.activePayment?.identifier,
                        resolve, reject
                    })
                });

                const identifier    =   Array.isArray( result )
                    ? ( result[0]?.value ?? result[0] )
                    : result;
                const payment       =   this.paymentsType.filter( p => p.identifier === identifier )[0];

                if ( payment ) {
                    this.select( payment );
                }
            } catch( exception ) {
                // not necessary to throw an error.
            }
        },
        async addAnotherPayment() {
            if ( this.paymentsType.length === 0 ) {
                return nsSnackBar.error( __( 'Unable to proceed. No payment gateway is available.' ) );
            }

            this.paymentsCountBeforeAdd  =   this.order.payments.length;
            this.pendingReturnToList     =   true;

            await this.selectPayment();
        },
        select( payment ) {
            this.showPayment    =   false;
            POS.setPaymentActive( payment );
        },
        closePopup() {
            this.popup.close();
            POS.selectedPaymentType.next( null );
        },
        removePaymentsFromOrder( payments ) {
            const rawPayments   =   POS.order.getValue().payments || [];

            payments.forEach( payment => {
                const raw   =   rawPayments.find( entry => entry === payment )
                    || rawPayments.find( entry => entry.identifier === payment.identifier
                        && Number( entry.value ) === Number( payment.value )
                        && entry.id === payment.id );

                if ( raw ) {
                    POS.removePayment( raw );
                }
            });
        },
        deletePayment( payment ) {
            this.removePaymentsFromOrder([ payment ]);
        },
        deletePaymentMethod( cell ) {
            if ( ! cell.editable ) {
                return nsSnackBar.error( __( 'Unable to delete a payment attached to the order.' ) );
            }

            this.removePaymentsFromOrder( cell.payments );
        },
        editPaymentMethod( cell ) {
            if ( ! cell.editable ) {
                return nsSnackBar.error( __( 'Unable to delete a payment attached to the order.' ) );
            }

            const method    =   this.paymentsType.filter( payment => payment.identifier === cell.identifier )[0];

            if ( ! method ) {
                return;
            }

            this.removePaymentsFromOrder( cell.payments );
            this.activePayment  =   method;
            this.select( method );
            this.backValue      =   this.formatAmount( cell.value );
            this.decimalMode    =   this.backValue.includes( '.' );
            this.allSelected    =   true;
        },
        selectPaymentAsActive( event ) {
            this.select( this.paymentsType.filter( payment => payment.identifier === event.target.value )[0] );
        },
        toggleCombinedPayment() {
            this.showPayment    =   this.combinedPayment;
        },
        getPaymentLabel( payment ) {
            const foundPayment = this.paymentsType.filter( p => p.identifier === payment.identifier )[0];

            if ( foundPayment ) {
                return foundPayment.label;
            }

            return payment.label || payment.identifier;
        },
        resetAmount() {
            this.backValue      =   '0';
            this.decimalMode    =   false;
            this.allSelected    =   true;
        },
        formatAmount( value ) {
            const amount    =   Number( value ) || 0;
            return this.precision > 0
                ? amount.toFixed( this.precision ).replace( /\.?0+$/, '' )
                : Math.round( amount ).toString();
        },
        isPaymentUsed( payment ) {
            return this.usedPaymentIdentifiers.includes( payment.identifier );
        },
        paymentButtonClass( payment ) {
            if ( this.activePayment && this.activePayment.identifier === payment.identifier ) {
                return 'bg-success-secondary text-white border-success-secondary';
            }

            if ( this.isPaymentUsed( payment ) ) {
                return 'border-success-secondary bg-success-primary/40 text-success-tertiary ns-payment-used-method';
            }

            return '';
        },
        isCashPayment( identifier ) {
            return identifier === 'cash-payment';
        },
        increaseBy( key ) {
            const amount        =   parseFloat( key.value ) || 0;
            const nextAmount    =   amount + ( parseFloat( this.backValue ) || 0 );

            this.backValue      =   this.precision > 0
                ? nextAmount.toFixed( this.precision ).replace( /\.?0+$/, '' )
                : Math.round( nextAmount ).toString();
            this.decimalMode    =   this.backValue.includes( '.' );
            this.allSelected    =   false;
        },
        inputValue( key ) {
            if ( key.identifier === 'note' ) {
                const order         =   POS.order.getValue();
                this.orderNote      =   order.note || '';
                this.noteEditor     =   ! this.noteEditor;
                return;
            }

            if ( key.identifier === 'next' ) {
                return this.confirmAmount();
            }

            if ( key.identifier === 'backspace' ) {
                if ( this.allSelected ) {
                    this.backValue  =   '0';
                } else {
                    this.backValue  =   this.backValue.slice( 0, -1 ) || '0';
                }

                this.decimalMode    =   this.backValue.includes( '.' );
                this.allSelected    =   false;
            } else if ( key.identifier === 'decimal' ) {
                if ( this.precision > 0 && ! this.decimalMode ) {
                    this.backValue  =   this.allSelected ? '0.' : `${this.backValue === '0' ? '0' : this.backValue}.`;
                    this.decimalMode    =   true;
                    this.allSelected    =   false;
                }
            } else if ( key.identifier === 'double-zero' || key.value?.toString().match( /^\d+$/ ) ) {
                const digits    =   key.identifier === 'double-zero' ? '00' : key.value.toString();

                for ( const digit of digits ) {
                    if ( this.decimalMode && ( this.backValue.split( '.' )[ 1 ] || '' ).length >= this.precision ) {
                        break;
                    }

                    if ( this.allSelected || this.backValue === '0' ) {
                        this.backValue      =   digit;
                        this.allSelected    =   false;
                    } else {
                        this.backValue      +=  digit;
                    }
                }
            }
        },
        confirmAmount() {
            if ( this.isPaying ) {
                return;
            }

            if ( this.combinedPayment && this.isFullyPaid ) {
                return this.submitOrder();
            }

            const amount    =   this.enteredAmount;

            if ( amount <= 0 ) {
                return nsSnackBar.error( __( 'Invalid amount.' ) );
            }

            if ( ! this.activePayment ) {
                return nsSnackBar.error( __( 'Please select a payment method.' ) );
            }

            const order     =   POS.order.getValue();
            const remaining =   Math.max( ( Number( order.total ) || 0 ) - ( Number( order.tendered ) || 0 ), 0 );

            if ( this.combinedPayment ) {
                if ( remaining <= 0 ) {
                    return this.submitOrder();
                }

                POS.addPayment({
                    value: amount,
                    identifier: this.activePayment.identifier,
                    selected: false,
                    label: this.activePayment.label,
                    readonly: false,
                });

                this.resetAmount();
                return;
            }

            POS.addPayment({
                value: amount,
                identifier: this.activePayment.identifier,
                selected: false,
                label: this.activePayment.label,
                readonly: false,
            });

            this.resetAmount();

            if ( amount >= remaining ) {
                this.submitOrder();
            }
        },
        makeFullPayment() {
            if ( this.isPaying ) {
                return;
            }

            if ( ! this.activePayment ) {
                return nsSnackBar.error( __( 'Please select a payment method.' ) );
            }

            const order     =   POS.order.getValue();
            const remaining =   Math.max( ( Number( order.total ) || 0 ) - ( Number( order.tendered ) || 0 ), 0 );

            try {
                if ( remaining > 0 ) {
                    /**
                     * Respect an amount already typed on the keypad when it exceeds
                     * the remaining due, so the selected change method receives the
                     * difference (e.g. 25 tendered on 23 due returns 2 change).
                     */
                    const amount    =   Math.max( this.enteredAmount, remaining );

                    POS.addPayment({
                        value: amount,
                        identifier: this.activePayment.identifier,
                        selected: false,
                        label: this.activePayment.label,
                        readonly: false,
                    });
                }

                this.submitOrder();
            } catch ( exception ) {
                nsSnackBar.error( exception?.message || __( 'Unable to process the payment.' ) );
            }
        },
        toggleDiscount() {
            if ( this.settings && this.settings.cart_discount === true ) {
                Popup.show( nsPosDiscountPopupVue, {
                    reference : this.order,
                    type : 'cart',
                    onSubmit : async ( response ) => {
                        await POS.updateCart( this.order, response );
                        POS.computePaid();
                    }
                });
            } else {
                return nsSnackBar.error( __( `You're not allowed to add a discount on the cart.` ) );
            }
        },
        async openCoupons() {
            try {
                await new Promise( ( resolve, reject ) => {
                    Popup.show( nsPosCouponsLoadPopupVue, { resolve, reject });
                });
            } catch( exception ) {
                // nothing to do when canceled
            }
        },
        async openSettings() {
            if ( ! this.settings || ! this.settings.edit_settings ) {
                return nsSnackBar.error( __( 'You\'re not allowed to edit the order settings.' ) );
            }

            try {
                await new Promise( ( resolve, reject ) => {
                    Popup.show( nsPosOrderSettingsVue, { resolve, reject, order : this.order });
                });
            } catch( exception ) {
                // nothing to do when canceled
            }
        },
        // no payment is necessary here so we'll proceed
        async submiAsUnpaid() {
            return new Promise( ( resolve, reject ) => {
                Popup.show( nsConfirmPopup, {
                    title: __( 'Save As Unpaid' ),
                    message: __( 'Are you sure you want to save this order as unpaid?' ),
                    onAction: async ( action ) => {
                        if ( action ) {
                            let order = POS.order.getValue();
                            order.payment_status = 'unpaid';
                            order.payments = [];

                            POS.order.next( order );
                            POS.refreshCart();

                            // During the process it might be handing to display a loading popup
                            const loadingPopup = Popup.show( nsPosLoadingPopupVue );

                            // We'll not attempt to submit the order.
                            try {
                                const submitPromise: HttpStatusResponse = await new Promise( ( resolve, reject ) => {
                                    POS.proceedSubmitting( order, resolve, reject );
                                });

                                // If the code reach here, the operation was successful. Let's display a message.
                                nsSnackBar.success( submitPromise.message );

                                // If the order is likely to be printed, we'll trigger the print method.
                                if ( this.printReceipt ) {
                                    POS.printOrderReceipt( submitPromise.data.order, 'silent' );
                                }

                                // the loading popup is still open, so we'll close it.
                                loadingPopup.close();

                                // From here we should have finish. There we'll close the popup.
                                this.popup.close();
                            } catch ( exception ) {
                                loadingPopup.close();
                                nsSnackBar.error( exception.message || __( 'An error occurred while saving the order as unpaid.' ) );
                            }
                        }
                    }
                })
            });
        },
        initChangeMethod() {
            const defaultId =   Number( POS.options?.getValue()?.ns_pos_registers_default_change_payment_type );
            const found     =   this.changeMethods.filter( method => Number( method.id ) === defaultId )[ 0 ];

            this.changeMethodId =   found ? found.id : ( this.changeMethods[ 0 ]?.id || null );
        },
        submitOrder( data = {}) {
            if ( this.isPaying ) {
                return;
            }

            const popup     =   Popup.show( nsPosLoadingPopupVue );

            this.isPaying   =   true;
            POS.cartTabs?.setPaying( true );

            try {

                const order     =   { ...POS.order.getValue(), change_payment_type: this.changeMethodId, ...data };

                POS.submitOrder( order ).then( result => {
                    // close spinner
                    popup.close();
                    POS.cartTabs?.setPaying( false );

                    nsHooks.doAction( 'ns-pos-payment-submit-settled', result );

                    nsSnackBar.success( result.message );

                    if ( this.printReceipt ) {
                        POS.printOrderReceipt( result.data.order, 'silent' );
                    }

                    // close payment popup
                    this.popup.close();
                }, ( error ) => {
                    this.isPaying   =   false;
                    POS.cartTabs?.setPaying( false );
                    // close loading popup
                    popup.close();

                    nsHooks.doAction( 'ns-pos-payment-submit-settled', error );

                    if ( error !== false ) {
                        // show error message
                        nsSnackBar.error( error.message );
                    }

                });
            } catch( exception ) {
                this.isPaying   =   false;
                POS.cartTabs?.setPaying( false );
                popup.close();

                nsHooks.doAction( 'ns-pos-payment-submit-settled', exception );

                // show error message
                nsSnackBar.error( exception.message || __( 'An unexpected error occurred while submitting the order.' ) );
                console.log( exception );
            }
        }
    }
}
</script>
<template>
    <div id="ns-payment-popup" class="w-full h-full md:w-auto md:h-auto md:p-2 flex items-center justify-center overflow-hidden" v-if="order">
        <div class="flex flex-col w-full h-full md:w-[860px] md:h-[640px] shadow-xl rounded-lg overflow-hidden bg-input-background">
            <div id="payment-header" class="flex flex-wrap items-center gap-2 p-1.5 border-b border-box-edge">
                <button type="button" @click="closePopup()" class="flex items-center px-2 py-1 border border-pos-button-edge rounded outline-hidden">
                    <i class="las la-arrow-left mr-1"></i>
                    <span>{{ __( 'Checkout Payment' ) }}</span>
                </button>
                <label class="flex items-center gap-1 text-sm">
                    <span>{{ __( 'Salesperson' ) }}</span>
                    <select :value="selectedSalespersonId" @change="selectSalesperson( $event )" class="border border-pos-button-edge rounded px-2 py-1 bg-input-background text-fontcolor outline-hidden">
                        <option v-for="user of salespersons" :key="user.id" :value="user.id">{{ user.username }}</option>
                    </select>
                </label>
                <label class="flex items-center gap-1 text-sm ml-auto cursor-pointer">
                    <input type="checkbox" v-model="printReceipt">
                    <span>{{ __( 'Print Receipt' ) }}</span>
                </label>
                <button type="button" @click="openSettings()" :title="__( 'Settings' )" class="w-8 h-8 flex items-center justify-center border border-pos-button-edge rounded outline-hidden">
                    <i class="las la-cog"></i>
                </button>
            </div>
            <div class="flex flex-auto flex-col gap-1.5 p-2 overflow-y-auto">
                <div id="payment-amount-area" class="flex flex-wrap items-center justify-between gap-2 border border-box-edge rounded p-2 elevation-surface">
                    <div>
                        <div class="text-xs text-font">{{ __( 'Total Due' ) }}</div>
                        <div class="text-3xl font-bold text-success-secondary"><ns-pos-amount :value="remainingAmount" compact /></div>
                        <div v-if="order.tendered > 0" class="text-xs text-font">{{ __( 'Total' ) }}: <ns-pos-amount :value="order.total" compact /></div>
                    </div>
                    <div class="flex flex-wrap gap-1.5">
                        <ns-button type="info" @click="openCoupons()"><i class="las la-tags"></i> {{ __( 'Coupon Code' ) }}</ns-button>
                        <ns-button type="warning" @click="toggleDiscount()"><i class="las la-percent"></i> {{ __( 'Order Discount' ) }} (<ns-pos-amount :value="order.discount" compact />)</ns-button>
                    </div>
                </div>
                <div id="payment-summary-area" class="grid gap-1.5" :class="combinedPayment ? 'grid-cols-1' : 'grid-cols-2'">
                    <div id="payment-received-display" v-if="! combinedPayment" class="border rounded p-1.5 elevation-surface" :class="allSelected ? 'border-2 border-success-secondary bg-success-primary/10' : 'border-box-edge'">
                        <div class="text-xs text-font flex items-center justify-between">
                            <span>{{ __( 'Received' ) }}</span>
                            <span v-if="allSelected" class="text-success-tertiary font-semibold">{{ __( 'Selected' ) }}</span>
                        </div>
                        <div class="text-xl font-bold">
                            <span v-if="selectedPaymentLabel" class="text-base font-semibold mr-1">{{ selectedPaymentLabel }}</span>
                            <ns-pos-amount :value="displayedTendered" :raw="displayedTenderedRaw" compact />
                        </div>
                    </div>
                    <div id="payment-status-display" class="border border-box-edge rounded p-1.5 elevation-surface" :class="displayedRemaining === 0 ? 'border-success-secondary' : ''">
                        <div class="text-xs text-font">{{ displayedChange > 0 ? __( 'Change' ) : __( 'Remaining' ) }}</div>
                        <div class="text-xl font-bold" :class="displayedRemaining === 0 ? 'text-success-secondary' : ''">
                            <span v-if="displayedRemaining > 0"><ns-pos-amount :value="displayedRemaining" compact /></span>
                            <span v-else-if="displayedChange > 0"><ns-pos-amount :value="displayedChange" compact /></span>
                            <span v-else>{{ __( 'Paid In Full' ) }}</span>
                        </div>
                        <div id="change-method-selector" v-if="displayedChange > 0" class="flex flex-wrap items-center gap-1.5 mt-1.5 pt-1.5 border-t border-box-edge text-sm">
                            <span class="text-xs text-font">{{ __( 'Change Method' ) }}</span>
                            <button type="button" v-for="option of changeMethods" :key="option.identifier"
                                @click="changeMethodId = option.id"
                                :class="changeMethodId === option.id ? 'bg-success-secondary text-white border-success-tertiary' : 'border-pos-button-edge text-fontcolor'"
                                class="border rounded px-2 h-7 text-xs outline-hidden flex items-center justify-center cursor-pointer">
                                {{ option.label }}
                            </button>
                        </div>
                    </div>
                </div>
                <div id="payment-list" v-if="combinedPayment" class="border border-box-edge rounded p-2 elevation-surface">
                    <div class="flex items-center justify-between mb-1 text-sm">
                        <strong class="text-fontcolor">{{ __( 'List Of Payments' ) }}</strong>
                    </div>
                    <div id="payment-method-cells" class="grid grid-cols-2 sm:grid-cols-3 gap-1.5">
                        <div
                            v-for="cell of paymentMethodCells" :key="cell.identifier"
                            @click="editPaymentMethod( cell )"
                            class="border border-pos-button-edge rounded px-2 py-1.5 cursor-pointer hover:border-success-secondary ns-payment-method-cell">
                            <div class="text-xs text-font flex items-center justify-between gap-1">
                                <span>{{ cell.label }}</span>
                                <button v-if="cell.editable" type="button" @click.stop="deletePaymentMethod( cell )" :title="__( 'Remove Payment' )" class="error rounded-full h-5 w-5 flex items-center justify-center">
                                    <i class="las la-times text-xs"></i>
                                </button>
                            </div>
                            <div class="text-lg font-bold text-fontcolor"><ns-pos-amount :value="cell.value" compact /></div>
                        </div>
                        <div v-if="paymentMethodCells.length === 0" class="col-span-full py-1 text-center text-font text-sm">{{ __( 'No Payment added.' ) }}</div>
                    </div>
                </div>
                <div id="payment-methods" class="flex flex-wrap items-center gap-2">
                    <label class="flex items-center gap-2 text-lg cursor-pointer border border-pos-button-edge rounded px-3 h-12">
                        <input type="checkbox" v-model="combinedPayment" @change="toggleCombinedPayment()" class="w-4 h-4">
                        <span>{{ __( 'Combined Payment' ) }}</span>
                    </label>
                    <button type="button" v-for="payment of paymentsType" :key="payment.identifier"
                        @click="select( payment )"
                        :class="paymentButtonClass( payment )"
                        class="border border-pos-button-edge rounded px-3 h-12 text-lg outline-hidden flex items-center justify-center gap-1.5">
                        <span v-if="isPaymentUsed( payment ) && ! ( activePayment && activePayment.identifier === payment.identifier )" class="w-2 h-2 rounded-full bg-success-tertiary"></span>
                        {{ payment.label }}
                    </button>
                </div>
                <div v-if="noteEditor" class="flex items-center gap-2 text-sm">
                    <span>{{ __( 'Note' ) }}</span>
                    <input v-model="orderNote" @input="saveOrderNote()" type="text" class="border border-pos-button-edge rounded p-1 flex-auto outline-hidden" :placeholder="__( 'Order note' )">
                </div>
                <div id="payment-numpad" class="flex flex-wrap gap-1.5 flex-auto">
                    <div class="flex-auto grid grid-cols-3 gap-1.5">
                        <div
                            @click="inputValue( key )"
                            :key="index"
                            v-for="(key,index) of keys"
                            class="select-none text-fontcolor text-xl border border-pos-button-edge rounded hover:bg-success-primary/10 hover:border-success-secondary h-11 flex items-center justify-center cursor-pointer">
                            <span v-if="key.identifier === 'next'" class="text-sm font-bold">{{ confirmActionLabel }}</span>
                            <span v-else-if="key.value !== undefined">{{ key.value }}</span>
                            <i v-else-if="key.icon" class="las" :class="key.icon"></i>
                        </div>
                    </div>
                    <div class="w-full md:w-32 grid gap-1.5">
                        <div
                            v-for="(amount, index) of amountShortcuts" :key="index"
                            @click="increaseBy({ value : amount })"
                            class="select-none text-fontcolor text-xl border border-pos-button-edge rounded hover:bg-success-primary/10 hover:border-success-secondary h-11 flex items-center justify-center cursor-pointer">
                            <span><ns-pos-amount :value="amount" compact /></span>
                        </div>
                        <div
                            @click="makeFullPayment()"
                            :class="isPaying ? 'opacity-50 pointer-events-none' : ''"
                            class="hover:brightness-110 bg-success-secondary border-success-tertiary text-xl text-white border rounded h-11 flex items-center justify-center cursor-pointer">
                            {{ __( 'Full Payment' ) }}
                        </div>
                    </div>
                </div>
                <div id="payment-amount-input" v-if="combinedPayment" class="flex justify-between items-center border-2 border-success-secondary rounded p-1.5 text-lg select-none">
                    <span>{{ __( 'Amount' ) }}</span>
                    <span class="font-bold text-fontcolor"><ns-pos-amount :value="enteredAmount" :raw="rawBackValue" compact /></span>
                </div>
                <div class="flex items-center justify-between text-xs text-font">
                    <span id="payment-action-hint">{{ paymentActionHint }}</span>
                </div>
            </div>
            <div id="payment-footer" class="flex flex-wrap justify-end gap-1.5 p-1.5 border-t border-box-edge">
                <ns-button v-if="order.tendered >= order.total" type="success" @click="submitOrder()">
                    <span><i class="las la-cash-register"></i> {{ __( 'Submit Payment' ) }}</span>
                </ns-button>
                <template v-else>
                    <ns-button v-if="order.tendered === 0" type="info" @click="submitOrder({ payment_status: 'unpaid' })">
                        <span><i class="las la-bookmark"></i> {{ __( 'Layaway' ) }} &mdash; <ns-pos-amount :value="expectedPayment" compact /></span>
                    </ns-button>
                    <ns-button v-if="order.tendered > 0" type="info" @click="submitOrder({ payment_status: 'unpaid' })">
                        <span><i class="las la-save"></i> {{ __( 'Update' ) }}</span>
                    </ns-button>
                    <ns-button v-if="order.tendered === 0" type="info" @click="submiAsUnpaid()">
                        <span><i class="las la-hands-helping"></i> {{ __( 'Save As Unpaid' ) }}</span>
                    </ns-button>
                </template>
            </div>
        </div>
    </div>
</template>
