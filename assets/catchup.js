/* LinkVigil Link Health Monitor: runs late background work when WP-Cron is off or late. */
( function () {
	'use strict';
	var ping = window.BLCB_PING;
	if ( ! ping || ! window.fetch ) {
		return;
	}
	var body = new FormData();
	body.append( 'action', 'blcb_ping' );
	body.append( '_ajax_nonce', ping.nonce );
	window.fetch( ping.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body, keepalive: true } ).catch( function () {} );
}() );
