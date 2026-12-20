/**
 * Fullscreen mode, while workspace mode is off: each person can hide
 * WordPress's admin menu and toolbar on the workspace screen, with the post
 * editor's shortcut. The server adds the body class when the screen loads;
 * this keeps it in step with the person's preference.
 */
import { speak } from '@wordpress/a11y';
import { MenuItem } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { check } from '@wordpress/icons';
import {
	store as keyboardShortcutsStore,
	useShortcut,
} from '@wordpress/keyboard-shortcuts';
import { displayShortcut } from '@wordpress/keycodes';

import { store as prefsStore } from './store/prefs';

const SHORTCUT = 'tinta/toggle-fullscreen';

/**
 * Whether fullscreen mode is on, and a function that turns it on or off.
 */
export function useFullscreen() {
	const isFullscreen = useSelect(
		( select ) => select( prefsStore ).getPrefs().fullscreen,
		[]
	);
	const { toggleFullscreen } = useDispatch( prefsStore );

	const toggle = async () => {
		const isOn = await toggleFullscreen();
		speak(
			isOn
				? __( 'Fullscreen mode on.', 'tinta' )
				: __( 'Fullscreen mode off.', 'tinta' )
		);
	};

	return { isFullscreen, toggle };
}

/**
 * Registers the shortcut and keeps the body class in step.
 */
export function FullscreenMode() {
	const { isFullscreen, toggle } = useFullscreen();
	const isLoaded = useSelect(
		( select ) => select( prefsStore ).hasFinishedResolution( 'getPrefs' ),
		[]
	);
	const { registerShortcut } = useDispatch( keyboardShortcutsStore );

	useEffect( () => {
		registerShortcut( {
			name: SHORTCUT,
			category: 'global',
			description: __( 'Turn fullscreen mode on or off.', 'tinta' ),
			keyCombination: { modifier: 'secondary', character: 'f' },
		} );
	}, [ registerShortcut ] );

	useShortcut( SHORTCUT, ( event ) => {
		event.preventDefault();
		toggle();
	} );

	useEffect( () => {
		if ( isLoaded ) {
			document.body.classList.toggle( 'tinta-fullscreen', isFullscreen );
		}
	}, [ isLoaded, isFullscreen ] );

	return null;
}

/**
 * "Fullscreen mode" in the account menu, checked while it's on.
 */
export function FullscreenMenuItem() {
	const { isFullscreen, toggle } = useFullscreen();

	return (
		<MenuItem
			role="menuitemcheckbox"
			isSelected={ isFullscreen }
			icon={ isFullscreen ? check : undefined }
			shortcut={ displayShortcut.secondary( 'f' ) }
			info={ __( 'Hides the WordPress menu and toolbar.', 'tinta' ) }
			onClick={ toggle }
		>
			{ __( 'Fullscreen mode', 'tinta' ) }
		</MenuItem>
	);
}
