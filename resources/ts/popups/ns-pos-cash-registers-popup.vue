<script>
import { nsHttpClient, nsSnackBar } from '../bootstrap';
import FormValidation from '~/libraries/form-validation';
import nsPosCashRegistersActionPopupVue from './ns-pos-cash-registers-action-popup.vue';
import nsNumpad from "~/components/ns-numpad.vue";
import popupResolver from '~/libraries/popup-resolver';
import { __ } from '~/libraries/lang';

export default {
    name: 'ns-pos-cash-registers-popup',
    props: [ 'popup' ],
    components: {
        nsNumpad
    },
    data() {
        return {
            registers: [],
            priorVerification: false,
            hasLoadedRegisters: false,
            validation: new FormValidation,
            amount: 0,
            settings: null,
            settingsSubscription: null,
            currentUserId: null,
        }
    },
    mounted() {
        this.loadCurrentUser();
        this.checkUsedRegister();

        this.settingsSubscription   =   POS.settings.subscribe( settings => {
            this.settings    =   settings;
        });
    },
    beforeDestroy() {
        this.settingsSubscription.unsubscribe();
    },
    computed: {
    },
    
    methods: {
        __,

        popupResolver,

        loadCurrentUser() {
            nsHttpClient.get( '/api/user' )
                .subscribe({
                    next: user => {
                        this.currentUserId  =   user?.id || null;
                    },
                    error: () => {}
                });
        },
        hasUsePermission() {
            if ( typeof POS === 'undefined' || typeof POS.userCan !== 'function' ) {
                return true;
            }

            return POS.userCan( 'nexopos.use.registers' );
        },
        async describeUsedBy( register ) {
            if ( ! register.used_by ) {
                return __( 'This cash register is already in use.' );
            }

            if ( this.currentUserId && Number( register.used_by ) === Number( this.currentUserId ) ) {
                return __( 'This cash register is already in use.' );
            }

            try {
                const user  =   await new Promise( ( resolve, reject ) => {
                    nsHttpClient.get( `/api/users/${register.used_by}` )
                        .subscribe({ next: resolve, error: reject });
                });

                return __( 'Cash register is being used by %s. Please close the session first.' )
                    .replace( '%s', user?.username || `#${register.used_by}` );
            } catch( exception ) {
                return __( 'Cash register is being used by %s. Please close the session first.' )
                    .replace( '%s', `#${register.used_by}` );
            }
        },
        async selectRegister( register ) {
            if ( ! this.hasUsePermission() ) {
                return nsSnackBar.error( __( 'Current account has no permission to use cash registers. Please contact an administrator.' ) );
            }

            if ( register.status === 'disabled' ) {
                return nsSnackBar.error( __( 'This cash register is disabled.' ) );
            }

            if ( register.status !== 'closed' ) {
                const message   =   await this.describeUsedBy( register );
                return nsSnackBar.error( message );
            }

            try {
                const response  =   await new Promise( ( resolve, reject ) => {
                    const title         =   __( 'Open Register : %s' ).replace( '%s', register.name );
                    const action        =   'open';
                    const register_id   =   register.id;
                    const identifier    =   'ns.cash-registers-opening'; // fields identifier
                    Popup.show( nsPosCashRegistersActionPopupVue, { resolve, reject, title, identifier, register, action, register_id })
                });

                this.popupResolver( response );                
            } catch( exception ) {
                this.popup.reject( exception );
            }
        },
        skipPopup() {
            this.popupResolver( null );
        },
        checkUsedRegister() {
            this.priorVerification  =   false;
            nsHttpClient.get( `/api/cash-registers/used` )
                .subscribe({
                    next: result => {
                        this.popup.params.resolve( result );
                        this.popup.close();
                    },
                    error: () => {
                        this.priorVerification  =   true;
                        nsSnackBar.info( __( 'No register is currently opened by you. Please choose a register.' ) );
                        this.loadRegisters();
                    }
                });
        },
        loadRegisters() {
            this.hasLoadedRegisters     =   false;
            nsHttpClient.get( `/api/cash-registers` )
                .subscribe({
                    next: result => {
                        this.registers              =   result;
                        this.hasLoadedRegisters     =   true;
                    },
                    error: error => {
                        const message   =   String( error?.message || '' );

                        if ( error?.status === 403 || message.includes( 'nexopos.use.registers' ) || message.includes( 'nexopos.read.registers' ) ) {
                            return nsSnackBar.error( __( 'Current account has no permission to use cash registers. Please contact an administrator.' ) );
                        }

                        nsSnackBar.error( message || __( 'An unexpected error occurred.' ) );
                    }
                })
        },
        getClass( register ) {
            switch( register.status ) {
                case 'in-use':
                    return 'elevation-surface warning cursor-not-allowed';
                case 'disabled':
                    return 'elevation-surface cursor-not-allowed';
                case 'available':
                    return 'elevation-surface success';
            }
            return 'elevation-surface hoverable cursor-pointer';
        }
    }
}
</script>
<template>
    <div>
        <div v-if="priorVerification === false" class="h-full w-full py-10 flex justify-center items-center">
            <ns-spinner size="24" border="8"></ns-spinner>
        </div>
        <div v-if="priorVerification" 
            id="ns-pos-cash-registers-popup"
            class="w-95vw md:w-[60vw] lg:w-[60vw] xl:w-[40vw] flex flex-col overflow-hidden" :class="priorVerification ? 'shadow-lg ns-box' : ''">
            <div class="title p-2 border-b ns-box-header flex justify-between items-center">
                <h3 class="font-semibold">{{ __( 'Open The Cash Register' ) }}</h3>
                <div class="flex items-center gap-2">
                    <button v-if="popup.params.allowSkip" type="button" @click="skipPopup()" class="rounded-full border ns-close-button px-3 text-sm py-1">{{ __( 'Skip' ) }}</button>
                    <a v-if="settings" :href="settings.urls.orders_url" class="rounded-full border ns-close-button px-3 text-sm py-1">{{ __( 'Exit To Orders' ) }}</a>
                </div>
            </div>                
            <div v-if="! hasLoadedRegisters" class="py-10 flex-auto overflow-y-auto flex items-center justify-center">
                <ns-spinner size="16" border="4"></ns-spinner>
            </div>
            <div class="flex-auto overflow-y-auto" v-if="hasLoadedRegisters">
                <div class="grid grid-cols-3">
                    <div @click="selectRegister( register )" v-for="(register, index) of registers" 
                        :class="getClass( register )"
                        :key="index" class="border flex items-center justify-center flex-col p-3">
                        <i class="las la-cash-register text-6xl"></i>
                        <h3 class="text-semibold text-center">{{ register.name }}</h3>
                        <span class="text-sm">({{ register.status_label }})</span>
                    </div>
                </div>
                <div v-if="registers.length === 0" class="p-2 alert text-white">
                    {{ __( 'No cash register has been created yet.' ) }} &mdash; <a class="font-bold hover:underline" :href="settings.urls.registers_url">{{ __( 'Create Cash Register' ) }}</a>
                </div>
            </div>
        </div>
    </div>
</template>