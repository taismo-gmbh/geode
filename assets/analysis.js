/**
 * GEODE content analysis in the editor: sends the current (unsaved) values to /geode/v1/analyze and
 * replaces the result, 1.5 seconds after the last change. Works in the block editor and the classic editor.
 *
 * @package Geode
 */
( function () {
	var box = document.getElementById( 'geode-analysis' );
	if ( ! box || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}
	var postId = parseInt( box.getAttribute( 'data-post' ), 10 );
	var timer = null;
	var last = '';

	function field( name ) {
		var el = document.querySelector( '[name="geode_fields[' + name + ']"]:not([type="hidden"])' );
		if ( ! el ) {
			return '';
		}
		if ( el.type === 'checkbox' ) {
			return el.checked ? '1' : '';
		}
		return el.value;
	}

	function editorData() {
		var data = { post_id: postId, title: '', content: '', slug: '' };
		var store = window.wp.data && window.wp.data.select ? window.wp.data.select( 'core/editor' ) : null;
		if ( store && store.getEditedPostContent ) {
			data.title = store.getEditedPostAttribute( 'title' ) || '';
			data.content = store.getEditedPostContent() || '';
			data.slug = store.getEditedPostAttribute( 'slug' ) || '';
		} else {
			var title = document.getElementById( 'title' );
			var content = document.getElementById( 'content' );
			var slug = document.getElementById( 'post_name' );
			var mce = window.tinymce && window.tinymce.get ? window.tinymce.get( 'content' ) : null;
			data.title = title ? title.value : '';
			data.content = mce && ! mce.isHidden() ? mce.getContent() : ( content ? content.value : '' );
			data.slug = slug ? slug.value : '';
		}
		data.seo_title = field( '_geode_title' );
		data.description = field( '_geode_description' );
		data.keyword = field( '_geode_focus_keyword' );
		data.cornerstone = field( '_geode_cornerstone' );
		return data;
	}

	function run() {
		var data = editorData();
		var key = JSON.stringify( data );
		if ( key === last ) {
			return;
		}
		last = key;
		box.classList.add( 'geode-analysis-busy' );
		window.wp.apiFetch( { path: '/geode/v1/analyze', method: 'POST', data: data } )
			.then( function ( response ) {
				var body = box.querySelector( '.geode-analysis-body' );
				if ( body && response && typeof response.html === 'string' ) {
					body.innerHTML = response.html;
				}
			} )
			.catch( function () {} )
			.then( function () {
				box.classList.remove( 'geode-analysis-busy' );
			} );
	}

	function schedule() {
		window.clearTimeout( timer );
		timer = window.setTimeout( run, 1500 );
	}

	function fromGeodeField( event ) {
		return event.target && event.target.name && event.target.name.indexOf( 'geode_fields' ) === 0;
	}

	document.addEventListener( 'input', function ( event ) {
		if ( fromGeodeField( event ) || ( event.target && [ 'title', 'content', 'post_name' ].indexOf( event.target.id ) !== -1 ) ) {
			schedule();
		}
	} );
	document.addEventListener( 'change', function ( event ) {
		if ( fromGeodeField( event ) ) {
			schedule();
		}
	} );
	if ( window.wp.data && window.wp.data.subscribe ) {
		window.wp.data.subscribe( schedule );
	}
	var button = box.querySelector( '.geode-analysis-refresh' );
	if ( button ) {
		button.addEventListener( 'click', function () {
			last = '';
			run();
		} );
	}
	// Remember the server-rendered state, so the first change triggers a check.
	last = JSON.stringify( editorData() );
} )();
