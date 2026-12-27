<template>
    <div class="ns-button default">
        <button @click="openShiftOptions()" class="rounded shadow flex-shrink-0 h-12 flex items-center px-2 py-1 text-sm bg-success-secondary text-white">
            <i class="mr-1 text-xl las la-sign-out-alt"></i>
            <span>{{ __( 'Shift Handover' ) }}</span>
        </button>
    </div>
</template>
<script>
import nsPosCashRegistersPopupVue from '~/popups/ns-pos-cash-registers-popup.vue';
import nsPosCashRegistersOptionsPopupVue from '~/popups/ns-pos-cash-registers-options-popup.vue';
import { nsSnackBar } from '~/bootstrap';
import { __ } from '~/libraries/lang';
import { nsCurrency } from '~/filters/currency';

export default {
    name: 'ns-pos-shift-button',
    data() {
        return {
            settings: null,
            settingsSubscriber: null,
            currentUserId: null,
        }
    },
    mounted() {
        nsHttpClient.get( '/api/user' )
            .subscribe({
                next: user => {
                    this.currentUserId  =   user?.id || null;
                },
                error: () => {}
            });

        this.settingsSubscriber = POS.settings.subscribe( settings => {
            this.settings   =   settings;
        });
    },
    unmounted() {
        this.settingsSubscriber.unsubscribe();
    },
    methods: {
        __,
        nsCurrency,

        updateOrderRegister( register ) {
            const order         =   POS.order.getValue();
            order.register_id   =   register.id;
            POS.order.next( order );
        },

        async ensureOpenRegister() {
            if ( typeof POS.userCan === 'function' && ! POS.userCan( 'nexopos.use.registers' ) ) {
                nsSnackBar.error( __( 'Current account has no permission to use cash registers. Please contact an administrator.' ) );
                return null;
            }

            let selected    =   this.settings ? this.settings.register : undefined;

            if ( selected ) {
                try {
                    const latest    =   await new Promise( ( resolve, reject ) => {
                        nsHttpClient.get( `/api/cash-registers/${selected.id}` )
                            .subscribe({ next: resolve, error: reject });
                    });

                    if ( latest && latest.status === 'opened' ) {
                        if ( latest.used_by && this.currentUserId && Number( latest.used_by ) !== Number( this.currentUserId ) ) {
                            let usedBy  =   `#${latest.used_by}`;

                            try {
                                const user  =   await new Promise( ( resolve, reject ) => {
                                    nsHttpClient.get( `/api/users/${latest.used_by}` )
                                        .subscribe({ next: resolve, error: reject });
                                });

                                usedBy  =   user?.username || usedBy;
                            } catch ( exception ) {}

                            nsSnackBar.error( __( 'Cash register is being used by %s. Please close the session first.' ).replace( '%s', usedBy ) );
                            return null;
                        }

                        POS.set( 'register', latest );
                        this.updateOrderRegister( latest );
                        return { register: latest, justOpened: false };
                    }
                } catch ( exception ) {
                    // The stored register might have been removed: reopen below.
                }
            }

            nsSnackBar.info( __( 'Please open the cash register before handover.' ) );

            const response  =   await new Promise( ( resolve, reject ) => {
                Popup.show( nsPosCashRegistersPopupVue, { resolve, reject }, {
                    closeOnOverlayClick: false
                });
            });

            const opened    =   response?.data?.register || response?.register || null;

            if ( ! opened ) {
                return null;
            }

            POS.set( 'register', opened );
            this.updateOrderRegister( opened );

            return { register: opened, justOpened: true };
        },

        async showShiftSummary( register ) {
            try {
                const history   =   await new Promise( ( resolve, reject ) => {
                    nsHttpClient.get( `/api/cash-registers/session-history/${register.id}` )
                        .subscribe({ next: resolve, error: reject });
                });

                const summary   =   history?.summary || [];

                if ( summary.length > 0 ) {
                    const details   =   summary.slice( 0, 3 )
                        .map( item => `${item.label}: ${nsCurrency( item.value )}` )
                        .join( ' | ' );

                    nsSnackBar.info( `${register.name} — ${details}` );
                }
            } catch ( exception ) {
                // Summary is informational only; the options popup still opens.
            }
        },

        async openShiftOptions() {
            try {
                const session   =   await this.ensureOpenRegister();

                if ( ! session ) {
                    return;
                }

                const register  =   session.register;

                /**
                 * When the cashier had to open a register from the guide popup,
                 * stay on POS: the options popup is only for an already opened shift.
                 */
                if ( session.justOpened ) {
                    return;
                }

                await this.showShiftSummary( register );

                const response  =   await new Promise( ( resolve, reject ) => {
                    Popup.show( nsPosCashRegistersOptionsPopupVue, { resolve, reject });
                });

                if ( response && response.button === 'close_register' ) {
                    delete this.settings.register;
                    POS.settings.next( this.settings );
                    POS.reset();
                } else if ( response && response.button === 'switch_register' ) {
                    delete this.settings.register;
                    POS.settings.next( this.settings );

                    const order     =   POS.order.getValue();
                    delete order.register_id;
                    POS.order.next( order );

                    try {
                        const switched   =   await new Promise( ( resolve, reject ) => {
                            Popup.show( nsPosCashRegistersPopupVue, { resolve, reject }, {
                                closeOnOverlayClick: false
                            });
                        });

                        const opened    =   switched?.data?.register || switched?.register || null;

                        if ( opened ) {
                            POS.set( 'register', opened );
                            this.updateOrderRegister( opened );
                        } else {
                            POS.initRegisterSession().catch( () => {} );
                        }
                    } catch ( exception ) {
                        POS.initRegisterSession().catch( () => {} );
                    }
                }
            } catch ( error ) {
                if ( error && Object.keys( error ).length > 0 ) {
                    nsSnackBar.error( error.message );
                }
            }
        }
    }
}
</script>
