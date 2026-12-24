/* global jQuery, wasrAdminShipping, woocommerce_admin_meta_boxes */
( function ( $ ) {
	'use strict';

	if ( typeof wasrAdminShipping === 'undefined' ) {
		return;
	}

	var config = wasrAdminShipping;
	var i18n   = config.i18n || {};

	var state = {
		orderId: 0,
		token: '',
		selectedRateId: '',
		isBusy: false,
		currentXhr: null,
		$modal: null
	};

	/**
	 * Guard against Dashify Pro's global document keydown handler for `j`/`k`
	 * order navigation while the shipping calculator modal is open.
	 *
	 * @param {KeyboardEvent} event
	 */
	function blockExternalOrderShortcuts( event ) {
		if ( ! state.$modal || ! state.$modal.length ) {
			return;
		}

		var key = ( event.key || '' ).toLowerCase();
		if ( 'j' !== key && 'k' !== key ) {
			return;
		}

		var tag = event.target && event.target.tagName ? event.target.tagName.toUpperCase() : '';
		if ( 'INPUT' === tag || 'TEXTAREA' === tag || 'SELECT' === tag ) {
			return;
		}

		event.stopImmediatePropagation();
	}

	/**
	 * Read a single input/select field value safely from the order form.
	 *
	 * @param {string} selector
	 * @return {string}
	 */
	function readField( selector ) {
		var $el = $( selector );
		if ( ! $el.length ) {
			return '';
		}
		var val = $el.val();
		return null === val || undefined === val ? '' : String( val ).trim();
	}

	/**
	 * Read live shipping or billing address values directly from the Order Details form,
	 * ensuring unsaved addresses on "Add New Order" are quoted accurately.
	 *
	 * @param {'shipping'|'billing'} prefix
	 * @return {Object}
	 */
	function readOrderAddress( prefix ) {
		return {
			company:   readField( '#_' + prefix + '_company' ),
			country:   readField( '#_' + prefix + '_country' ),
			state:     readField( '#_' + prefix + '_state' ),
			postcode:  readField( '#_' + prefix + '_postcode' ),
			city:      readField( '#_' + prefix + '_city' ),
			address_1: readField( '#_' + prefix + '_address_1' ),
			address_2: readField( '#_' + prefix + '_address_2' )
		};
	}

	/**
	 * Mirror WooCommerce's taxable address selection for post-apply tax recalculation.
	 *
	 * @param {Object} shipping
	 * @param {Object} billing
	 * @return {Object}
	 */
	function getTaxableAddress( shipping, billing ) {
		var taxBasedOn = ( typeof woocommerce_admin_meta_boxes !== 'undefined' && woocommerce_admin_meta_boxes.tax_based_on )
			? woocommerce_admin_meta_boxes.tax_based_on
			: 'shipping';

		if ( 'base' === taxBasedOn && typeof woocommerce_admin_meta_boxes !== 'undefined' ) {
			return {
				country:  woocommerce_admin_meta_boxes.base_country || '',
				state:    woocommerce_admin_meta_boxes.base_state || '',
				postcode: woocommerce_admin_meta_boxes.base_postcode || '',
				city:     woocommerce_admin_meta_boxes.base_city || ''
			};
		}

		if ( 'billing' === taxBasedOn ) {
			return {
				country:  billing.country || '',
				state:    billing.state || '',
				postcode: billing.postcode || '',
				city:     billing.city || ''
			};
		}

		// Default: shipping address with billing fallback when shipping is empty.
		var hasShipping = Boolean( shipping.country || shipping.postcode || shipping.city || shipping.address_1 );
		var source      = hasShipping ? shipping : billing;

		return {
			country:  source.country || '',
			state:    source.state || '',
			postcode: source.postcode || '',
			city:     source.city || ''
		};
	}

	/**
	 * Read any live/edited product quantities from the Order Items table.
	 *
	 * @return {Object}
	 */
	function readLiveItemQuantities() {
		var quantities = {};

		$( '#order_line_items tr.item[data-order_item_id]' ).each( function () {
			var $row   = $( this );
			var itemId = $row.data( 'order_item_id' );
			var $qty   = $row.find( 'input.quantity' );

			if ( itemId && $qty.length ) {
				var val = $qty.val();
				if ( '' !== val && ! isNaN( Number( val ) ) ) {
					quantities[ itemId ] = val;
				}
			}
		} );

		return quantities;
	}

	/**
	 * Serialize Order Items form inputs only if any edit row is currently open
	 * so unsaved line-item edits are preserved when applying shipping.
	 *
	 * @return {string}
	 */
	function getPendingEditedItemsSerialized() {
		var $openEdits = $( 'table.woocommerce_order_items tbody#order_line_items .edit:visible' );
		if ( ! $openEdits.length ) {
			return '';
		}

		return $( 'table.woocommerce_order_items :input[name], .wc-order-totals-items :input[name]' ).serialize();
	}

	/**
	 * Resolve the current order ID from the button or WooCommerce globals.
	 *
	 * @param {jQuery} $trigger
	 * @return {number}
	 */
	function resolveOrderId( $trigger ) {
		var fromBtn = parseInt( $trigger.data( 'order-id' ), 10 );
		if ( fromBtn > 0 ) {
			return fromBtn;
		}

		if ( typeof woocommerce_admin_meta_boxes !== 'undefined' && woocommerce_admin_meta_boxes.post_id ) {
			var fromWc = parseInt( woocommerce_admin_meta_boxes.post_id, 10 );
			if ( fromWc > 0 ) {
				return fromWc;
			}
		}

		var fromInput = parseInt( $( '#post_ID' ).val(), 10 );
		return fromInput > 0 ? fromInput : 0;
	}

	/**
	 * Escape plain text safely for HTML insertion.
	 *
	 * @param {string} str
	 * @return {string}
	 */
	function escapeHtml( str ) {
		return String( str === null || str === undefined ? '' : str )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#039;' );
	}

	/**
	 * Show loading indicator inside the modal.
	 *
	 * @param {string} message
	 */
	function renderLoading( message ) {
		if ( ! state.$modal ) {
			return;
		}

		state.isBusy = true;
		state.$modal.find( '#wasr-btn-apply' ).prop( 'disabled', true );
		state.$modal.find( '.wasr-refresh-rates' ).prop( 'disabled', true );
		state.$modal.find( '.wasr-modal-notices' ).empty();
		state.$modal.find( '.wasr-modal-content-area' ).html(
			'<div class="wasr-loading-state">' +
				'<span class="spinner is-active"></span>' +
				'<p class="wasr-loading-text">' + escapeHtml( message || i18n.calculating ) + '</p>' +
			'</div>'
		);
	}

	/**
	 * Render notice banners inside the modal.
	 *
	 * @param {string[]} errors
	 * @param {string[]} warnings
	 * @param {string[]} infos
	 */
	function renderNotices( errors, warnings, infos ) {
		if ( ! state.$modal ) {
			return;
		}

		var html = '';

		( errors || [] ).forEach( function ( msg ) {
			html += '<div class="wasr-notice wasr-notice-error">' + escapeHtml( msg ) + '</div>';
		} );

		( warnings || [] ).forEach( function ( msg ) {
			html += '<div class="wasr-notice wasr-notice-warning">' + escapeHtml( msg ) + '</div>';
		} );

		( infos || [] ).forEach( function ( msg ) {
			html += '<div class="wasr-notice wasr-notice-info">' + escapeHtml( msg ) + '</div>';
		} );

		state.$modal.find( '.wasr-modal-notices' ).html( html );
	}

	/**
	 * Render destination, matched shipping zone, and package summary card.
	 *
	 * @param {Object} data
	 */
	function renderSummary( data ) {
		if ( ! state.$modal ) {
			return;
		}

		var $summary = state.$modal.find( '.wasr-modal-summary' );
		var summary  = data.summary || {};
		var rows     = [];

		if ( summary.destination_formatted ) {
			var destHtml = escapeHtml( summary.destination_formatted );
			if ( data.used_billing_fallback ) {
				destHtml += ' <span class="wasr-badge wasr-badge-fallback">' + escapeHtml( i18n.billingFallbackBadge ) + '</span>';
			}
			rows.push(
				'<div class="wasr-summary-row">' +
					'<span class="wasr-summary-label">' + escapeHtml( i18n.destinationLabel ) + '</span>' +
					'<span class="wasr-summary-value">' + destHtml + '</span>' +
				'</div>'
			);
		}

		if ( data.zone_name ) {
			rows.push(
				'<div class="wasr-summary-row">' +
					'<span class="wasr-summary-label">' + escapeHtml( i18n.zoneLabel ) + '</span>' +
					'<span class="wasr-summary-value">' + escapeHtml( data.zone_name ) + '</span>' +
				'</div>'
			);
		}

		if ( summary.shippable_qty > 0 ) {
			var qty      = summary.shippable_qty;
			var qtyLabel = ( 1 === Number( qty ) ? i18n.itemsCountSingle : i18n.itemsCountPlural ).replace( '%s', qty );
			var pkgText  = qtyLabel;

			if ( Number( summary.total_weight ) > 0 ) {
				pkgText += ' · ' + summary.total_weight + ' ' + ( summary.weight_unit || '' );
			}

			rows.push(
				'<div class="wasr-summary-row">' +
					'<span class="wasr-summary-label">' + escapeHtml( i18n.packageLabel ) + '</span>' +
					'<span class="wasr-summary-value">' + escapeHtml( pkgText ) + '</span>' +
				'</div>'
			);
		}

		if ( rows.length ) {
			$summary.html( rows.join( '' ) ).removeAttr( 'hidden' );
		} else {
			$summary.empty().attr( 'hidden', 'hidden' );
		}
	}

	/**
	 * Render grouped carrier/method shipping rates inside the modal.
	 *
	 * @param {Object} data
	 */
	function renderCalculationResponse( data ) {
		if ( ! state.$modal ) {
			return;
		}

		state.isBusy         = false;
		state.token          = data.token || '';
		state.selectedRateId = '';

		var $applyBtn   = state.$modal.find( '#wasr-btn-apply' );
		var $refreshBtn = state.$modal.find( '.wasr-refresh-rates' );
		var $keepLabel  = state.$modal.find( '.wasr-keep-existing-label' );
		var $keepInput  = state.$modal.find( '#wasr-keep-existing-shipping' );
		var $content    = state.$modal.find( '.wasr-modal-content-area' );

		$refreshBtn.prop( 'disabled', false );
		$applyBtn.prop( 'disabled', true ).text( i18n.applyButton );

		renderSummary( data );

		var existingCount = Number( data.existing_shipping_count || 0 );
		var infos         = [];

		if ( existingCount > 0 && data.can_calculate && Number( data.total_rate_count || 0 ) > 0 ) {
			$keepLabel.removeAttr( 'hidden' );
			$keepInput.prop( 'checked', false );

			var titles = ( data.existing_shipping_titles || [] ).filter( Boolean ).join( ', ' );
			if ( titles && i18n.replacingNotice ) {
				infos.push( i18n.replacingNotice.replace( '%s', titles ) );
			}
		} else {
			$keepLabel.attr( 'hidden', 'hidden' );
			$keepInput.prop( 'checked', false );
		}

		renderNotices( data.errors || [], data.warnings || [], infos );

		if ( ! data.can_calculate ) {
			$content.empty();
			return;
		}

		var groups = Array.isArray( data.groups ) ? data.groups : [];
		if ( ! groups.length ) {
			$content.html(
				'<div class="wasr-empty-state">' + escapeHtml( i18n.noRatesOverall ) + '</div>'
			);
			return;
		}

		var html = '<div class="wasr-rate-groups">';

		groups.forEach( function ( group ) {
			var rates     = Array.isArray( group.rates ) ? group.rates : [];
			var rateCount = rates.length;

			html += '<section class="wasr-rate-group" data-method-id="' + escapeHtml( group.method_id || '' ) + '">';
			html += '<div class="wasr-rate-group-header">';
			html += '<h2 class="wasr-rate-group-title">' + escapeHtml( group.title || group.method_title || group.method_id ) + '</h2>';
			html += '<span class="wasr-rate-group-count">' + escapeHtml( String( rateCount ) ) + '</span>';
			html += '</div>';

			if ( rateCount > 0 ) {
				html += '<div class="wasr-rate-list" role="radiogroup">';
				rates.forEach( function ( rate ) {
					var rateId    = String( rate.rate_id || '' );
					var inputId   = 'wasr-rate-' + rateId.replace( /[^a-zA-Z0-9_-]/g, '_' );
					var costHtml  = rate.cost_html ? rate.cost_html : escapeHtml( rate.formatted_cost || '' );
					var metaHtml  = rate.meta_summary
						? '<span class="wasr-rate-meta">' + escapeHtml( rate.meta_summary ) + '</span>'
						: '';

					html += '<label class="wasr-rate-option" for="' + escapeHtml( inputId ) + '">';
					html += '<input type="radio" name="wasr_selected_rate" id="' + escapeHtml( inputId ) + '" value="' + escapeHtml( rateId ) + '" />';
					html += '<span class="wasr-rate-info">';
					html += '<span class="wasr-rate-label">' + escapeHtml( rate.label || '' ) + '</span>';
					html += metaHtml;
					html += '</span>';
					html += '<span class="wasr-rate-cost">' + costHtml + '</span>';
					html += '</label>';
				} );
				html += '</div>';
			} else if ( group.notice ) {
				html += '<p class="wasr-group-empty-note">' + escapeHtml( group.notice ) + '</p>';
			}

			html += '</section>';
		} );

		html += '</div>';

		if ( 0 === Number( data.total_rate_count || 0 ) ) {
			html = '<div class="wasr-empty-state">' + escapeHtml( i18n.noRatesOverall ) + '</div>' + html;
		}

		$content.html( html );

		// Focus the first selectable radio so keyboard users can navigate immediately
		// and Dashify Pro's global order shortcut handler stays inactive.
		var $firstRadio = $content.find( 'input[name="wasr_selected_rate"]' ).first();
		if ( $firstRadio.length ) {
			$firstRadio.trigger( 'focus' );
		}
	}

	/**
	 * Fetch calculated shipping rates from WordPress via AJAX.
	 */
	function fetchRates() {
		if ( ! state.$modal || ! state.orderId ) {
			return;
		}

		if ( state.currentXhr && 4 !== state.currentXhr.readyState ) {
			state.currentXhr.abort();
		}

		renderLoading( i18n.calculating );

		var shipping = readOrderAddress( 'shipping' );
		var billing  = readOrderAddress( 'billing' );

		state.currentXhr = $.ajax( {
			url: config.ajaxUrl,
			type: 'POST',
			dataType: 'json',
			data: {
				action:          config.actions.calculate,
				security:        config.nonce,
				order_id:        state.orderId,
				shipping:        shipping,
				billing:         billing,
				item_quantities: readLiveItemQuantities()
			}
		} )
			.done( function ( response ) {
				if ( response && response.success && response.data ) {
					renderCalculationResponse( response.data );
				} else {
					state.isBusy = false;
					state.$modal.find( '.wasr-refresh-rates' ).prop( 'disabled', false );
					state.$modal.find( '.wasr-modal-content-area' ).empty();
					var msg = ( response && response.data && response.data.message ) ? response.data.message : i18n.genericError;
					renderNotices( [ msg ], [], [] );
				}
			} )
			.fail( function ( jqXHR, textStatus ) {
				if ( 'abort' === textStatus || ! state.$modal ) {
					return;
				}
				state.isBusy = false;
				state.$modal.find( '.wasr-refresh-rates' ).prop( 'disabled', false );
				state.$modal.find( '.wasr-modal-content-area' ).empty();

				var msg = i18n.genericError;
				if ( jqXHR.responseJSON && jqXHR.responseJSON.data && jqXHR.responseJSON.data.message ) {
					msg = jqXHR.responseJSON.data.message;
				}
				renderNotices( [ msg ], [], [] );
			} );
	}

	/**
	 * Block or unblock the WooCommerce Order Items meta box using WC's blockUI plugin.
	 *
	 * @param {boolean} shouldBlock
	 */
	function toggleOrderItemsBlock( shouldBlock ) {
		var $box = $( '#woocommerce-order-items' );
		if ( ! $box.length || 'function' !== typeof $box.block ) {
			return;
		}

		if ( shouldBlock ) {
			$box.block( {
				message: null,
				overlayCSS: {
					background: '#fff',
					opacity: 0.6
				}
			} );
		} else {
			$box.unblock();
		}
	}

	/**
	 * Apply the currently selected shipping rate to the order and refresh Order Items.
	 */
	function applySelectedRate() {
		if ( ! state.$modal || state.isBusy || ! state.selectedRateId || ! state.token ) {
			return;
		}

		state.isBusy = true;

		var $applyBtn     = state.$modal.find( '#wasr-btn-apply' );
		var $refreshBtn   = state.$modal.find( '.wasr-refresh-rates' );
		var keepExisting  = state.$modal.find( '#wasr-keep-existing-shipping' ).is( ':checked' ) ? '1' : '0';
		var shipping      = readOrderAddress( 'shipping' );
		var billing       = readOrderAddress( 'billing' );
		var taxAddress    = getTaxableAddress( shipping, billing );

		$applyBtn.prop( 'disabled', true ).text( i18n.applyingButton );
		$refreshBtn.prop( 'disabled', true );
		toggleOrderItemsBlock( true );

		$.ajax( {
			url: config.ajaxUrl,
			type: 'POST',
			dataType: 'json',
			data: {
				action:        config.actions.apply,
				security:      config.nonce,
				order_id:      state.orderId,
				token:         state.token,
				rate_id:       state.selectedRateId,
				keep_existing: keepExisting,
				tax_address:   taxAddress,
				items:         getPendingEditedItemsSerialized()
			}
		} )
			.done( function ( response ) {
				if ( response && response.success && response.data && response.data.html ) {
					var $inside = $( '#woocommerce-order-items' ).find( '.inside' );
					$inside.empty().append( response.data.html );

					// Ensure table stays visible if Dashify Pro previously hid an empty table on Add New Order.
					$inside.find( 'table.woocommerce_order_items' ).show();

					if ( 'function' === typeof $.fn.tipTip ) {
						$inside.find( '.tips, .help_tip, .woocommerce-help-tip' ).tipTip( {
							attribute: 'data-tip',
							fadeIn: 50,
							fadeOut: 50,
							delay: 200
						} );
					}

					$( document.body ).trigger( 'order-totals-recalculate-success', response.data.html );
					$( document.body ).trigger( 'wasr_shipping_applied', [ response.data, state.orderId ] );

					toggleOrderItemsBlock( false );
					state.isBusy = false;

					if ( state.$modal ) {
						state.$modal.find( '.modal-close' ).first().trigger( 'click' );
					}
				} else {
					toggleOrderItemsBlock( false );
					state.isBusy = false;
					$applyBtn.prop( 'disabled', false ).text( i18n.applyButton );
					$refreshBtn.prop( 'disabled', false );

					var msg = ( response && response.data && response.data.message ) ? response.data.message : i18n.applyError;
					renderNotices( [ msg ], [], [] );
				}
			} )
			.fail( function ( jqXHR ) {
				toggleOrderItemsBlock( false );
				state.isBusy = false;
				if ( ! state.$modal ) {
					return;
				}
				$applyBtn.prop( 'disabled', false ).text( i18n.applyButton );
				$refreshBtn.prop( 'disabled', false );

				var msg = i18n.applyError;
				if ( jqXHR.responseJSON && jqXHR.responseJSON.data && jqXHR.responseJSON.data.message ) {
					msg = jqXHR.responseJSON.data.message;
				}
				renderNotices( [ msg ], [], [] );
			} );
	}

	/**
	 * Bind UI events for opening and interacting with the shipping rates modal.
	 */
	function bindEvents() {
		// Delegated handler survives WooCommerce AJAX reloads of #woocommerce-order-items.
		$( document.body ).on( 'click', '.wasr-calculate-shipping', function ( event ) {
			event.preventDefault();

			var orderId = resolveOrderId( $( this ) );
			if ( ! orderId ) {
				window.alert( i18n.noOrderId );
				return;
			}

			state.orderId        = orderId;
			state.token          = '';
			state.selectedRateId = '';

			$( this ).WCBackboneModal( {
				template: 'wasr-modal-shipping-rates'
			} );
		} );

		$( document.body ).on( 'wc_backbone_modal_loaded', function ( event, target ) {
			if ( 'wasr-modal-shipping-rates' !== target ) {
				return;
			}

			state.$modal = $( '.wasr-modal' ).last();
			document.addEventListener( 'keydown', blockExternalOrderShortcuts, true );

			fetchRates();
		} );

		$( document.body ).on( 'wc_backbone_modal_removed', function ( event, target ) {
			if ( 'wasr-modal-shipping-rates' !== target ) {
				return;
			}

			document.removeEventListener( 'keydown', blockExternalOrderShortcuts, true );

			if ( state.currentXhr && 4 !== state.currentXhr.readyState ) {
				state.currentXhr.abort();
			}

			state.currentXhr     = null;
			state.isBusy         = false;
			state.selectedRateId = '';
			state.$modal         = null;
		} );

		$( document.body ).on( 'change', '.wasr-modal input[name="wasr_selected_rate"]', function () {
			if ( ! state.$modal ) {
				return;
			}

			var $radio = $( this );
			state.selectedRateId = String( $radio.val() || '' );

			state.$modal.find( '.wasr-rate-option' ).removeClass( 'is-selected' );
			$radio.closest( '.wasr-rate-option' ).addClass( 'is-selected' );
			state.$modal.find( '#wasr-btn-apply' ).prop( 'disabled', '' === state.selectedRateId || state.isBusy );
		} );

		$( document.body ).on( 'keydown', '.wasr-modal input[name="wasr_selected_rate"]', function ( event ) {
			if ( 'Enter' === event.key && state.selectedRateId && ! state.isBusy ) {
				event.preventDefault();
				applySelectedRate();
			}
		} );

		$( document.body ).on( 'click', '.wasr-modal .wasr-refresh-rates', function ( event ) {
			event.preventDefault();
			fetchRates();
		} );

		$( document.body ).on( 'click', '.wasr-modal #wasr-btn-apply', function ( event ) {
			event.preventDefault();
			applySelectedRate();
		} );
	}

	$( bindEvents );
} )( jQuery );
