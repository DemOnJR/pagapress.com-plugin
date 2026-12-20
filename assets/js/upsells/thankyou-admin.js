/* Paga: thank-you content editor (admin): adds a block row from the <template> without a page reload. */
( function () {
	var btn = document.querySelector( '[data-pagapress-cb-add]' );
	var tpl = document.getElementById( 'pagapress-cb-template' );
	var list = document.querySelector( '[data-pagapress-cb-list]' );
	if ( ! btn || ! tpl || ! list || ! tpl.content ) { return; }
	btn.hidden = false;
	btn.addEventListener( 'click', function () {
		var n = parseInt( btn.getAttribute( 'data-next' ), 10 ) || 0;
		var wrap = document.createElement( 'div' );
		wrap.innerHTML = tpl.innerHTML.replace( /__i__/g, String( n ) );
		var row = wrap.firstElementChild;
		list.appendChild( row );
		btn.setAttribute( 'data-next', String( n + 1 ) );
		if ( window.jQuery ) { window.jQuery( document.body ).trigger( 'wc-enhanced-select-init' ); }
		var first = row.querySelector( 'input[type="text"]' );
		if ( first ) { first.focus(); }
	} );
} )();
