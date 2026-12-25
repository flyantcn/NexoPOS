<template>
	<!-- 左侧顶部外露：160px 条码输入控件 + 右侧放大镜（回车或点击放大镜才搜索） -->
	<div v-if="mode === 'entry'"
        class="w-[160px] shrink-0 flex items-center overflow-hidden bg-input-background border border-pos-button-edge text-fontcolor">
        <input ref="search" v-model="barcode" type="text" :aria-label="__('Barcode')"
            @keyup.enter="submitSearch(barcode.trim())"
            class="min-w-0 flex-auto h-10 text-sm bg-input-background text-fontcolor outline-hidden px-1.5" />
        <button type="button" :title="__('Search for products.')" @click="submitBarcodeOrOpenSearch()"
            class="shrink-0 w-7 h-10 flex items-center justify-center border-l border-pos-button-edge outline-hidden transition-colors hover:bg-input-button-active/50">
			<i class="las la-search"></i>
		</button>
	</div>
	<!-- Grid Tools 下拉组：合并切换 + 扫码状态 -->
	<div v-else-if="mode === 'grid-tools'" class="w-full flex flex-col text-fontcolor">
		<button :title="__('Toggle merging similar products.')" @click="posToggleMerge()"
			:class="settings.ns_pos_items_merge ? 'bg-input-button-active' : ''"
			class="outline-hidden w-full h-10 flex items-center gap-2 px-2 hover:bg-input-button-hover">
			<i class="las la-compress-arrows-alt"></i>
			<span>{{ __('Merge Similar Products') }}</span>
		</button>
		<template v-if="options.ns_pos_barcode_reader_type === 'wireless'">
			<div v-if="!settings.marketplace_connected" class="ns-button border-t border-input-edge text-error-secondary">
				<button :title="__('Connect/Disconnect wireless barcode reader.')"
					@click="inviteToMyNexoPOSConnexion()"
					class="outline-hidden w-full h-10 flex items-center gap-2 px-2">
					<i class="las la-exclamation-triangle text-lg"></i>
					<span>{{ __('Connect Barcode Reader') }}</span>
				</button>
			</div>
			<ns-pos-grid-wireless-barcode v-else></ns-pos-grid-wireless-barcode>
		</template>
		<div v-else class="w-full h-10 flex items-center gap-2 px-2 border-t border-input-edge bg-input-button-active">
			<i class="las la-barcode"></i>
			<span>{{ __('Barcode scanner is active.') }}</span>
		</div>
	</div>
	<!-- 兼容旧用法 -->
	<div v-else :class="embedded ? 'flex-auto min-w-64 border-0 rounded-none' : 'border rounded'"
		class="flex overflow-hidden bg-input-background border-input-edge text-fontcolor">
		<div class="ns-button">
			<button :title="__('Search for products.')" @click="openSearchPopup()"
				class="w-10 h-10 border-r border-input-edge outline-hidden hover:bg-input-button-hover">
				<i class="las la-search"></i>
			</button>
		</div>
		<div>
			<button :title="__('Toggle merging similar products.')" @click="posToggleMerge()"
				:class="settings.ns_pos_items_merge ? 'bg-input-button-active' : ''"
				class="outline-hidden w-10 h-10 bg-box-background border-input-edge border-r hover:bg-input-button-hover">
                        <i class="las la-compress-arrows-alt"></i>
			</button>
		</div>
		<template v-if="options.ns_pos_barcode_reader_type === 'wireless'">
			<div v-if="!settings.marketplace_connected" class="ns-button border-r border-input-edge text-error-secondary">
				<button :title="__('Connect/Disconnect wireless barcode reader.')"
					@click="inviteToMyNexoPOSConnexion()"
					class="outline-hidden">
					<span class="px-2 h-10 flex items-center justify-center"><i
							class="las la-exclamation-triangle text-lg"></i></span>
				</button>
			</div>
			<ns-pos-grid-wireless-barcode v-else></ns-pos-grid-wireless-barcode>
		</template>
		<div v-else>
			<button :title="__('Barcode scanner is active. Scan without clicking any field.')"
				class="outline-hidden w-10 h-10 border-r bg-input-button-active border-input-edge cursor-default">
				<i class="las la-barcode"></i>
			</button>
		</div>
		<input ref="search" v-model="barcode" type="text" :aria-label="__('Barcode')"
			class="min-w-0 flex-auto bg-input-background text-fontcolor outline-hidden px-2" />
		<div class="ns-button">
			<button v-if="showPinnedProducts" type="button" @click="openPinnedProducts()"
				class="shrink-0 border-l px-3 h-10 font-semibold">
				<i class="las la-thumbtack mr-1"></i>{{ __('Pinned Products') }}
			</button>
		</div>
	</div>
</template>
<script lang="ts">
import { nsHttpClient, nsSnackBar } from '../../../bootstrap';
import { __ } from '~/libraries/lang';
import nsPosSearchProductVue from '~/popups/ns-pos-search-product.vue';
import nsPosPinnedProductsPopup from '~/popups/ns-pos-pinned-products-popup.vue';
import NsPosGridWirelessBarcode from './ns-pos-grid-wireless-barcode.vue';
import { ProductUnitPromise } from './queues/products/product-unit';

declare const nsNotice;

export default {
	name: 'ns-pos-product-entry-toolbar',
	props: {
		embedded: { type: Boolean, default: false },
		showPinnedProducts: { type: Boolean, default: false },
		mode: { type: String, default: 'full' }
	},
	components: { 'ns-pos-grid-wireless-barcode': NsPosGridWirelessBarcode },
	data() {
		return {
			barcode: '',
			options: {},
			settings: {},
			interval: null,
			optionsSubscriber: null,
			settingsSubscriber: null,
			wirelessStateSubscriber: null,
			// Global barcode-scanner capture (no input focus required).
			scanBuffer: '',
			scanLastKeyAt: 0,
			scanResetTimeout: null
		};
	},
	mounted() {
		this.settingsSubscriber = POS.settings.subscribe((settings) => {
			this.settings = settings;
		});
		this.optionsSubscriber = POS.options.subscribe((options) => (this.options = options));
		this.wirelessStateSubscriber = POS.wirelessBarcodeState.property('barcode').subscribe((state) => {
			if (typeof state === 'string' && state.length > 0) this.submitSearch(state);
		});
		// Capture barcode-scanner keystrokes globally so the barcode field never
		// needs focus (and therefore never pops up the on-screen keyboard).
		// Only the entry/full instance owns the global listener; the Grid Tools
		// instance is purely presentational and must not duplicate capture.
		if (this.mode !== 'grid-tools') {
			document.addEventListener('keydown', this.onGlobalKeydown, true);
			nsHooks.addAction('ns-after-cart-changed', 'ns-pos-product-entry-toolbar', () => {
				POS.wirelessBarcodeState.update({ barcode: '' });
			});
			for (const shortcut in nsShortcuts) {
				if (shortcut === 'ns_pos_keyboard_quick_search') {
					nsHotPress
						.create('search-popup')
						.whenNotVisible(['.is-popup', '#product-search'])
						.whenPressed(nsShortcuts[shortcut] !== null ? nsShortcuts[shortcut].join('+') : null, (event) => {
							event.preventDefault();
							this.openSearchPopup();
						});
				}
				if (shortcut === 'ns_pos_keyboard_toggle_merge') {
					nsHotPress
						.create('toggle-merge')
						.whenNotVisible(['.is-popup'])
						.whenPressed(nsShortcuts[shortcut] !== null ? nsShortcuts[shortcut].join('+') : null, (event) => {
							event.preventDefault();
							this.posToggleMerge();
						});
				}
			}
		}
	},
	unmounted() {
		this.settingsSubscriber?.unsubscribe();
		this.optionsSubscriber?.unsubscribe();
		this.wirelessStateSubscriber?.unsubscribe();
		clearTimeout(this.scanResetTimeout);
		if (this.mode !== 'grid-tools') {
			document.removeEventListener('keydown', this.onGlobalKeydown, true);
			nsHooks.removeAction('ns-after-cart-changed', 'ns-pos-product-entry-toolbar');
			nsHotPress.destroy('search-popup');
			nsHotPress.destroy('toggle-merge');
		}
	},
	methods: {
		__,
		openSearchPopup() {
			Popup.show(nsPosSearchProductVue);
		},
		submitBarcodeOrOpenSearch() {
			const code = ( this.barcode || '' ).trim();
			if ( code.length > 0 ) {
				this.submitSearch(code);
			} else {
				this.openSearchPopup();
			}
		},
		openPinnedProducts() {
			Popup.show(nsPosPinnedProductsPopup);
		},
		posToggleMerge() {
			POS.set('ns_pos_items_merge', !this.settings.ns_pos_items_merge);
		},
		/**
		 * Global barcode-capture. A scanner emits characters very quickly and
		 * ends with Enter. We only capture when the user is not typing into a
		 * field and no popup is open, so normal keyboard work is untouched.
		 */
		isEditableTarget(target: any): boolean {
			if (!target) return false;
			const tag = target.tagName;
			return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || target.isContentEditable === true;
		},
		resetScanBuffer() {
			this.scanBuffer = '';
			this.scanLastKeyAt = 0;
		},
		onGlobalKeydown(event: KeyboardEvent) {
			if (document.querySelectorAll('.is-popup').length > 0) return;
			if (this.isEditableTarget(event.target)) return;

			const now = Date.now();

			if (event.key === 'Enter') {
				const code = this.scanBuffer.trim();
				const elapsed = now - this.scanLastKeyAt;
				// A scanner types fast (<80ms/char) and produces a code >=4 chars.
				if (code.length >= 4 && elapsed <= 2000) {
					event.preventDefault();
					this.resetScanBuffer();
					clearTimeout(this.scanResetTimeout);
					this.submitSearch(code);
				} else {
					this.resetScanBuffer();
				}
				return;
			}

			// Only single printable characters make up a barcode.
			if (event.key.length !== 1 || event.ctrlKey || event.altKey || event.metaKey) return;

			const gap = this.scanLastKeyAt ? now - this.scanLastKeyAt : 0;
			// Reset when this looks like slow human typing or a new sequence.
			if (this.scanBuffer.length === 0 || gap > 80) {
				this.scanBuffer = '';
			}
			this.scanBuffer += event.key;
			this.scanLastKeyAt = now;

			clearTimeout(this.scanResetTimeout);
			this.scanResetTimeout = setTimeout(() => this.resetScanBuffer(), 300);
		},
		async resolveBarcodeProduct(result) {
			if (result.unit === null && result.product.id) {
				const unitResult: any = await new ProductUnitPromise({ $original: () => result.product }).run();
				result.unitQuantity = result.product.unit_quantities.find(
					(quantity) => quantity.id === unitResult.unit_quantity_id
				);
				result.unit = result.unitQuantity.unit;
			}
			const product: any = {
				name: result.product.name,
				id: result.product.id,
				product_type: result.product.product_type,
				rate: result.product.rate,
				tax_group_id: result.product.tax_group_id,
				tax_type: result.product.tax_type,
				unit_id: result.unit.id,
				unit_price: result.unitQuantity.sale_price,
				price_gross: result.unitQuantity.sale_price_gross,
				price_net: result.unitQuantity.sale_price_net,
				unit_name: result.unit.name,
				unitQuantity: result.unitQuantity
			};
			if (result.scale?.type === 'weight') product.quantity = result.scale.value;
			if (result.scale?.type === 'price') {
				const unitPrice =
					result.product.selectedUnitQuantity?.sale_price || result.product.unit_quantities[0]?.sale_price || 0;
				if (unitPrice > 0) product.quantity = result.scale.value / unitPrice;
			}
			return product;
		},
		submitSearch(value) {
			if (!value.length) return;
			const url = nsHooks.applyFilters(
				'ns-pos-submit-search-url',
				`/api/products/search/using-barcode/${value}`,
				value
			);
			nsHttpClient.get(url).subscribe({
				next: async (result) => {
					this.barcode = '';
					try {
						POS.addToCart(await this.resolveBarcodeProduct(result), true);
					} catch (error) {
						nsSnackBar.error(__('An unexpected error occurred while fetching the unit quantity for this product.'));
					}
				},
				error: (error) => {
					this.barcode = '';
					nsSnackBar.error(error.message);
				}
			});
		},
		inviteToMyNexoPOSConnexion() {
			nsNotice.info(
				__('Authentication Required'),
				__('You need to connect your installation to My NexoPOS for using websocket features.'),
				{
					actions: {
						close: { type: 'info', label: __('No thanks') },
						confirm: {
							label: __('Continue'),
							type: 'error',
							onClick: () => {
								document.location = POS.settings.getValue().urls.marketplace_url;
							}
						}
					}
				}
			);
		}
	}
};
</script>
