/**
 * The sidebar's footer: the signed-in person's menu (fullscreen mode outside
 * workspace mode, profile, WP Admin for administrators, log out) and Settings.
 */
import {
	Button,
	DropdownMenu,
	MenuGroup,
	MenuItem,
} from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import { __, sprintf } from '@wordpress/i18n';
import { cog, external } from '@wordpress/icons';

import { config } from '../config';
import { FullscreenMenuItem } from '../fullscreen-mode';
import { store as uiStore } from '../store/ui';

/**
 * Renders the footer.
 */
export function UserMenu() {
	const { openDialog } = useDispatch( uiStore );
	const shown = [ config.user.name, config.user.role ]
		.filter( Boolean )
		.join( ' ' );

	return (
		<div className="tinta-sidebar__footer">
			<DropdownMenu
				className="tinta-user-menu"
				label={ sprintf(
					/* translators: %s: the person's name and role, as shown on the button. */
					__( '%s, your account', 'tinta' ),
					shown
				) }
				icon={
					<img
						className="tinta-user-menu__avatar"
						src={ config.user.avatar }
						alt=""
						width={ 24 }
						height={ 24 }
					/>
				}
				toggleProps={ {
					children: (
						<span className="tinta-user-menu__text">
							<span className="tinta-user-menu__name">
								{ config.user.name }
							</span>{ ' ' }
							{ config.user.role && (
								<span className="tinta-user-menu__role">
									{ config.user.role }
								</span>
							) }
						</span>
					),
				} }
				popoverProps={ { placement: 'top-start' } }
			>
				{ () => (
					<>
						{ ! config.workspaceMode && (
							<MenuGroup>
								<FullscreenMenuItem />
							</MenuGroup>
						) }
						<MenuGroup>
							<MenuItem onClick={ () => openDialog( 'profile' ) }>
								{ __( 'Your profile', 'tinta' ) }
							</MenuItem>
							{ config.canManage && (
								<MenuItem
									onClick={ () =>
										window.location.assign(
											config.links.admin
										)
									}
									icon={ external }
								>
									{ __( 'WP Admin', 'tinta' ) }
								</MenuItem>
							) }
							<MenuItem
								onClick={ () =>
									window.location.assign(
										config.links.logout
									)
								}
							>
								{ __( 'Log out', 'tinta' ) }
							</MenuItem>
						</MenuGroup>
					</>
				) }
			</DropdownMenu>
			<Button
				icon={ cog }
				label={ __( 'Settings', 'tinta' ) }
				onClick={ () => openDialog( 'settings' ) }
			/>
		</div>
	);
}
