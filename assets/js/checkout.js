/**
 * Custom Checkout – Frontend JS
 * Square Web Payments SDK integration
 */

( function ( $ ) {
    'use strict';

    const {
        storeApiBase, apiBase, wpNonce, nonce, ajaxNonce,
        i18n, currency, square: squareCfg,
    } = window.CCO || {};

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    const headers = () => ( {
        'Content-Type': 'application/json',
        'Nonce':        nonce,
    } );

    window.CCO.fmt = ( amount ) =>
        currency + parseFloat( amount ).toFixed( 2 );

    const fmt = window.CCO.fmt;

    async function apiCall( url, options = {} ) {
        const isStoreApi = url.includes( '/wc/store/v1/' );
        const fetchOptions = {
            credentials: 'same-origin',
            ...options,
            headers: {
                ...headers(),
                ...( ! isStoreApi ? { 'X-WP-Nonce': wpNonce, 'X-CCO-Nonce': ajaxNonce } : {} ),
                ...( options.headers || {} ),
            }
        };

        const res  = await fetch( url, fetchOptions );
        const data = await res.json();

        if ( ! res.ok ) {
            const error = new Error( data.message || 'API Error' );
            error.response = data;
            throw error;
        }

        return data;
    }

    function showNotice( msg, type = 'error' ) {
        const $el = $( '#cco-notices' );
        $el.html( `<div class="cco-notice cco-notice--${type}">${msg}</div>` ).show();
        $( 'html, body' ).animate( { scrollTop: $el.offset().top - 20 }, 400 );
    }

    function clearNotice() {
        $( '#cco-notices' ).hide().html( '' );
    }

    function showSuccessModal( redirectUrl, orderId ) {
        const $modal     = $( '#cco-success-modal' );
        const $countdown = $( '#cco-modal-countdown' );
        const $viewBtn   = $( '#cco-modal-view-order' );
        const $orderId   = $( '#cco-modal-order-id' );

        if ( orderId ) $orderId.text( '#' + orderId );
        $viewBtn.attr( 'href', redirectUrl );

        // Restart SVG animations by cloning the element.
        const svg   = $modal.find( '.cco-checkmark' )[0];
        const fresh = svg.cloneNode( true );
        svg.parentNode.replaceChild( fresh, svg );

        $modal.addClass( 'cco-modal--active' ).attr( 'aria-hidden', 'false' );
        $( 'body' ).css( 'overflow', 'hidden' );

        let seconds = 5;
        $countdown.text( seconds );
        const timer = setInterval( () => {
            seconds -= 1;
            $countdown.text( seconds );
            if ( seconds <= 0 ) {
                clearInterval( timer );
                window.location.href = redirectUrl;
            }
        }, 1000 );

        $viewBtn.off( 'click' ).on( 'click', ( e ) => {
            e.preventDefault();
            clearInterval( timer );
            window.location.href = redirectUrl;
        } );
    }

    function setLoading( loading ) {
        const $btn = $( '#cco-place-order' );
        $btn.prop( 'disabled', loading );
        $btn.find( '.cco-btn-text' ).text(
            loading ? 'Processing…' : 'Complete order'
        );
        if ( loading ) {
            $( '.cco-summary-card' ).addClass( 'cco-is-loading' );
        } else {
            $( '.cco-summary-card' ).removeClass( 'cco-is-loading' );
        }
    }

    // ---------------------------------------------------------------
    // Square Web Payments SDK
    // ---------------------------------------------------------------

    let squareCard = null; // Holds the mounted Card instance.

    /**
     * Initialise Square and mount the card widget into #square-card-container.
     * Called once on DOMReady.
     */
    async function initSquare() {
        const appId      = squareCfg?.applicationId;
        const locationId = squareCfg?.locationId;

        console.log( 'CCO: Square config', {
            applicationId: appId,
            locationId: locationId,
            isSandbox: squareCfg?.isSandbox,
        } );

        if ( ! appId || ! locationId ) {
            console.warn( 'CCO: Square applicationId or locationId is not configured.' );
            showNotice( 'Payment is not configured. Please verify your Square Application ID and Location ID in WooCommerce settings.' );
            return;
        }

        if ( typeof Square === 'undefined' ) {
            console.error( 'CCO: Square Web Payments SDK failed to load.' );
            showNotice( 'Payment provider could not be loaded. Please refresh the page.' );
            return;
        }

        try {
            const payments = Square.payments( appId, locationId );

            squareCard = await payments.card( {
                // Optional style overrides to better match our checkout theme.
                style: {
                    '.input-container': {
                        borderRadius: '8px',
                        borderColor:  '#d1d5db',
                    },
                    '.input-container.is-focus': {
                        borderColor: '#3b82f6',
                    },
                    '.input-container.is-error': {
                        borderColor: '#ef4444',
                    },
                    input: {
                        fontSize:   '16px',
                        color:      '#111827',
                        fontFamily: 'Arial, sans-serif',
                    },
                    'input::placeholder': {
                        color: '#9ca3af',
                    },
                },
            } );

            await squareCard.attach( '#square-card-container' );
            console.log( 'CCO: Square card widget mounted.' );

        } catch ( err ) {
            console.error( 'CCO: Square init error:', err );
            const errorMessage = err?.message
                ? `Payment form could not be loaded. ${err.message}`
                : 'Payment form could not be loaded. Please refresh the page.';
            showNotice( errorMessage );
        }
    }

    /**
     * Tokenise the card and return the Square sourceId (nonce).
     * Returns null if tokenisation fails (errors are shown to the user).
     */
    async function tokeniseCard() {
        if ( ! squareCard ) {
            showNotice( 'Payment form is not ready. Please refresh the page.' );
            return null;
        }

        let result;
        try {
            result = await squareCard.tokenize();
        } catch ( err ) {
            console.error( 'CCO: Square tokenise error:', err );
            showNotice( 'Could not process card details. Please try again.' );
            return null;
        }

        if ( result.status === 'OK' ) {
            return result.token; // This is the sourceId we send server-side.
        }

        // Surface card-level errors from Square.
        const $errEl = $( '#square-card-errors' );
        if ( result.errors && result.errors.length ) {
            const msgs = result.errors.map( e => e.message ).join( ' ' );
            $errEl.text( msgs ).show();
            showNotice( msgs );
        } else {
            const msg = 'Card details are invalid. Please check and try again.';
            $errEl.text( msg ).show();
            showNotice( msg );
        }

        return null;
    }

    // ---------------------------------------------------------------
    // Country → State
    // ---------------------------------------------------------------

    const statesCache = {};

    async function populateStates( countryCode, $stateSelect ) {
        if ( ! countryCode ) return;

        $stateSelect.empty().append( '<option value="">Loading…</option>' );
        const $row = $stateSelect.closest( '.cco-field' );

        try {
            if ( ! statesCache[ countryCode ] ) {
                statesCache[ countryCode ] = await apiCall(
                    `${apiBase}/states?country=${encodeURIComponent( countryCode )}`
                );
            }

            const states = statesCache[ countryCode ];

            if ( ! states || states.length === 0 ) {
                $stateSelect.empty();
                $row.hide();
                return;
            }

            $row.show();
            $stateSelect.empty().append( '<option value="">Select state / province…</option>' );
            states.forEach( s => {
                $stateSelect.append( `<option value="${s.code}">${s.name}</option>` );
            } );

        } catch ( err ) {
            console.error( 'Failed to load states:', err );
            $stateSelect.empty().append( '<option value="">State</option>' );
        }
    }

    $( '#cco-country' ).on( 'change', function () {
        populateStates( $( this ).val(), $( '#cco-state' ) );
    } );

    $( '#cco-ship-country' ).on( 'change', function () {
        populateStates( $( this ).val(), $( '#cco-ship-state' ) );
    } );

    // ---------------------------------------------------------------
    // 1. Cart Summary
    // ---------------------------------------------------------------

    async function loadCart() {
        try {
            const data = await apiCall( `${apiBase}/cart-summary` );
            renderCartItems( data.items );
            renderCartTotals( data );
            $( '#cco-place-order' ).prop( 'disabled', data.item_count === 0 );
        } catch ( err ) {
            console.error( 'Error loading cart:', err );
        } finally {
            $( '.cco-summary-card' ).removeClass( 'cco-is-loading' );
        }
    }

    function renderCartItems( items ) {
        if ( ! items || ! items.length ) {
            $( '#cco-cart-items' ).html( '<p>Your cart is empty.</p>' );
            return;
        }

        const html = items.map( item => `
            <div class="cco-cart-item">
                <div class="cco-cart-item__img-wrapper">
                    <img src="${item.image}" alt="${item.name}" class="cco-cart-item__img">
                    <span class="cco-cart-item__qty-badge">${item.quantity}</span>
                </div>
                <div class="cco-cart-item__info">
                    <span class="cco-cart-item__name">${item.name}</span>
                </div>
                <span class="cco-cart-item__total">${fmt( item.line_total )}</span>
            </div>
        ` ).join( '' );

        $( '#cco-cart-items' ).html( html );
    }

    function renderCartTotals( data ) {
        let html = `
            <div class="cco-totals-row">
                <span>Subtotal &ndash; ${data.item_count} item${data.item_count !== 1 ? 's' : ''}</span>
                <span class="cco-weight-bold">${fmt( data.subtotal )}</span>
            </div>
        `;

        if ( data.coupon_data && data.coupon_data.length ) {
            data.coupon_data.forEach( c => {
                html += `
                    <div class="cco-totals-row cco-discount-row">
                        <span>
                            Discount
                            <span class="cco-coupon-tag">
                                ${c.label}
                                <button type="button" class="cco-remove-coupon" data-code="${c.code}" title="Remove coupon">&#x2715;</button>
                            </span>
                        </span>
                        <span class="cco-discount-amount">-${fmt( c.amount )}</span>
                    </div>
                `;
            } );
        }

        html += `
            <div class="cco-totals-row">
                <span>Shipping</span>
                <span>${data.shipping_total > 0 ? fmt( data.shipping_total ) : 'Free'}</span>
            </div>
        `;

        if ( data.tax_enabled ) {
            if ( data.tax_lines && data.tax_lines.length ) {
                data.tax_lines.forEach( tax => {
                    const compoundClass = tax.is_compound ? ' cco-tax-compound' : '';
                    html += `
                        <div class="cco-totals-row cco-tax-row${compoundClass}">
                            <span class="cco-tax-label">${tax.label}</span>
                            <span>${fmt( tax.amount )}</span>
                        </div>
                    `;
                } );
            } else {
                html += `
                    <div class="cco-totals-row cco-tax-row">
                        <span class="cco-tax-label">Estimated taxes</span>
                        <span>${fmt( data.tax_total || 0 )}</span>
                    </div>
                `;
            }
        }

        const currencyCode = window.CCO.currencyCode || 'AUD';

        html += `
            <div class="cco-totals-row cco-totals-row--total">
                <span class="cco-total-label">Total</span>
                <span class="cco-total-price">
                    <small class="cco-currency-code">${currencyCode}</small>${fmt( data.total )}
                </span>
            </div>
        `;

        $( '#cco-cart-totals' ).html( html );
        $( '#cco-mobile-total-display' ).html( fmt( data.total ) );

        console.log( 'Cart total:', data.total );
    }

    // ---------------------------------------------------------------
    // Mobile Summary Toggle
    // ---------------------------------------------------------------

    $( document ).on( 'click', '#cco-mobile-summary-toggle', function () {
        const $header = $( this );
        const $card   = $( '.cco-summary-card' );
        const $text   = $header.find( '.cco-mobile-summary-text' );

        $card.stop().slideToggle( 300, function () {
            if ( $card.is( ':visible' ) ) {
                $text.text( 'Hide order summary' );
                $header.addClass( 'cco-is-active' );
                $header.find( '.cco-mobile-summary-arrow' ).text( '▲' );
            } else {
                $text.text( 'Show order summary' );
                $header.removeClass( 'cco-is-active' );
                $header.find( '.cco-mobile-summary-arrow' ).text( '▼' );
            }
        } );
    } );

    if ( $( window ).width() <= 991 ) {
        $( '#cco-mobile-summary-toggle' ).addClass( 'cco-is-active' );
        $( '#cco-mobile-summary-toggle .cco-mobile-summary-text' ).text( 'Hide order summary' );
        $( '#cco-mobile-summary-toggle .cco-mobile-summary-arrow' ).text( '▲' );
        $( '.cco-summary-card' ).show();
    }

    $( window ).on( 'resize', function () {
        if ( $( window ).width() > 991 ) {
            $( '.cco-summary-card' ).css( 'display', '' );
        } else {
            if ( $( '#cco-mobile-summary-toggle' ).hasClass( 'cco-is-active' ) ) {
                $( '.cco-summary-card' ).css( 'display', 'block' );
            } else {
                $( '.cco-summary-card' ).css( 'display', 'none' );
            }
        }
    } );

    // ---------------------------------------------------------------
    // 2. Coupon
    // ---------------------------------------------------------------

    $( '#cco-apply-coupon' ).on( 'click', async function () {
        const code = $( '#cco-coupon-input' ).val().trim();
        if ( ! code ) return;
        clearNotice();
        const $btn = $( this );
        $btn.prop( 'disabled', true ).text( 'Applying…' );
        try {
            const res = await apiCall( `${apiBase}/apply-coupon`, {
                method: 'POST',
                body: JSON.stringify( { code } ),
            } );
            showNotice( res.message || 'Coupon applied!', 'success' );
            $( '#cco-coupon-input' ).val( '' );
            loadCart();
        } catch ( err ) {
            showNotice( err.message );
        } finally {
            $btn.prop( 'disabled', false ).text( 'Apply' );
        }
    } );

    $( '#cco-cart-totals' ).on( 'click', '.cco-remove-coupon', async function () {
        const code = $( this ).data( 'code' );
        clearNotice();
        try {
            await apiCall( `${apiBase}/remove-coupon`, {
                method: 'POST',
                body: JSON.stringify( { code } ),
            } );
            showNotice( 'Coupon removed.', 'success' );
            loadCart();
        } catch ( err ) {
            showNotice( err.message );
        }
    } );

    // ---------------------------------------------------------------
    // 3. Address helpers
    // ---------------------------------------------------------------

    function isShipToDifferent() {
        return $( '#cco-ship-to-different' ).is( ':checked' );
    }

    function collectAddress() {
        return {
            first_name: $( '#cco-first-name' ).val(),
            last_name:  $( '#cco-last-name'  ).val(),
            address_1:  $( '#cco-address1'   ).val(),
            address_2:  $( '#cco-address2'   ).val(),
            city:       $( '#cco-city'        ).val(),
            state:      $( '#cco-state'       ).val(),
            postcode:   $( '#cco-postcode'    ).val(),
            country:    $( '#cco-country'     ).val(),
            email:      $( '#cco-email'       ).val(),
            phone:      $( '#cco-phone'       ).val(),
        };
    }

    function collectShippingAddress() {
        if ( ! isShipToDifferent() ) return collectAddress();
        return {
            first_name: $( '#cco-ship-first-name' ).val() || $( '#cco-first-name' ).val(),
            last_name:  $( '#cco-ship-last-name'  ).val() || $( '#cco-last-name'  ).val(),
            address_1:  $( '#cco-ship-address1'   ).val(),
            address_2:  $( '#cco-ship-address2'   ).val(),
            city:       $( '#cco-ship-city'        ).val(),
            state:      $( '#cco-ship-state'       ).val(),
            postcode:   $( '#cco-ship-postcode'    ).val(),
            country:    $( '#cco-ship-country'     ).val(),
            email:      $( '#cco-email'            ).val(),
            phone:      $( '#cco-phone'            ).val(),
        };
    }

    $( '#cco-ship-to-different' ).on( 'change', function () {
        $( '#cco-shipping-fields' ).slideToggle( 300 );
    } );

    // ---------------------------------------------------------------
    // 4. Timer
    // ---------------------------------------------------------------

    function startTimer( durationSeconds ) {
        let timer = durationSeconds;
        const $display = $( '#cco-countdown' );
        const interval = setInterval( () => {
            const minutes = String( Math.floor( timer / 60 ) ).padStart( 2, '0' );
            const seconds = String( timer % 60 ).padStart( 2, '0' );
            $display.text( `${minutes}m ${seconds}s` );
            if ( --timer < 0 ) {
                clearInterval( interval );
                $display.text( 'Expired' );
            }
        }, 1000 );
    }

    // ---------------------------------------------------------------
    // 5. AJAX helper
    // ---------------------------------------------------------------

    async function ajaxCall( action, data = {} ) {
        const response = await fetch( `${window.CCO.ajaxUrl}?action=${action}`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify( { ...data, nonce: window.CCO.ajaxNonce } ),
        } );

        let resData;
        try {
            resData = await response.json();
        } catch ( e ) {
            throw new Error( 'Server returned an invalid response. Please check your logs.' );
        }

        if ( resData.result === 'success' && resData.redirect ) {
            return resData;
        }

        const isSuccess = resData.success === true;

        if ( ! isSuccess ) {
            let errorMsg;
            if ( resData.data && resData.data.message ) {
                errorMsg = resData.data.message;
            } else if ( resData.messages ) {
                const tmp = document.createElement( 'div' );
                tmp.innerHTML = resData.messages;
                errorMsg = ( tmp.innerText || tmp.textContent || '' ).trim();
            } else if ( typeof resData.data === 'string' ) {
                errorMsg = resData.data;
            } else {
                errorMsg = 'Order could not be completed. Please try again.';
            }
            throw new Error( errorMsg );
        }

        return resData.data || resData;
    }

    // ---------------------------------------------------------------
    // 6. Place Order
    //
    // Step 1 — validate form fields.
    // Step 2 — tokenise the card via Square SDK.
    // Step 3 — submit order + token to our AJAX handler.
    // ---------------------------------------------------------------

    $( '#cco-place-order' ).on( 'click', async function () {
        clearNotice();
        $( '#square-card-errors' ).hide().text( '' );

        // ── Field validation ───────────────────────────────────────────────────
        const requiredFields = {
            'cco-first-name': 'First name',
            'cco-last-name':  'Last name',
            'cco-email':      'Email address',
            'cco-address1':   'Address',
            'cco-city':       'City',
            'cco-postcode':   'ZIP / Postcode',
            'cco-phone':      'Phone number',
        };

        const missing = [];
        for ( const [ id, label ] of Object.entries( requiredFields ) ) {
            if ( ! $( `#${id}` ).val().trim() ) {
                missing.push( label );
            }
        }

        if ( missing.length > 0 ) {
            showNotice( 'Please fill in the required fields: ' + missing.join( ', ' ) );
            return;
        }

        const paymentMethod = $( 'input[name="payment_method"]:checked' ).val();

        // ── Square card tokenisation ───────────────────────────────────────────
        // This MUST happen before setLoading(true) blocks the button,
        // and before we send anything to the server.
        let squareToken = null;
        if ( paymentMethod === 'cco_square' ) {
            // Show a light loading state while Square talks to its servers.
            $( '#cco-place-order' ).prop( 'disabled', true ).find( '.cco-btn-text' ).text( 'Verifying card…' );

            squareToken = await tokeniseCard();

            if ( ! squareToken ) {
                // tokeniseCard() already showed the error notice.
                $( '#cco-place-order' ).prop( 'disabled', false ).find( '.cco-btn-text' ).text( 'Complete order' );
                return;
            }
        }

        // ── Full loading state ─────────────────────────────────────────────────
        setLoading( true );

        const payload = {
            payment_method: paymentMethod,
            billing:        collectAddress(),
            shipping:       collectShippingAddress(),
            order_note:     ( $( '#cco-order-note' ).val() || '' ).trim(),
            wc_nonce:       window.CCO.checkoutNonce,
            payment_data:   {},
        };

        // Attach the Square nonce so the gateway can charge the card.
        if ( paymentMethod === 'cco_square' && squareToken ) {
            payload.payment_data.square_token = squareToken;
        }

        try {
            const data = await ajaxCall( 'cco_place_order', payload );

            const redirectUrl = data.redirect
                || ( data.data && data.data.redirect )
                || data.order_received_url;

            if ( redirectUrl ) {
                showSuccessModal( redirectUrl, data.order_id || '' );
            } else {
                throw new Error( 'Order completed but redirect URL was missing.' );
            }
        } catch ( err ) {
            console.error( 'Checkout failed:', err );
            showNotice( err.message || 'Order failed. Please check your details.' );
        } finally {
            setLoading( false );
        }
    } );

    // ---------------------------------------------------------------
    // Init
    // ---------------------------------------------------------------

    $( function () {
        loadCart();
        startTimer( 300 ); // 5 minutes

        // Pre-populate state dropdown for the pre-selected delivery country.
        const defaultCountry = $( '#cco-country' ).val();
        if ( defaultCountry ) {
            populateStates( defaultCountry, $( '#cco-state' ) );
        }

        // Populate billing state when the panel first opens.
        $( '#cco-ship-to-different' ).one( 'change', function () {
            if ( $( this ).is( ':checked' ) ) {
                populateStates( $( '#cco-ship-country' ).val(), $( '#cco-ship-state' ) );
            }
        } );

        // Initialise the Square card widget.
        initSquare();
    } );

} )( jQuery );